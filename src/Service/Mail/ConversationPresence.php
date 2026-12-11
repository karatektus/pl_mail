<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Mail\PresenceState;
use App\Domain\Helper\ThrowableSeverity;
use App\Entity\Mail\Account;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Mercure\UserUpdate;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who is reading or replying to a shared mailbox's conversation (#1052, step
 * 3 of #980).
 *
 * The browser with a conversation open says so every BEAT seconds; the
 * server keeps it for TTL, in the cache and in no table, and tells the
 * mailbox's other people over Mercure. A person leaving says so too, and one
 * who just closes the lid stops beating and runs out.
 *
 * One entry per person per mailbox, holding the one conversation they are on:
 * each person writes only their own, so two members beating at once never
 * overwrite each other, and a list asks for a mailbox's entries in one read.
 * A second tab on another conversation of the same mailbox takes the entry
 * over — the newest wins, which is the one they are looking at.
 *
 * Nothing here is a guard: it decides what is drawn. The routes that write
 * check the reader's rights first.
 */
final class ConversationPresence implements ResetInterface
{
    /** How often an open conversation beats, in seconds. */
    public const int BEAT = 10;

    /** How long a beat holds, in seconds: two beats and a little room. */
    public const int TTL = 25;

    /** @var array<int, array<int, array{thread: int, state: string, name: string, until: int}>> account id => user id => entry */
    private array $byAccount = [];

    public function __construct(
        #[Autowire(service: 'app.presence')]
        private readonly CacheItemPoolInterface $pool,
        private readonly MailboxAccess          $access,
        private readonly HubInterface           $hub,
        private readonly LoggerInterface        $logger,
        private readonly ClockInterface         $clock,
    ) {
    }

    public function reset(): void
    {
        $this->byAccount = [];
    }

    public function beat(User $user, MessageThread $thread, PresenceState $state): void
    {
        $account = $thread->account;

        if (null === $account?->id || null === $user->id || null === $thread->id) {
            return;
        }

        $until = $this->now() + self::TTL * 1000;
        $entry = ['thread' => $thread->id, 'state' => $state->value, 'name' => self::firstName($user), 'until' => $until];
        $item  = $this->pool->getItem(self::key($account->id, $user->id));
        $was   = $item->isHit() ? $item->get() : null;

        $this->pool->save($item->set($entry)->expiresAfter(self::TTL));
        unset($this->byAccount[$account->id]);

        // Moved on from another conversation of the same mailbox: that one
        // is left.
        if (is_array($was) && ($was['thread'] ?? null) !== $thread->id && is_int($was['thread'] ?? null)) {
            $this->publish($account, $user, ['thread' => $was['thread'], 'state' => 'left', 'name' => $entry['name'], 'until' => 0]);
        }

        $this->publish($account, $user, $entry);
    }

    public function leave(User $user, MessageThread $thread): void
    {
        $account = $thread->account;

        if (null === $account?->id || null === $user->id || null === $thread->id) {
            return;
        }

        $key  = self::key($account->id, $user->id);
        $item = $this->pool->getItem($key);

        // Only the conversation the entry names: a tab closing on one must
        // not end the person's presence on the one they moved to.
        if (!$item->isHit() || ($item->get()['thread'] ?? null) !== $thread->id) {
            return;
        }

        $this->pool->deleteItem($key);
        unset($this->byAccount[$account->id]);

        $this->publish($account, $user, ['thread' => $thread->id, 'state' => 'left', 'name' => self::firstName($user), 'until' => 0]);
    }

    /**
     * Who else is on this conversation now, for drawing it.
     *
     * @return list<array{user: int, state: string, name: string, until: int}>
     */
    public function on(MessageThread $thread, mixed $viewer): array
    {
        $account = $thread->account;

        if (null === $account?->id || null === $thread->id) {
            return [];
        }

        $viewerId = $viewer instanceof User ? $viewer->id : null;
        $present  = [];

        foreach ($this->entries($account) as $userId => $entry) {
            if ($userId !== $viewerId && $entry['thread'] === $thread->id) {
                $present[] = ['user' => $userId, 'state' => $entry['state'], 'name' => $entry['name'], 'until' => $entry['until']];
            }
        }

        return $present;
    }

    /** @return array<int, array{thread: int, state: string, name: string, until: int}> */
    private function entries(Account $account): array
    {
        $accountId = (int) $account->id;

        if (isset($this->byAccount[$accountId])) {
            return $this->byAccount[$accountId];
        }

        $people = $this->people($account);
        $keys   = [];

        foreach ($people as $userId) {
            $keys[self::key($accountId, $userId)] = $userId;
        }

        $entries = [];
        $now     = $this->now();

        foreach ([] === $keys ? [] : $this->pool->getItems(array_keys($keys)) as $key => $item) {
            $entry = $item->isHit() ? $item->get() : null;

            if (is_array($entry) && is_int($entry['thread'] ?? null) && ($entry['until'] ?? 0) > $now) {
                $entries[$keys[$key]] = $entry;
            }
        }

        return $this->byAccount[$accountId] = $entries;
    }

    /**
     * The owner and everybody who may read the mailbox.
     *
     * @return list<int>
     */
    private function people(Account $account): array
    {
        $people = [];

        foreach ($this->access->membersOf($account) as $userId => $rights) {
            if ($rights->mayRead()) {
                $people[] = $userId;
            }
        }

        if (null !== $account->usr?->id && false === $account->isOrganisation) {
            $people[] = $account->usr->id;
        }

        return array_values(array_unique($people));
    }

    /** @param array{thread: int, state: string, name: string, until: int} $entry */
    private function publish(Account $account, User $actor, array $entry): void
    {
        try {
            $topics = [];

            foreach ($this->people($account) as $userId) {
                if ($userId !== $actor->id) {
                    $topics[] = sprintf('mail/user/%d', $userId);
                }
            }

            if ([] === $topics) {
                return;
            }

            $this->hub->publish(UserUpdate::create(
                topics: $topics,
                data: json_encode(['type' => 'presence.changed', 'account' => $account->id, 'user' => $actor->id] + $entry, JSON_THROW_ON_ERROR),
            ));
        } catch (\Throwable $e) {
            // As MailChangeNotifier: presence is a courtesy, and a hub that is
            // down must not turn a beat into an error. The others see it at
            // their next page.
            $this->logger->log(
                ThrowableSeverity::level($e, LogLevel::WARNING),
                'ConversationPresence: publish failed',
                ['error' => $e->getMessage(), 'exception' => $e],
            );
        }
    }

    private function now(): int
    {
        return (int) $this->clock->now()->format('Uv');
    }

    private static function key(int $accountId, int $userId): string
    {
        return sprintf('presence_a%d_u%d', $accountId, $userId);
    }

    private static function firstName(User $user): string
    {
        $first = trim((string) $user->nameFirst);

        return '' !== $first ? $first : $user->getName();
    }
}

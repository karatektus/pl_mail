<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Helper\ThrowableSeverity;
use App\Infrastructure\Mercure\UserUpdate;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Service\Crypto\MailboxKeys;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Mercure\HubInterface;

/**
 * Tells people a shared mailbox no longer reaches them (#1004).
 *
 * An administrator's change can take a mailbox away in several ways — an
 * access row edited or removed, somebody taken out of a group, team features
 * switched off — so rather than work out who each one affects, the caller
 * takes a snapshot of who every share reaches before the change and hands it
 * back afterwards. Whoever was reached before and is not now gets a
 * `mailbox.removed` event, and their open tabs draw the page again without it.
 *
 * The server never relies on this: every route reads the rights afresh
 * (MailboxAccess), so a missed event costs a stale screen, not access.
 */
final readonly class SharedMailboxReach
{
    public function __construct(
        private AccountAccessRepository $access,
        private HubInterface            $hub,
        private LoggerInterface         $logger,
        private MailboxKeys             $mailboxKeys,
    ) {
    }

    /**
     * Who every share reaches right now.
     *
     * @return array<int, list<int>> account id => user ids
     */
    public function snapshot(): array
    {
        return $this->access->findMemberIds();
    }

    /**
     * Tell everybody in `$before` whom a mailbox no longer reaches.
     *
     * @param array<int, list<int>> $before what snapshot() said before the change
     */
    public function announceLost(array $before): void
    {
        // Whoever a mailbox no longer reaches loses their copy of its key too
        // (#1032).
        $this->mailboxKeys->prune();

        $after = $this->snapshot();

        foreach ($before as $accountId => $users) {
            foreach (array_diff($users, $after[$accountId] ?? []) as $userId) {
                $this->publish($userId, $accountId);
            }
        }
    }

    private function publish(int $userId, int $accountId): void
    {
        try {
            $this->hub->publish(UserUpdate::create(
                topics: [sprintf('mail/user/%d', $userId)],
                data: json_encode(['type' => 'mailbox.removed', 'account' => $accountId], JSON_THROW_ON_ERROR),
            ));
        } catch (\Throwable $e) {
            // As MailChangeNotifier: the change is committed, and a hub that
            // is down must not turn the administrator's request into a failure.
            $this->logger->log(
                ThrowableSeverity::level($e, LogLevel::WARNING),
                'SharedMailboxReach: publish failed',
                ['error' => $e->getMessage(), 'exception' => $e],
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Mail;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which drafts are on their way out.
 *
 * Between Send and the end of the undo window (UndoSendWindow) a message is
 * still a draft in every column it has: the hold is a delay in the queue, which
 * nothing that draws a list or opens a composer can ask. So a mail somebody had
 * just sent was offered in Drafts as if it had not been, and opened in a window
 * that outlived it.
 *
 * A mark in the shared cache rather than a column, because it is only worth
 * anything for seconds and must never outlast them: a worker that dies with
 * the envelope leaves an ordinary draft behind once the mark runs out. Losing
 * a mark early costs the same, the row without its badge.
 */
final class SendsUnderWay implements ResetInterface
{
    /** The longest undo window, the two minutes a send is retried for, and some room. */
    public const int TTL = 240;

    /** @var array<int, bool> what this request has asked already */
    private array $known = [];

    public function __construct(
        #[Autowire(service: 'app.sends_under_way')]
        private readonly CacheItemPoolInterface $pool,
    ) {
    }

    public function reset(): void
    {
        $this->known = [];
    }

    public function begin(int $messageId): void
    {
        $this->pool->save($this->pool->getItem(self::key($messageId))->set(true)->expiresAfter(self::TTL));
        $this->known[$messageId] = true;
    }

    /** Called off, or failed for good: it is a draft like any other again. */
    public function end(int $messageId): void
    {
        $this->pool->deleteItem(self::key($messageId));
        $this->known[$messageId] = false;
    }

    public function has(?int $messageId): bool
    {
        if (null === $messageId) {
            return false;
        }

        $this->preload([$messageId]);

        return $this->known[$messageId];
    }

    /**
     * One query for a page of rows instead of one per draft on it.
     *
     * @param list<int> $messageIds
     */
    public function preload(array $messageIds): void
    {
        $asked = array_values(array_filter($messageIds, fn (int $id): bool => false === isset($this->known[$id])));

        if ([] === $asked) {
            return;
        }

        $keys = [];

        foreach ($asked as $id) {
            $this->known[$id]     = false;
            $keys[self::key($id)] = $id;
        }

        foreach ($this->pool->getItems(array_keys($keys)) as $key => $item) {
            $this->known[$keys[$key]] = $item->isHit();
        }
    }

    private static function key(int $messageId): string
    {
        return 'm' . $messageId;
    }
}

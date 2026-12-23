<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Message;
use App\Entity\User\User;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What an app's archiving has just marked read (#1242), for its Undo.
 *
 * On the web an Undo is a request of its own, and StatusUndoService knows what
 * it takes back. An app undoes an archive by putting the mail back in the
 * Inbox, which says nothing about reading, so it is remembered here for a few
 * minutes that the read mark was the archive's and not the person's.
 */
final readonly class ArchivedAsRead
{
    /** Longer than an app offers its Undo, with room for a slow connection. */
    public const int TTL = 300;

    public function __construct(
        #[Autowire(service: 'app.archived_as_read')]
        private CacheItemPoolInterface $pool,
    ) {
    }

    public function remember(User $user, Message $message): void
    {
        $this->pool->save($this->pool->getItem(self::key($user, $message))->set(true)->expiresAfter(self::TTL));
    }

    /** Whether this person's archiving marked it read just now. Answers true once. */
    public function take(User $user, Message $message): bool
    {
        $key = self::key($user, $message);

        if (false === $this->pool->getItem($key)->isHit()) {
            return false;
        }

        $this->pool->deleteItem($key);

        return true;
    }

    private static function key(User $user, Message $message): string
    {
        return sprintf('u%d.m%d', $user->id, $message->id);
    }
}

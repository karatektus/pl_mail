<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\ResortMailboxMessage;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The mailbox is re-filed when what sorts it changes: the source (rules or
 * the assistant) or whether it outranks the provider. Shared by the sorting
 * card and Preferences/set (#1124), so neither can forget it.
 *
 * Re-filed rather than left as "from now on": a mailbox sorted two ways
 * depending on when each message landed is a state nobody chose. It is
 * affordable because MessageCategorizer reads only persisted data — no IMAP,
 * no model, no network — so a re-sort is a scan and a column write, which is
 * worker-shaped work: a dispatch, not a loop.
 *
 * Showing tabs at all is not part of it: switching them moves no mail from
 * one category to another, so a worker has nothing to re-file.
 */
final readonly class CategorySortingSettings
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    /**
     * What decides the filing, read before a change.
     *
     * @return array{0: string, 1: bool}
     */
    public function before(User $user): array
    {
        return [$user->categorySorting->source, $user->categorySorting->overrideProvider];
    }

    /**
     * Call after the flush, so the worker cannot read the row before the new
     * setting is on it. Nothing is queued for a press that changed nothing:
     * re-filing a mailbox to write the same answers back is minutes of a
     * worker for nothing.
     *
     * @param array{0: string, 1: bool} $before
     */
    public function afterFlush(User $user, array $before): void
    {
        if ($before !== $this->before($user)) {
            $this->bus->dispatch(new ResortMailboxMessage((int) $user->id));
        }
    }
}

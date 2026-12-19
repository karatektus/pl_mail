<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\ResortMailboxMessage;
use App\Repository\Mail\MessageThread\MessageThreadCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Switching built-in tabs and ordering the strip: what Settings → Categories
 * and InboxTab/set (#1124) both do, done once.
 */
final readonly class InboxTabSettings
{
    public function __construct(
        private InboxTabs                       $tabs,
        private InboxTabChanges                 $tabChanges,
        private MessageThreadCategoryRepository $threadCategories,
        private EntityManagerInterface          $em,
        private MessageBusInterface             $bus,
    ) {
    }

    /**
     * Switch one built-in tab on or off. Primary never is.
     *
     * Off is not a matter of display: nothing sorts into the category any more
     * and its mail moves to Primary (CategorySorting::$disabled), so the change
     * queues the same re-sort the other sorting choices do. On queues it too,
     * and the mail comes back, because every message's category is recomputed
     * from what is stored.
     *
     * A conversation somebody dragged into the category is released first:
     * the re-sort skips pinned conversations, and one pinned to a tab that is
     * not there would stay in no tab for ever — the case InboxCategoryManager
     * handles for a deleted category of the reader's own.
     *
     * @return bool whether anything changed
     */
    public function switch(User $user, MessageCategory $category, bool $on): bool
    {
        if (MessageCategory::Primary === $category) {
            return false;
        }

        $off = array_values(array_filter(
            $user->categorySorting->switchedOff(),
            static fn (MessageCategory $switched): bool => $switched !== $category,
        ));

        if (false === $on) {
            $off[] = $category;
        }

        if ($off === $user->categorySorting->switchedOff()) {
            return false;
        }

        if (false === $on) {
            $this->threadCategories->unpinFromCategory($user, $category);
        }

        $user->categorySorting->switchOff($off);
        $this->tabChanges->updated($user, [$category->value]);
        $this->em->flush();

        // After the flush, so the worker reads the new setting.
        $this->bus->dispatch(new ResortMailboxMessage((int) $user->id));

        return true;
    }

    /**
     * The order of the tabs after Primary, as a list of keys.
     *
     * Kept to the keys the reader has — a built-in name or one of their own
     * categories — so a request cannot plant a key that names somebody else's.
     * A tab the list leaves out keeps its place after the ones it names
     * (InboxTabs::managedFor()), which makes a partial or duplicated request
     * harmless rather than destructive.
     *
     * @param list<mixed> $keys
     */
    public function arrange(User $user, array $keys): void
    {
        $known = array_map(static fn ($tab): string => $tab->value, $this->tabs->managedFor($user));
        $was   = $user->categorySorting->tabOrder;

        $user->categorySorting->arrange(array_values(array_filter(
            array_map(static fn (mixed $key): string => is_string($key) ? $key : '', $keys),
            static fn (string $key): bool => true === in_array($key, $known, true),
        )));

        // Every tab, because every sortOrder may have moved. Not for a request
        // that changed nothing: the page writes after each move, including a
        // move straight back.
        if ($was !== $user->categorySorting->tabOrder) {
            $this->tabChanges->updated($user, $known);
        }

        $this->em->flush();
        $this->tabs->reset();
    }
}

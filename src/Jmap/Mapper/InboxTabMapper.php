<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Mail\InboxTabs;

/**
 * InboxTab objects, and the tab a conversation is shown in.
 *
 * An InboxTab is:
 *
 *   id         the tab key — a built-in category's value ("primary", "social",
 *              …) or one of the reader's own ("c12"). The same string the web
 *              puts in `?tab=`, Thread.inboxTab carries, Email/query's
 *              threadInboxTab takes and Thread/set accepts.
 *   name       the reader's name for a tab of their own; null for a built-in
 *              one, which a client names in its own language — "Primary" is
 *              not something a server should translate for a phone.
 *   builtIn    the category a built-in tab is, or null for one of the
 *              reader's own. Separate from `id` so a client never has to know
 *              which strings are built-ins.
 *   isEnabled  false for a built-in the reader switched off. Listed anyway,
 *              so a settings screen can switch it back on; a client drawing
 *              the strip leaves it out. Always true for the reader's own.
 *   sortOrder  the position in the strip, Primary at 0. Unique per user.
 *
 * Thread.inboxTab is the tab the web shows a conversation in: the reader's
 * own when one of their filters filed it there, else the built-in category —
 * and Primary when that category is switched off, so a phone draws the same
 * strip the browser does. Null when the conversation was never categorised,
 * as Thread.category is.
 */
final class InboxTabMapper
{
    public function __construct(private readonly InboxTabs $tabs)
    {
    }

    /**
     * @return array{id: string, name: ?string, builtIn: ?string, isEnabled: bool, sortOrder: int}
     */
    public function toJmap(InboxTab $tab, int $sortOrder, User $user): array
    {
        return [
            'id'        => $tab->value,
            // THE READER'S NAME, built-in or not: a built-in can be renamed now,
            // and a client that showed the enum's word would disagree with the
            // web about the same tab key. Null when the tab has no name of the
            // reader's — never renamed, or renamed back to the seed — which is
            // then the client's own translation of `builtIn`, as documented.
            'name'      => $tab->displayName(),
            'builtIn'   => $tab->builtIn?->value,
            'isEnabled' => null === $tab->builtIn || false === $user->categorySorting->isSwitchedOff($tab->builtIn),
            'sortOrder' => $sortOrder,
        ];
    }

    public function tabOf(MessageThread $thread, User $user): ?string
    {
        // The reader's tab for it, which for a shared mailbox's conversation
        // is their own of the same name or the shared one (#1096).
        if (null !== $thread->userCategory) {
            // A row that stands for a built-in answers with its enum word, from
            // tabKey() — the same key InboxTab/get lists and the strip draws.
            // A later switch-off still folds it onto Primary, which is what the
            // reader is shown.
            $key = $thread->userCategory->tabKey();

            $provider = null === $thread->userCategory->providerKey
                ? null
                : MessageCategory::tryFrom($thread->userCategory->providerKey);

            if (null !== $provider) {
                return true === $user->categorySorting->isSwitchedOff($provider)
                    ? MessageCategory::Primary->value
                    : $key;
            }

            // A custom tab: a shared mailbox's owner's tab reads as the
            // reader's own tab of that name, when they have one (#1096).
            $tab = $this->tabs->resolve($user, $key);

            return null !== $tab ? $tab->value : $key;
        }

        if (null === $thread->category) {
            return null;
        }

        // An organisation mailbox's built-ins are switched on and off by
        // the mailbox, through its holder (#1096).
        $sorting = true === $thread->account?->isOrganisation && null !== $thread->account->usr
            ? $thread->account->usr->categorySorting
            : $user->categorySorting;

        return true === $sorting->isSwitchedOff($thread->category)
            ? MessageCategory::Primary->value
            : $thread->category->value;
    }
}

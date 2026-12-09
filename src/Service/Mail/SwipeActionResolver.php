<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\DTO\Mail\MailboxRights;
use App\Domain\DTO\Mail\SheetAffordance;
use App\Domain\DTO\Mail\SwipeAffordance;
use App\Domain\Enum\Mail\SheetEntry;
use App\Domain\Enum\Mail\SwipeAction;
use App\Domain\Enum\Mail\SwipeDirection;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use LogicException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Which swipe actions a row offers, and the route, body and label of each.
 *
 * The question the row's hover strip already answers, asked once more for the
 * swipe: an action is offered on a row exactly where the strip draws its button
 * (D4 in the touch-gesture plan). The rule lives in SwipeAction::needsOrdinaryPlacement() and needsNotADraft()
 * and the placement comes from MailPlacement, so this service decides nothing
 * the strip does not already decide; it only names the answer for the client.
 *
 * What it reads from the row: the placement (through MailPlacement, never by
 * re-deriving it from labels), whether the row is a draft (the caller's
 * template decides that, from the same flag the strip uses), and the row's own
 * unread and starred state, which the labels are drawn from.
 *
 * Directions are resolved through the signed-in user's own setting (actionFor()),
 * and through SwipeDirection::defaultAction() when nobody is signed in. Only the
 * action is per user: the strip's rules and the URLs are the same for everybody.
 * Every URL comes from the router by route name, so a route that is renamed
 * breaks here, in a test, rather than posting to a path that no longer exists.
 *
 * Asking for an action that has no mapping throws, naming it (invariant 8): the
 * enum's requireRoute() and the label and icon checks below are the tripwires,
 * and a new case fails the enum tests before it reaches a row.
 */
final class SwipeActionResolver
{
    public function __construct(
        private readonly MailPlacement $placement,
        private readonly UrlGeneratorInterface $urls,
        private readonly Security $security,
        private readonly MailboxAccess $access,
    ) {
    }

    /** The action a direction does on this row for the signed-in user. Null when it is inert here. */
    public function forDirection(SwipeDirection $direction, MessageThread|Message $item, bool $draft): ?SwipeAffordance
    {
        return $this->for($this->actionFor($direction), $item, $draft);
    }

    /**
     * The action the signed-in user chose for a direction. Nobody signed in has
     * no setting to read, so the direction's default answers; a signed-in user's
     * unreadable value falls back to the same default inside User.
     */
    public function actionFor(SwipeDirection $direction): SwipeAction
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return $direction->defaultAction();
        }

        return match ($direction) {
            SwipeDirection::Right => $user->swipeRightAction,
            SwipeDirection::Left  => $user->swipeLeftAction,
        };
    }

    /**
     * Every entry the long-press sheet offers on this row, keyed by the entry's
     * value. The sheet shares read/unread, archive and star with the swipe, so
     * those come from for(); everything else is a SheetEntry, offered by the
     * rules in offersSheetEntry(), which mirror the row's strip. Trash comes
     * from SheetEntry::Trash, under the same rules SwipeAction::Trash follows.
     *
     * @return array<string, SheetAffordance>
     */
    public function sheet(MessageThread|Message $item, bool $draft): array
    {
        $entries = [];

        foreach ([SwipeAction::ReadUnread, SwipeAction::Archive, SwipeAction::Star, SwipeAction::Pin] as $action) {
            $affordance = $this->for($action, $item, $draft);

            if (null !== $affordance) {
                $entries[$action->value] = new SheetAffordance($action, $affordance->url, $affordance->body);
            }
        }

        foreach (SheetEntry::cases() as $entry) {
            if (false === $this->offersSheetEntry($entry, $item, $draft)) {
                continue;
            }

            $url = null === $entry->route()
                ? null
                : $this->urls->generate($entry->requireRoute(), $this->routeParams($entry, $item));

            $entries[$entry->value] = new SheetAffordance($entry, $url, []);
        }

        return $entries;
    }

    /**
     * Whether the strip draws the button for this entry on this row. Each arm
     * names the strip's own condition in the row template, so the two can be
     * read side by side. Parity is tested by rendering the strip.
     *
     * Trash is offered on drafts because the strip's trash button is not
     * conditioned on the draft flag. Purge is offered only to a signed-in user
     * who has switched delete-now on, as the strip requires.
     */
    private function offersSheetEntry(SheetEntry $entry, MessageThread|Message $item, bool $draft): bool
    {
        $placement = $this->placement->of($item);
        $ordinary  = MailPlacement::NORMAL === $placement;
        $discarded = MailPlacement::TRASH === $placement || MailPlacement::SPAM === $placement;

        if (true === $entry->needsNotADraft() && true === $draft) {
            return false;
        }

        // And what the reader may do on this mailbox (#597), as the strip
        // asks it: Spam is the owner's; Move to and labels are the owner's
        // too until the mailbox owns its labels, and then anybody's who may
        // organize it (#1014); selecting is for somebody who may change
        // anything at all.
        $rights = $this->rights($item);
        $filing = true === $item->account?->ownsLabels ? $rights->mayOrganize() : $rights->owner;

        $allowed = match ($entry) {
            SheetEntry::Move, SheetEntry::Labels                  => $filing,
            SheetEntry::Spam                                      => $rights->owner,
            SheetEntry::Select                                    => $rights->mayFlag(),
            default                                               => $rights->mayOrganize(),
        };

        if (false === $allowed) {
            return false;
        }

        return match ($entry) {
            SheetEntry::Trash   => $ordinary,
            SheetEntry::Restore => false === $ordinary,
            SheetEntry::Purge   => $discarded && $this->deletesNow(),
            SheetEntry::Snooze  => $ordinary,
            SheetEntry::Move    => $item instanceof MessageThread,
            SheetEntry::Labels  => true,
            SheetEntry::Spam    => $item instanceof MessageThread && false === $discarded,
            SheetEntry::Select  => true,
        };
    }

    private function rights(MessageThread|Message $item): MailboxRights
    {
        // A row with no account is a sample (the list previews in Settings):
        // nothing to refuse on it.
        if (null === $item->account) {
            return MailboxRights::owner();
        }

        return $this->access->rightsForReader($this->security->getUser(), $item->account);
    }

    /** Whether the signed-in user has switched on delete-now. Nobody signed in has not. */
    private function deletesNow(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && true === $user->deleteNowButtons;
    }

    /** The route parameters an entry's URL takes, for this row. */
    private function routeParams(SheetEntry $entry, MessageThread|Message $item): array
    {
        if (false === $entry->takesType()) {
            return ['id' => $item->id];
        }

        return [
            'type' => $item instanceof MessageThread ? 'thread' : 'message',
            'id'   => $item->id,
        ];
    }

    /**
     * The affordance for one action on this row, or null when the strip would
     * not offer it there. `None` is never offered.
     */
    public function for(SwipeAction $action, MessageThread|Message $item, bool $draft): ?SwipeAffordance
    {
        if (SwipeAction::None === $action) {
            return null;
        }

        if ($action->needsNotADraft() && true === $draft) {
            return null;
        }

        if ($action->needsOrdinaryPlacement() && MailPlacement::NORMAL !== $this->placement->of($item)) {
            return null;
        }

        // Read and unread for whoever may flag; the rest for whoever may
        // organize (#597) — the strip's two conditions.
        $rights = $this->rights($item);

        if (SwipeAction::ReadUnread === $action ? false === $rights->mayFlag() : false === $rights->mayOrganize()) {
            return null;
        }

        $thread  = $item instanceof MessageThread;
        $unread  = $thread ? $item->unreadCount > 0 : null === $item->seenAt;
        $starred = null !== $item->starredAt;
        $pinned  = $thread ? $item->isPinned() : (null !== $item->thread && $item->thread->isPinned());

        return new SwipeAffordance(
            action: $action,
            url: $this->urls->generate($action->requireRoute(), [
                'type' => $thread ? 'thread' : 'message',
                'id'   => $item->id,
            ]),
            body: $action->requestBody($unread),
            label: $action->labelKey($unread, $starred, $pinned) ?? throw new LogicException(sprintf(
                'Swipe action "%s" has no label key: add one to labelKey().',
                $action->value,
            )),
            icon: $action->icon($unread, $starred, $pinned) ?? throw new LogicException(sprintf(
                'Swipe action "%s" has no icon: add one to icon().',
                $action->value,
            )),
        );
    }
}

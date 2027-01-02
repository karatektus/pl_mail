<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\DTO\Mail\StartMailbox;
use App\Domain\Enum\Mail\StartMailboxKind;
use App\Entity\User\User;
use App\Service\Label\LabelGroups;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where plMail opens for somebody (#1403): the place they chose, if it is
 * still there, and the Inbox if it is not.
 *
 * A chosen unified inbox can be deleted and a label row can be renamed or
 * emptied of every mailbox the person may read, all after the choice was
 * made. Opening on a 404 would be the worst answer to that, and asking again
 * would be a question at sign-in, so the Inbox it is. The choice itself is
 * kept: a label that comes back, as a shared mailbox is shared again, is
 * where plMail opens again.
 *
 * The web asks for a path (DefaultController, behind the logo). The apps read
 * the same value from Preferences and make the same check against their own
 * lists, because a place is theirs to draw.
 */
final readonly class StartMailboxResolver
{
    public function __construct(
        private UnifiedInboxes        $unifiedInboxes,
        private LabelGroups           $labelGroups,
        private UrlGeneratorInterface $urls,
    ) {}

    /** The place, or the Inbox when the one chosen is gone. */
    public function resolve(User $user): StartMailbox
    {
        $place = $user->startMailbox;

        $exists = match ($place->kind) {
            StartMailboxKind::Inbox, StartMailboxKind::AllMail, StartMailboxKind::Starred => true,
            StartMailboxKind::UnifiedInbox => null !== $this->unifiedInboxes->find($user, (int) $place->target),
            StartMailboxKind::Label        => null !== $this->labelGroups->byPath($user, (string) $place->target),
        };

        return true === $exists ? $place : StartMailbox::inbox();
    }

    public function path(User $user): string
    {
        $place = $this->resolve($user);

        return match ($place->kind) {
            StartMailboxKind::Inbox        => $this->urls->generate('app_mail_inbox'),
            StartMailboxKind::AllMail      => $this->urls->generate('app_mail_all'),
            StartMailboxKind::Starred      => $this->urls->generate('app_mail_starred'),
            StartMailboxKind::UnifiedInbox => $this->urls->generate('app_mail_inbox', ['inbox' => (int) $place->target]),
            StartMailboxKind::Label        => $this->urls->generate('app_mail_label_path', ['path' => (string) $place->target]),
        };
    }
}

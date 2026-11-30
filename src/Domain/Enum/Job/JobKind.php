<?php

declare(strict_types=1);

namespace App\Domain\Enum\Job;

/**
 * What a background job is doing, in the user's terms.
 *
 * The value is a translation key suffix rather than a class name, because this
 * is read by a person watching a progress indicator: "Marking as read" is the
 * answer to "what is happening", and `App\…\BulkStatusMessage` is not.
 */
enum JobKind: string
{
    case MarkRead   = 'mark_read';
    case MarkUnread = 'mark_unread';
    case Archive    = 'archive';
    case Trash      = 'trash';
    case Restore    = 'restore';

    /**
     * Snoozing a whole view, and waking one — the same bulk action, told apart
     * by whether the job carries a wake time (`view.until`). Two kinds rather
     * than one because the indicator names what is happening, and "Snoozing"
     * over a run that is bringing mail back would be the indicator lying.
     */
    case Snooze = 'snooze';
    case Wake   = 'wake';

    /**
     * "Move to" over a whole view. The target label travels on the job beside
     * the view (`view.labelId`), as a snooze's wake time does.
     */
    case MoveTo = 'move_to';

    /**
     * "Label as" over a whole view (#804), putting a label on or taking it
     * off. The label travels as a move-to's does (`view.labelId`); which way
     * is the kind, as read and unread are, so the indicator says which.
     */
    case Label   = 'label';
    case Unlabel = 'unlabel';

    /**
     * Emptying Spam or the bin: every conversation in the view deleted for
     * good. The one kind here whose work cannot be undone, which is why
     * RunBulkStatusHandler checks the user's switch and each conversation's
     * placement again rather than trusting what the controller saw.
     */
    case Purge = 'purge';

    /**
     * Asking the assistant again about mail it has already sorted.
     *
     * THE ODD ONE OUT, and deliberately admitted rather than disguised. Every
     * other kind here is a bulk action over a mail view — the enum grew around
     * that shape, which is why {@see action()} and {@see readFlag()} exist. This
     * one is a run of model calls and has no bulk action behind it.
     *
     * It is here anyway because what a reader needs from it is exactly what the
     * jobs indicator already provides: is it running, how far has it got, did it
     * fail. Building a second progress mechanism beside a working one, for a
     * feature whose whole complaint was "I cannot tell whether it is done",
     * would be two things to keep in step and one more thing to learn to read.
     */
    case Reclassify = 'reclassify';

    /**
     * Deleting a label that is a real folder on a mail server: its mail moved
     * to the place the person chose, then the folder removed on the server,
     * then the label here. See DeleteLabelHandler.
     *
     * A second odd one out, for Reclassify's reason. It is a job because the
     * move can be thousands of messages and the server half has to wait for
     * the moves to land; it is THIS kind of job because a person who pressed
     * Delete wants to see it running, finished or failed.
     */
    case DeleteLabel = 'delete_label';

    /**
     * Removing a mail account and everything synced for it (#672). See
     * DeleteAccountHandler.
     *
     * A job for the reason the two above are: it used to happen inside the
     * request, and an account's mail is tens of thousands of rows whose
     * deletion outlasted PHP's thirty seconds — the request died, the
     * transaction rolled back, and the person was told only that something had
     * gone wrong. Here it takes as long as it takes, and the indicator says how
     * far it has got.
     */
    case DeleteAccount = 'delete_account';

    /**
     * Importing a .vcf or .csv of contacts, after the preview was confirmed.
     * See ImportContactsHandler: a thousand contacts took over forty seconds
     * inside the request.
     */
    case ImportContacts = 'import_contacts';

    /** Importing an uploaded .ics onto a calendar. See ImportCalendarHandler. */
    case ImportCalendar = 'import_calendar';

    /**
     * Putting the conversations of a removed inbox category back into the tabs
     * they belong in. The tab itself goes in the request; this is the re-sort,
     * which is a conversation at a time. See ResortRemovedCategoryHandler.
     */
    case ResortRemovedCategory = 'resort_removed_category';

    /**
     * Merging the mail an account and the Gmail account collecting it both
     * list, after the two were linked. See MergeGmailTwinsHandler: every pair
     * is a message rewritten and another erased, over a whole mailbox.
     */
    case MergeGmailTwins = 'merge_gmail_twins';

    /**
     * Giving the mail Gmail filed under an account back to the Gmail account.
     * See ReturnGmailMailHandler: a whole mailbox, in the case it exists for.
     */
    case ReturnGmailMail = 'return_gmail_mail';

    /** What the indicator calls it while it runs. */
    public function labelKey(): string
    {
        return 'jobs.kind.' . $this->value;
    }

    /**
     * The bulk action this kind performs.
     *
     * The two mark kinds are one action with a flag, which is how
     * BulkStatusController has always expressed it — kept that way here so the
     * handler does not have to invent a second vocabulary.
     */
    public function action(): string
    {
        return match ($this) {
            self::MarkRead, self::MarkUnread => 'read',
            self::Archive                    => 'archive',
            self::Trash                      => 'trash',
            self::Restore                    => 'restore',
            self::Snooze, self::Wake         => 'snooze',
            self::MoveTo                     => 'move-to',
            self::Label, self::Unlabel       => 'label',
            self::Purge                      => 'purge',
            // Reclassify has no bulk action behind it and no caller that could
            // want one: RunBulkStatusHandler is the only reader of this method
            // and only ever holds a kind it was dispatched for. Throwing beats
            // inventing a string, which would be silently accepted by a
            // switch somewhere and act on somebody's mail.
            self::Reclassify, self::DeleteLabel, self::DeleteAccount, self::ImportContacts, self::ImportCalendar, self::ResortRemovedCategory, self::MergeGmailTwins, self::ReturnGmailMail => throw new \LogicException(
                sprintf('%s is not a bulk action; nothing should be asking it for one.', $this->name),
            ),
        };
    }

    public function readFlag(): bool
    {
        return self::MarkRead === $this;
    }

    /** For a label job: whether the label goes on (Label) or comes off (Unlabel). */
    public function attachFlag(): bool
    {
        return self::Unlabel !== $this;
    }

    /**
     * @param bool $wake   for `snooze`: true when no wake time was given, which clears the snooze
     * @param bool $attach for `label`: false when the label comes off
     */
    public static function forAction(string $action, bool $read, bool $wake = false, bool $attach = true): self
    {
        return match ($action) {
            'label'   => true === $attach ? self::Label : self::Unlabel,
            'read'    => true === $read ? self::MarkRead : self::MarkUnread,
            'snooze'  => true === $wake ? self::Wake : self::Snooze,
            'archive' => self::Archive,
            'trash'   => self::Trash,
            'restore' => self::Restore,
            'move-to' => self::MoveTo,
            'purge'   => self::Purge,
            default   => throw new \InvalidArgumentException(sprintf('Unknown bulk action "%s".', $action)),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Enum\Mail;

/**
 * What somebody did in a shared mailbox, as its activity log records it
 * (#1010, step 4 of #597).
 */
enum MailboxActivityAction: string
{
    case Sent          = 'sent';
    case SendRefused   = 'send_refused';
    case Archived      = 'archived';
    case Trashed       = 'trashed';
    case Restored      = 'restored';
    case Moved         = 'moved';
    case Deleted       = 'deleted';
    case Labelled      = 'labelled';
    case Unlabelled    = 'unlabelled';
    case AccessGiven   = 'access_given';
    case AccessChanged = 'access_changed';
    case AccessRemoved = 'access_removed';
    case Assigned      = 'assigned';
    case Unassigned    = 'unassigned';

    public function labelKey(): string
    {
        return 'mailbox_activity.action.' . $this->value;
    }

    /** Font Awesome icon for the log's row. */
    public function icon(): string
    {
        return match ($this) {
            self::Sent                                                  => 'fa-paper-plane',
            self::SendRefused                                           => 'fa-ban',
            self::Archived                                              => 'fa-box-archive',
            self::Trashed                                               => 'fa-trash-can',
            self::Restored                                              => 'fa-inbox',
            self::Moved                                                 => 'fa-folder-open',
            self::Deleted                                               => 'fa-eraser',
            self::Labelled, self::Unlabelled                            => 'fa-tag',
            self::AccessGiven, self::AccessChanged, self::AccessRemoved => 'fa-user-shield',
            self::Assigned                                              => 'fa-user-check',
            self::Unassigned                                            => 'fa-user-xmark',
        };
    }
}

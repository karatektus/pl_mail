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

    /** Icon classes for the log's row. */
    public function icon(): string
    {
        return match ($this) {
            self::Sent                                                  => 'sym-send',
            self::SendRefused                                           => 'sym-block',
            self::Archived                                              => 'sym-archive',
            self::Trashed                                               => 'sym-delete',
            self::Restored                                              => 'sym-inbox',
            self::Moved                                                 => 'sym-folder-open',
            self::Deleted                                               => 'sym-reset',
            self::Labelled, self::Unlabelled                            => 'sym-label',
            self::AccessGiven, self::AccessChanged, self::AccessRemoved => 'sym-admin',
            self::Assigned                                              => 'sym-person-check',
            self::Unassigned                                            => 'sym-remove-person',
        };
    }
}

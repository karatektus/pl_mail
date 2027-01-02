<?php

declare(strict_types=1);

namespace App\Domain\Exception;

use App\Entity\Mail\Account;

/**
 * Labelling or moving mail to a label row (#1347) could not be done in one
 * of its mailboxes.
 *
 *   - NOT_OWN: the mailbox has no label with the row's path and does not own
 *     its labels yet, so none can be made for it.
 *   - FOLDER_NOT_MADE: the mail server refused the folder; the previous
 *     exception carries its words.
 */
final class LabelRowFilingRefused extends \RuntimeException
{
    public const string NOT_OWN         = 'not_own';
    public const string FOLDER_NOT_MADE = 'folder_not_made';

    public function __construct(
        public readonly string  $reason,
        public readonly Account $account,
        ?\Throwable             $previous = null,
    ) {
        parent::__construct(sprintf('%s on account %d', $reason, (int) $account->id), 0, $previous);
    }
}

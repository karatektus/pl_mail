<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

/**
 * Take the Gmail identity off one account's IMAP copies a Gmail mailbox
 * carries, after the two were unlinked (#205, #842).
 *
 * A job and not part of the request: a mailbox that collected another
 * address's mail for years carries tens of thousands of copies, each with
 * labels to take off, a thread to re-derive and a JMAP change to record.
 * Inside the settings request that is minutes, under the web container's
 * time limit. See GmailifyLinks::sever().
 */
final readonly class SeverGmailifyLinksMessage
{
    public function __construct(
        /** The Gmail account: the carrier. */
        public int $accountId,
        /**
         * The account it no longer collects for. Nullable for a job queued
         * before the property existed, which comes back without it.
         */
        public ?int $collectedId,
    ) {
    }
}

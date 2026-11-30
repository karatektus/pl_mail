<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

/**
 * Merge the mail a Gmail account and the account it collects for both list
 * (#842). Dispatched by GmailCollection::queueMerge(), when the owner asks for
 * it; MergeGmailTwinsHandler does the work.
 */
final readonly class MergeGmailTwinsMessage
{
    public function __construct(
        public int $jobId,
        /** The Gmail account. */
        public int $carrierId,
        /** The account whose mail it collects, which keeps the message. */
        public int $accountId,
    ) {}
}

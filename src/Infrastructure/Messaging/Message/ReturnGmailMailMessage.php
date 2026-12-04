<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

/**
 * Give the mail Gmail filed under an account back to the Gmail account it came
 * from (#842). Dispatched by GmailCollection::queueReturn(), when the owner
 * asks for it; ReturnGmailMailHandler does the work.
 */
final readonly class ReturnGmailMailMessage
{
    public function __construct(
        public int $jobId,
        public int $accountId,
    ) {}
}

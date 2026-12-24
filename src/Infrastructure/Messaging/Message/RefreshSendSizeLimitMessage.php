<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

/**
 * Ask how large a message one account can send, and keep the answer (#1205).
 * Dispatched by the compose window when the kept answer is missing or old;
 * see App\Service\Mail\SendSize\SendSizeLimit.
 */
final readonly class RefreshSendSizeLimitMessage
{
    public function __construct(
        public int $accountId,
    ) {
    }
}

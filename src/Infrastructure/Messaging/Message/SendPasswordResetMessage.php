<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

/**
 * "Forgot password?" for one person (#97), sent from a worker rather than the
 * request: the sign-in page answers the same whether or not the address has an
 * account, and a request that waited for an SMTP server only when it had
 * would say which by how long it took.
 */
readonly class SendPasswordResetMessage
{
    public function __construct(
        public int $userId,
    ) {}
}

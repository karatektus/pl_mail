<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Domain\Enum\User\UserTokenPurpose;
use DateTimeImmutable;

/** A one-time link just minted (#97): its address is in nobody's hands but the caller's. */
final readonly class IssuedLink
{
    public function __construct(
        public string            $url,
        public UserTokenPurpose  $purpose,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}

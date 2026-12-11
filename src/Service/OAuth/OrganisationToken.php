<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/** An access token from an organisation sign-in, and when it runs out. */
final readonly class OrganisationToken
{
    public function __construct(
        public string $accessToken,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}

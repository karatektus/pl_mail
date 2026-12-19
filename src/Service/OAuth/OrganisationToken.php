<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/**
 * An access token from an organisation sign-in, when it runs out, and what it
 * grants as scopes plMail reads (MailProvider::missingScopes()).
 */
final readonly class OrganisationToken
{
    /** @param list<string> $scopes */
    public function __construct(
        public string $accessToken,
        public \DateTimeImmutable $expiresAt,
        public array $scopes = [],
    ) {
    }
}

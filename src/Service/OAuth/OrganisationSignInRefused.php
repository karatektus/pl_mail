<?php

declare(strict_types=1);

namespace App\Service\OAuth;

/**
 * The provider turned an organisation sign-in down (#1083): wrong
 * credentials, a missing consent or delegation, a mailbox it does not cover.
 * $error is the provider's OAuth error code, the message its description.
 */
final class OrganisationSignInRefused extends \RuntimeException
{
    public function __construct(
        public readonly string $error,
        string $message,
    ) {
        parent::__construct($message);
    }
}

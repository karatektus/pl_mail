<?php

declare(strict_types=1);

namespace App\Service\Graph;

use App\Entity\Mail\Account;

/**
 * Where an account's mailbox sits in Microsoft Graph.
 *
 * A person's delegated token is the mailbox, so `/me`. An app-only token from
 * an organisation sign-in (#1085) is nobody: there is no `/me`, and every
 * call names the mailbox — `/users/{address}`, which application permissions
 * cover for any mailbox the tenant's access policy lets the app reach.
 */
final class GraphRoot
{
    public const string BASE = 'https://graph.microsoft.com/v1.0';

    /** The root as a path, for $batch sub-requests and subscription resources. */
    public static function path(Account $account): string
    {
        if (null === $account->organisationSignIn) {
            return '/me';
        }

        return '/users/' . rawurlencode(mb_strtolower(trim((string) ($account->username ?? $account->email))));
    }

    /** The root as a full URL. */
    public static function url(Account $account): string
    {
        return self::BASE . self::path($account);
    }

    /** Whether the token is app-only, so nothing personal (`/me/…`, beta profile) can be asked. */
    public static function isAppOnly(Account $account): bool
    {
        return null !== $account->organisationSignIn;
    }
}

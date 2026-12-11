<?php

declare(strict_types=1);

namespace App\Tests\Service\Graph;

use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Service\Graph\GraphRoot;
use App\Service\OAuth\OrganisationTokens;
use PHPUnit\Framework\TestCase;

/**
 * Where an account's mailbox sits in Graph (#1085): `/me` for a person's
 * token, `/users/{address}` for an app-only one, which has no `/me`.
 */
final class GraphRootTest extends TestCase
{
    public function testAPersonsAccountIsMe(): void
    {
        $account           = new Account();
        $account->username = 'kat@contoso.com';

        self::assertSame('/me', GraphRoot::path($account));
        self::assertSame('https://graph.microsoft.com/v1.0/me', GraphRoot::url($account));
        self::assertFalse(GraphRoot::isAppOnly($account));
    }

    public function testAnAccountOnASignInNamesItsMailbox(): void
    {
        $account                     = new Account();
        $account->username           = 'Support+EU@Contoso.com';
        $account->organisationSignIn = new OrganisationSignIn(MailProvider::Microsoft, 'Contoso');

        self::assertSame('/users/support%2Beu%40contoso.com', GraphRoot::path($account));
        self::assertSame('https://graph.microsoft.com/v1.0/users/support%2Beu%40contoso.com', GraphRoot::url($account));
        self::assertTrue(GraphRoot::isAppOnly($account));
    }

    public function testTheAppsRolesReadAsTheScopesPlMailChecks(): void
    {
        $token = 'h.' . rtrim(strtr(base64_encode((string) json_encode(['roles' => ['Mail.ReadWrite', 'Calendars.ReadWrite', 'bad role!']])), '+/', '-_'), '=') . '.s';

        $scopes = OrganisationTokens::microsoftRoles($token);

        self::assertSame(['https://graph.microsoft.com/Mail.ReadWrite', 'https://graph.microsoft.com/Calendars.ReadWrite'], $scopes);
        self::assertTrue(MailProvider::Microsoft->grantsCalendarAccess(implode(' ', $scopes)));
        self::assertFalse(MailProvider::Microsoft->grantsContactsAccess(implode(' ', $scopes)));
        self::assertSame([], OrganisationTokens::microsoftRoles('not-a-jwt'));
    }
}

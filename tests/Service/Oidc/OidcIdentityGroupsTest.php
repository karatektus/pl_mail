<?php

declare(strict_types=1);

namespace App\Tests\Service\Oidc;

use App\Service\Oidc\OidcIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a sign-in finds a person's groups, and what it makes of the shapes
 * providers send (#979).
 *
 * Null and an empty list are the distinction that matters: an empty list
 * takes somebody out of every group that follows single sign-on, null leaves
 * them where they are. A provider that stops sending the claim must land on
 * null, or one missing mapper empties every group in a morning.
 */
final class OidcIdentityGroupsTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string, list<string>|null}>
     */
    public static function claims(): iterable
    {
        yield 'no claim configured reads nothing' => [['groups' => ['support']], '', null];
        yield 'a list' => [['groups' => ['support', ' sales ', '', 'support']], 'groups', ['support', 'sales']];
        yield 'one string is one group, not a list to split' => [['groups' => 'Support, Europe'], 'groups', ['Support, Europe']];
        yield 'a nested path, as Keycloak sends roles' => [['realm_access' => ['roles' => ['admin', 'support']]], 'realm_access.roles', ['admin', 'support']];
        yield 'a claim whose own name has dots is found whole' => [['urn:zitadel:iam:org:project:roles' => ['support']], 'urn:zitadel:iam:org:project:roles', ['support']];
        yield 'absent is null, not empty' => [['email' => 'a@example.com'], 'groups', null];
        yield 'a nested path that stops short is null' => [['realm_access' => 'x'], 'realm_access.roles', null];
        yield 'sent as null is an empty list' => [['groups' => null], 'groups', []];
        yield 'numbers are names too' => [['groups' => [42, ['nested']]], 'groups', ['42']];
    }

    /**
     * @param array<string, mixed> $claims
     * @param list<string>|null    $expected
     */
    #[DataProvider('claims')]
    public function testTheGroupsClaimIsRead(array $claims, string $claim, ?array $expected): void
    {
        $identity = OidcIdentity::fromClaims('https://auth.example.com', ['sub' => 's'] + $claims, $claim);

        self::assertSame($expected, $identity->groups);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Domain\Enum\Policy;

use App\Domain\Enum\Policy\PolicyKey;
use PHPUnit\Framework\TestCase;

/**
 * The values a policy takes and which of two is the more permissive (#596):
 * the resolver picks the most permissive group by rank alone.
 */
final class PolicyKeyTest extends TestCase
{
    public function testAFeatureSwitchTakesOnAndOffOnly(): void
    {
        self::assertSame(PolicyKey::ON, PolicyKey::Ai->normalise(' on '));
        self::assertNull(PolicyKey::Ai->normalise('maybe'));
        self::assertGreaterThan(PolicyKey::Ai->rank(PolicyKey::OFF), PolicyKey::Ai->rank(PolicyKey::ON));
    }

    public function testOwnMailboxesRanksYesOverDomainsOverNo(): void
    {
        $key = PolicyKey::OwnMailboxes;

        self::assertGreaterThan($key->rank(PolicyKey::OWN_DOMAINS), $key->rank(PolicyKey::OWN_YES));
        self::assertGreaterThan($key->rank(PolicyKey::OWN_NO), $key->rank(PolicyKey::OWN_DOMAINS));
    }

    public function testNoLimitIsTheMostPermissiveMaximum(): void
    {
        $key = PolicyKey::MaxMailboxes;

        self::assertGreaterThan($key->rank('25'), $key->rank(''));
        self::assertGreaterThan($key->rank('3'), $key->rank('10'), 'compared as numbers, not as text');
        self::assertNull($key->normalise('7'), 'only the offered choices');
    }

    public function testDomainsAreLowerCasedDeduplicatedAndStrippedOfAnAt(): void
    {
        self::assertSame(
            'example.com, team.example.org',
            PolicyKey::MailboxDomains->normalise("@Example.com; team.example.org\nexample.com not-a-domain"),
        );
    }

    /** Off until somebody switches it on: a managed mailbox's server is the administrator's (#988). */
    public function testManagedServerSettingsAreTheAdministratorsByDefault(): void
    {
        $key = PolicyKey::ManagedServerSettings;

        self::assertSame(PolicyKey::OFF, $key->defaultValue());
        self::assertFalse($key->isFeature(), 'listed with the mailbox rules, not the feature switches');
        self::assertContains($key, PolicyKey::listed());
    }

    public function testTheDomainListIsSetForEveryoneOnlyAndNotListedAsARow(): void
    {
        self::assertFalse(PolicyKey::MailboxDomains->isOverridable());
        self::assertNotContains(PolicyKey::MailboxDomains, PolicyKey::listed());
        self::assertTrue(PolicyKey::Ai->isOverridable());
    }
}

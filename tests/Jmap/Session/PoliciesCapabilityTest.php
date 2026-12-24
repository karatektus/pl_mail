<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Session;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Session\SessionBuilder;
use App\Service\Policy\PolicyEditor;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;

/**
 * The Session says what an administrator allows the person (#1069), so an
 * app hides what the server would refuse.
 */
final class PoliciesCapabilityTest extends JmapTestCase
{
    public function testEverythingIsAllowedByDefault(): void
    {
        $this->connection->executeStatement('DELETE FROM policy_setting');
        self::getContainer()->get(PolicyResolver::class)->reset();

        $policies = $this->policies();

        self::assertSame(
            ['ai', 'rules', 'templates', 'labels', 'encryption', 'integrations', 'groupware', 'signature'],
            array_keys($policies['features']),
        );
        self::assertNotContains(false, $policies['features']);
        self::assertSame(['add' => 'yes', 'domains' => [], 'max' => null, 'oauth' => true, 'managedServerSettings' => false, 'shareOwn' => true], $policies['mailboxes']);
    }

    public function testASwitchedOffFeatureAndALimitAreReported(): void
    {
        $container = self::getContainer();
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
        $editor = $container->get(PolicyEditor::class);
        $editor->set(PolicyKey::Templates, PolicyKey::OFF, null, $this->user);
        $editor->set(PolicyKey::MaxMailboxes, '3', null, $this->user);
        $editor->set(PolicyKey::OwnMailboxes, PolicyKey::OWN_NO, null, $this->user);
        $container->get(PolicyResolver::class)->reset();

        $policies = $this->policies();

        self::assertFalse($policies['features']['templates']);
        self::assertTrue($policies['features']['rules']);
        self::assertSame(3, $policies['mailboxes']['max']);
        self::assertSame('no', $policies['mailboxes']['add']);
    }

    public function testAnAdministratorIsToldApart(): void
    {
        self::assertFalse($this->policies()['isAdmin']);

        $this->user->roles = [User::ROLE_ADMIN];

        self::assertTrue($this->policies()['isAdmin']);
    }

    /** @return array<string, mixed> */
    private function policies(): array
    {
        $session = json_decode((string) json_encode(self::getContainer()->get(SessionBuilder::class)->build($this->user)), true);

        return $session['capabilities'][Capability::POLICIES];
    }
}

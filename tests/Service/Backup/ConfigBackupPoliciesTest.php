<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Policy\PolicySetting\PolicySettingRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupImporter;
use App\Service\Policy\PolicyEditor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Policies travel with a config backup (#596): the value for everyone, and a
 * group's or a person's own by name and address, since ids mean nothing on
 * another install. Restored after the groups and users they belong to.
 */
final class ConfigBackupPoliciesTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM policy_setting');
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testTheExportKeysEachValueByPolicyAndOwner(): void
    {
        $alex    = $this->user('alex');
        $interns = new Group('Interns');
        $this->em->persist($interns);
        $this->em->flush();

        $editor = self::getContainer()->get(PolicyEditor::class);
        $editor->set(PolicyKey::Ai, PolicyKey::OFF);
        $editor->set(PolicyKey::Rules, PolicyKey::OFF, $interns);
        $editor->set(PolicyKey::MaxMailboxes, '3', null, $alex);

        $exported = self::getContainer()->get(ConfigBackupDatabase::class)->export();

        self::assertSame([
            'ai:everyone'                          => ['value' => PolicyKey::OFF],
            'max_mailboxes:user:' . $alex->email   => ['value' => '3'],
            'rules:group:Interns'                  => ['value' => PolicyKey::OFF],
        ], $exported[ConfigBackupDatabase::POLICIES]);
    }

    public function testARestoreBringsBackValuesForOwnersThisInstallHas(): void
    {
        $alex = $this->user('alex');

        self::getContainer()->get(ConfigBackupImporter::class)->apply([
            'database' => [
                ConfigBackupDatabase::GROUPS   => [
                    'Interns' => ['ssoValue' => null, 'members' => []],
                ],
                ConfigBackupDatabase::POLICIES => [
                    'ai:everyone'                             => ['value' => PolicyKey::OFF],
                    'rules:group:Interns'                     => ['value' => PolicyKey::OFF],
                    'max_mailboxes:user:' . strtoupper((string) $alex->email) => ['value' => '3'],
                    'labels:user:nobody@example.test'         => ['value' => PolicyKey::OFF],
                    'templates:everyone'                      => ['value' => 'sometimes'],
                    'mailbox_domains:group:Interns'           => ['value' => 'example.com'],
                    'not_a_policy:everyone'                   => ['value' => PolicyKey::OFF],
                ],
            ],
        ]);
        $this->em->clear();

        $restored = [];

        foreach (self::getContainer()->get(PolicySettingRepository::class)->findAllWithOwners() as $setting) {
            $owner = null !== $setting->group ? $setting->group->name : (null !== $setting->usr ? (string) $setting->usr->email : 'everyone');
            $restored[$setting->key->value . '@' . $owner] = $setting->value;
        }

        ksort($restored);

        self::assertSame([
            'ai@everyone'                    => PolicyKey::OFF,
            'max_mailboxes@' . $alex->email  => '3',
            'rules@Interns'                  => PolicyKey::OFF,
        ], $restored, 'the unknown person, the wrong value and the unreadable keys are skipped');
    }

    private function user(string $tag): User
    {
        $user = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Backup';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}

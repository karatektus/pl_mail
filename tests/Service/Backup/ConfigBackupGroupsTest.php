<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\System\InstanceFeatures\InstanceFeaturesRepository;
use App\Repository\User\Group\GroupRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupImporter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Groups and the switches above them travel with a config backup (#979).
 *
 * Members by address, since ids mean nothing on another install, and restored
 * after the users so somebody the same file brings back lands in their
 * groups. Like every other part of a restore it adds and corrects, never
 * removes.
 */
final class ConfigBackupGroupsTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testTheExportCarriesEachGroupWithItsMembersByAddress(): void
    {
        $bea  = $this->user('bea');
        $alex = $this->user('alex');

        $support = new Group('Support');
        $support->addMember($bea);
        $support->addMember($alex);
        $sales = new Group('Sales');
        $sales->ssoValue = 'sales';
        $this->em->persist($support);
        $this->em->persist($sales);
        $this->em->flush();

        $exported = self::getContainer()->get(ConfigBackupDatabase::class)->export();
        $emails   = [$alex->email, $bea->email];
        sort($emails);

        self::assertSame([
            'Sales'   => ['ssoValue' => 'sales', 'members' => []],
            'Support' => ['ssoValue' => null, 'members' => $emails],
        ], $exported[ConfigBackupDatabase::GROUPS]);
        self::assertNull($exported[ConfigBackupDatabase::INSTANCE_FEATURES], 'no row, no switches to carry');
    }

    public function testARestoreAddsGroupsAndMembersAndLeavesTheRestAlone(): void
    {
        $alex  = $this->user('alex');
        $kept  = $this->user('kept');
        $group = new Group('support');
        $group->addMember($kept);
        $this->em->persist($group);
        $this->em->flush();

        self::getContainer()->get(ConfigBackupImporter::class)->apply([
            'database' => [
                ConfigBackupDatabase::INSTANCE_FEATURES => ['teamFeatures' => true, 'developerTools' => false],
                ConfigBackupDatabase::GROUPS            => [
                    'Support' => ['ssoValue' => null, 'members' => [strtoupper((string) $alex->email), 'nobody@example.test']],
                    'Sales'   => ['ssoValue' => 'sales', 'members' => []],
                    ''        => ['members' => []],
                ],
            ],
        ]);
        $this->em->clear();

        $groups = [];

        foreach (self::getContainer()->get(GroupRepository::class)->findAllOrdered() as $restored) {
            $groups[$restored->name] = [$restored->ssoValue, array_map(static fn (User $user): string => (string) $user->email, $restored->users())];
        }

        $members = [$alex->email, $kept->email];
        sort($members);
        $actual = $groups['support'][1];
        sort($actual);

        self::assertSame(['Sales', 'support'], array_keys($groups), 'matched whatever the case, the nameless one skipped');
        self::assertSame(['sales', []], $groups['Sales']);
        self::assertSame($members, $actual, 'added to, never emptied');

        $features = self::getContainer()->get(InstanceFeaturesRepository::class)->current();
        self::assertNotNull($features);
        self::assertTrue($features->teamFeatures);
        self::assertFalse($features->developerTools);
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

        return $user;
    }
}

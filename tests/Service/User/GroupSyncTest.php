<?php

declare(strict_types=1);

namespace App\Tests\Service\User;

use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\User\Group\GroupRepository;
use App\Service\Oidc\OidcIdentity;
use App\Service\System\InstanceSwitches;
use App\Service\User\GroupSync;
use App\Service\User\UserGroups;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Groups that follow single sign-on, kept in step at sign-in, and the switch
 * that makes every group count for nothing while team features are off (#979).
 */
final class GroupSyncTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testASignInPutsThePersonInTheGroupsTheClaimNamesAndTakesThemOutOfTheRest(): void
    {
        $user     = $this->user('alex');
        $support  = $this->group('Support', 'support');
        $sales    = $this->group('Sales', 'SALES');
        $europe   = $this->group('Europe', 'europe');
        $handmade = $this->group('Handmade', null);
        $europe->addMember($user);
        $handmade->addMember($user);
        $this->em->flush();

        $this->sync($user, ['Support', 'sales', 'unknown']);

        self::assertTrue($support->hasMember($user));
        self::assertTrue($sales->hasMember($user), 'compared without regard to case');
        self::assertFalse($europe->hasMember($user), 'no longer named by the claim');
        self::assertTrue($handmade->hasMember($user), 'a hand-picked group is never touched');

        $this->em->clear();
        self::assertSame(['Handmade', 'Sales', 'Support'], $this->namesOf($this->repository()->findForUser($this->reload($user))));
    }

    public function testAClaimThatWasNotSentLeavesEveryMembershipAlone(): void
    {
        $user    = $this->user('bea');
        $support = $this->group('Support', 'support');
        $support->addMember($user);
        $this->em->flush();

        self::getContainer()->get(GroupSync::class)->syncFromSignIn(
            $user,
            new OidcIdentity('https://auth.example.com', 's', $user->email, true, null, null, null, groups: null),
        );

        self::assertTrue($support->hasMember($user));
    }

    public function testAnEmptyClaimTakesThePersonOutOfEveryGroupThatFollowsSignOn(): void
    {
        $user    = $this->user('chris');
        $support = $this->group('Support', 'support');
        $support->addMember($user);
        $this->em->flush();

        $this->sync($user, []);

        self::assertFalse($support->hasMember($user));
    }

    /**
     * Off pauses, it does not delete: the membership is still there for the
     * admin page, and counts again the moment the switch is back on.
     */
    public function testGroupsCountOnlyWhileTeamFeaturesAreOn(): void
    {
        $user = $this->user('dana');
        $this->group('Support', null)->addMember($user);
        $this->em->flush();

        $groups   = self::getContainer()->get(UserGroups::class);
        $switches = self::getContainer()->get(InstanceSwitches::class);

        self::assertSame([], $groups->effectiveFor($user));
        self::assertSame(['Support'], $this->namesOf($this->repository()->findForUser($user)));

        $switches->setTeamFeatures(true);
        self::assertSame(['Support'], $this->namesOf($groups->effectiveFor($user)));
    }

    public function testTheUserFormChangesOnlyTheHandPickedGroupsItOffered(): void
    {
        $user     = $this->user('eve');
        $support  = $this->group('Support', null);
        $sales    = $this->group('Sales', null);
        $synced   = $this->group('Synced', 'synced');
        $support->addMember($user);
        $synced->addMember($user);

        self::getContainer()->get(UserGroups::class)->setManual($user, [$support, $sales, $synced], [$sales]);

        self::assertFalse($support->hasMember($user));
        self::assertTrue($sales->hasMember($user));
        self::assertTrue($synced->hasMember($user), 'the provider decides this one');
    }

    /**
     * @param list<string> $claim
     */
    private function sync(User $user, array $claim): void
    {
        self::getContainer()->get(GroupSync::class)->syncFromSignIn(
            $user,
            new OidcIdentity('https://auth.example.com', 's', $user->email, true, null, null, null, groups: $claim),
        );
    }

    private function user(string $tag): User
    {
        $user = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Groups';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);

        return $user;
    }

    private function group(string $name, ?string $ssoValue): Group
    {
        $group = new Group($name . ' ' . uniqid());
        $group->ssoValue = $ssoValue;
        $this->em->persist($group);

        return $group;
    }

    private function reload(User $user): User
    {
        $reloaded = $this->em->find(User::class, $user->id);
        self::assertInstanceOf(User::class, $reloaded);

        return $reloaded;
    }

    private function repository(): GroupRepository
    {
        return self::getContainer()->get(GroupRepository::class);
    }

    /**
     * The names without the suffix group() adds to keep them unique.
     *
     * @param list<Group> $groups
     *
     * @return list<string>
     */
    private function namesOf(array $groups): array
    {
        return array_map(static fn (Group $group): string => explode(' ', $group->name)[0], $groups);
    }
}

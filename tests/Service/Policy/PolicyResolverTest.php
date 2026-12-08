<?php

declare(strict_types=1);

namespace App\Tests\Service\Policy;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Enum\Policy\PolicySource;
use App\Domain\Exception\MailboxRefused;
use App\Entity\Mail\Account;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Service\Policy\MailboxCreationGuard;
use App\Service\Policy\PolicyEditor;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The order the issue names (#596): everyone, then the person's groups — the
 * most permissive of them — then the person alone; and nothing at all while
 * team features are off.
 */
final class PolicyResolverTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private PolicyEditor $editor;
    private PolicyResolver $resolver;

    protected function setUp(): void
    {
        self::bootKernel();

        $container      = self::getContainer();
        $this->em       = $container->get(EntityManagerInterface::class);
        $this->editor   = $container->get(PolicyEditor::class);
        $this->resolver = $container->get(PolicyResolver::class);

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM policy_setting');
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
        $this->resolver->reset();
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testNothingStoredMeansTheDefault(): void
    {
        $value = $this->resolver->for($this->user('alex'))->get(PolicyKey::Ai);

        self::assertSame(PolicyKey::ON, $value->value);
        self::assertSame(PolicySource::Default, $value->source);
    }

    public function testTheValueForEveryoneReplacesTheDefault(): void
    {
        $this->editor->set(PolicyKey::Ai, PolicyKey::OFF);

        $value = $this->resolver->for($this->user('alex'))->get(PolicyKey::Ai);

        self::assertSame(PolicyKey::OFF, $value->value);
        self::assertSame(PolicySource::Everyone, $value->source);
    }

    public function testTheMostPermissiveGroupWinsAndAllOfThemAreNamed(): void
    {
        $alex = $this->user('alex');
        $interns = $this->group('Interns', $alex);
        $support = $this->group('Support', $alex);

        $this->editor->set(PolicyKey::Ai, PolicyKey::OFF);
        $this->editor->set(PolicyKey::Ai, PolicyKey::OFF, $interns);
        $this->editor->set(PolicyKey::Ai, PolicyKey::ON, $support);
        $this->editor->set(PolicyKey::MaxMailboxes, '2', $interns);
        $this->editor->set(PolicyKey::MaxMailboxes, '', $support);

        $policies = $this->resolver->for($alex);

        self::assertSame(PolicyKey::ON, $policies->value(PolicyKey::Ai));
        self::assertSame(PolicySource::Group, $policies->get(PolicyKey::Ai)->source);
        self::assertSame(['Interns', 'Support'], $policies->get(PolicyKey::Ai)->from);
        self::assertNull($policies->maxMailboxes(), 'no limit beats two');
    }

    public function testAGroupThePersonIsNotInDoesNotCount(): void
    {
        $alex = $this->user('alex');
        $interns = $this->group('Interns', $this->user('bea'));

        $this->editor->set(PolicyKey::Rules, PolicyKey::OFF, $interns);

        self::assertTrue($this->resolver->allows($alex, PolicyKey::Rules));
    }

    public function testAValueForThePersonBeatsTheirGroups(): void
    {
        $alex = $this->user('alex');
        $support = $this->group('Support', $alex);

        $this->editor->set(PolicyKey::Rules, PolicyKey::ON, $support);
        $this->editor->set(PolicyKey::Rules, PolicyKey::OFF, null, $alex);

        $value = $this->resolver->for($alex)->get(PolicyKey::Rules);

        self::assertSame(PolicyKey::OFF, $value->value);
        self::assertSame(PolicySource::User, $value->source);

        $this->editor->clear(PolicyKey::Rules, null, $alex);

        self::assertTrue($this->resolver->allows($alex, PolicyKey::Rules), 'cleared, the group applies again');
    }

    public function testTeamFeaturesOffPausesEveryPolicyWithoutDeletingIt(): void
    {
        $alex = $this->user('alex');
        $this->editor->set(PolicyKey::Ai, PolicyKey::OFF);

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->resolver->reset();

        $value = $this->resolver->for($alex)->get(PolicyKey::Ai);
        self::assertSame(PolicyKey::ON, $value->value);
        self::assertSame(PolicySource::Default, $value->source);

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
        $this->resolver->reset();

        self::assertFalse($this->resolver->allows($alex, PolicyKey::Ai), 'back on, the stored value is still there');
    }

    public function testSettingTheDefaultForEveryoneStoresNothing(): void
    {
        $this->editor->set(PolicyKey::Ai, PolicyKey::OFF);
        $this->editor->set(PolicyKey::Ai, PolicyKey::ON);

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM policy_setting'));
    }

    public function testTheDomainListCannotBeSetForAGroup(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->editor->set(PolicyKey::MailboxDomains, 'example.com', $this->group('Interns', $this->user('alex')));
    }

    // ── The guard on adding a mailbox ─────────────────────────────────────────

    public function testAddingIsRefusedWhenOwnMailboxesAreOff(): void
    {
        $alex = $this->user('alex');
        $this->editor->set(PolicyKey::OwnMailboxes, PolicyKey::OWN_NO);

        self::assertSame('account.refused.own_off', $this->refusal($alex, 'alex@example.com', false));
        self::assertFalse($this->guard()->mayAddAny($alex));
    }

    public function testOAuthIsRefusedOnItsOwn(): void
    {
        $alex = $this->user('alex');
        $this->editor->set(PolicyKey::OAuth, PolicyKey::OFF);

        self::assertSame('account.refused.oauth_off', $this->refusal($alex, 'alex@example.com', true));
        self::assertNull($this->refusal($alex, 'alex@example.com', false), 'a password account is still fine');
    }

    public function testOnlyTheListedDomainsAreAccepted(): void
    {
        $alex = $this->user('alex');
        $this->editor->set(PolicyKey::OwnMailboxes, PolicyKey::OWN_DOMAINS);
        $this->editor->set(PolicyKey::MailboxDomains, 'example.com');

        self::assertNull($this->refusal($alex, 'alex@EXAMPLE.com', false));
        self::assertSame('account.refused.domain', $this->refusal($alex, 'alex@elsewhere.test', false));
    }

    public function testTheLimitCountsTheMailboxesThePersonHas(): void
    {
        $alex = $this->user('alex');
        $this->editor->set(PolicyKey::MaxMailboxes, '1');

        self::assertNull($this->refusal($alex, 'one@example.com', false));

        $account = new Account();
        $account->usr = $alex;
        $account->email = 'one@example.com';
        $account->name = 'One';
        $account->username = 'one@example.com';
        $account->imapHost = 'localhost';
        $account->imapPort = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost = 'localhost';
        $account->smtpPort = 587;
        $account->smtpEncryption = 'starttls';
        $account->password = 'x';
        $account->authType = 'password';
        $this->em->persist($account);
        $this->em->flush();

        self::assertSame('account.refused.limit', $this->refusal($alex, 'two@example.com', false));
        self::assertFalse($this->guard()->mayAddAny($alex));
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function refusal(User $user, string $email, bool $viaOAuth): ?string
    {
        try {
            $this->guard()->assertMayAdd($user, $email, $viaOAuth);
        } catch (MailboxRefused $refused) {
            return $refused->messageKey;
        }

        return null;
    }

    private function guard(): MailboxCreationGuard
    {
        return self::getContainer()->get(MailboxCreationGuard::class);
    }

    private function group(string $name, User $member): Group
    {
        $group = new Group($name);
        $group->addMember($member);
        $this->em->persist($group);
        $this->em->flush();

        return $group;
    }

    private function user(string $tag): User
    {
        $user = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Policy';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}

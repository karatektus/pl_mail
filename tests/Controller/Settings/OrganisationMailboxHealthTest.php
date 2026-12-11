<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Service\Mail\MailboxHolders;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An organisation mailbox's broken sign-in on the health page of whoever
 * manages it (#1096): nobody owns it, so no owner's page would say so. With
 * Sign in again for them; a member who only reads it sees neither.
 */
final class OrganisationMailboxHealthTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->account->authType              = 'oauth2';
        $this->account->oauthProvider         = 'google';
        $this->account->oauthRefreshToken     = 'refresh';
        $this->account->oauthLastRefreshError = 'invalid_grant: Token has been expired or revoked.';
        $container->get(MailboxHolders::class)->convert($this->account);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testWhoeverManagesItSeesTheCardAndMaySignInAgain(): void
    {
        $manager = $this->member(MailRight::Read, true);
        $this->client->loginUser($manager);

        $page = $this->client->request('GET', '/settings/health');
        self::assertResponseIsSuccessful();
        $card = $page->filter(sprintf('[data-health-issue="account-%d"]', $this->account->id));
        self::assertCount(1, $card);
        self::assertStringContainsString(sprintf('/settings/health/reconnect/%d', $this->account->id), $card->html());

        $this->client->request('GET', sprintf('/settings/health/reconnect/%d', $this->account->id));
        self::assertResponseRedirects();
        self::assertStringContainsString('reconnect=' . $this->account->id, (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAMemberWhoDoesNotManageItSeesNothing(): void
    {
        $reader = $this->member(MailRight::Organize, false);
        $this->client->loginUser($reader);

        $page = $this->client->request('GET', '/settings/health');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter(sprintf('[data-health-issue="account-%d"]', $this->account->id)));

        $this->client->request('GET', sprintf('/settings/health/reconnect/%d', $this->account->id));
        self::assertResponseStatusCodeSame(403);
    }

    /** Manage on a mailbox somebody owns is no card: its owner's page has it. */
    public function testManageOnAPersonsMailboxIsNoCard(): void
    {
        $other                        = $this->seedAccount();
        $other->authType              = 'oauth2';
        $other->oauthProvider         = 'google';
        $other->oauthRefreshToken     = 'refresh';
        $other->oauthLastRefreshError = 'invalid_grant';
        $this->em->flush();

        $manager = $this->member(MailRight::Read, true, $other);
        $this->client->loginUser($manager);

        $page = $this->client->request('GET', '/settings/health');
        self::assertCount(0, $page->filter(sprintf('[data-health-issue="account-%d"]', $other->id)));
        $this->client->request('GET', sprintf('/settings/health/reconnect/%d', $other->id));
        self::assertResponseStatusCodeSame(403);
    }

    private function member(MailRight $mail, bool $manage, ?Account $account = null): User
    {
        $user            = new User();
        $user->email     = 'member-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Member';
        $user->nameLast  = 'Health';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $row            = AccountAccess::forUser($account ?? $this->account, $user);
        $row->mailRight = $mail;
        $row->manage    = $manage;
        $this->em->persist($row);
        $this->em->flush();

        return $user;
    }
}

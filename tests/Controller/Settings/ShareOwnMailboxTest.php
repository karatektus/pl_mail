<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\AccountAccess;
use App\Entity\Policy\PolicySetting;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Service\Crypto\MailboxKeys;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sharing your own mailbox (#1094): only its owner shares it, only with
 * people, and the share works while team features are off. Manage on it
 * never opens its access list, an administrator neither sees nor shares it,
 * and the policy stops new shares without trapping the old ones.
 *
 * The fixture's user owns an account they added themselves, with one thread.
 */
final class ShareOwnMailboxTest extends WebTestCase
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
        $this->connection->executeStatement('DELETE FROM policy_setting');

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $container->get(InstanceSwitches::class)->setTeamFeatures(false);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheOwnerSharesItAndItWorksWithTeamFeaturesOff(): void
    {
        $thread  = $this->thread('Holiday booking');
        $partner = $this->person('partner');

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/settings/accounts');
        self::assertCount(1, $page->filter('[data-account-share]'));

        $editor = $this->client->request('GET', sprintf('/account/%d/share', $this->account->id), server: ['HTTP_TURBO_FRAME' => 'modal']);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $editor->filter('optgroup[label] option[value^="group:"]'));
        self::assertCount(0, $editor->filter('input[name="always_visible"]'));

        $this->client->request('POST', sprintf('/account/%d/share/add', $this->account->id), [
            '_token' => $this->csrf('admin-mailbox-access-' . $this->account->id),
            'member' => 'user:' . $partner->id,
            'mail'   => 'organize',
        ]);
        self::assertResponseIsSuccessful();

        $row = $this->rows()->findOneForUser($this->account, $partner);
        self::assertInstanceOf(AccountAccess::class, $row);
        self::assertFalse($row->alwaysVisible);

        $this->client->loginUser($partner);
        $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertResponseIsSuccessful();

        $this->client->loginUser($this->person('stranger'));
        $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertResponseStatusCodeSame(403);
    }

    public function testNobodyButTheOwnerSharesIt(): void
    {
        $manager = $this->person('manager');
        $this->share($manager, true);

        $this->client->loginUser($manager);
        $this->client->request('GET', sprintf('/account/%d/share', $this->account->id));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', sprintf('/mailbox/%d/access', $this->account->id));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', sprintf('/account/%d/share/add', $this->account->id), [
            '_token' => $this->csrf('admin-mailbox-access-' . $this->account->id),
            'member' => 'user:' . $this->person('friend')->id,
        ]);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $this->rows()->findBy(['account' => $this->account->id]));

        // A managed mailbox is an administrator's to share, not its owner's.
        $this->connection->executeStatement('UPDATE account SET managed = true WHERE id = ?', [$this->account->id]);
        $this->em->clear();

        $this->client->loginUser($this->em->find(User::class, $this->user->id) ?? $this->user);
        $this->client->request('GET', sprintf('/account/%d/share', $this->account->id));
        self::assertResponseStatusCodeSame(404);
    }

    /** An administrator neither lists, opens nor holds the key of a person's own share. */
    public function testAnAdministratorStaysOut(): void
    {
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);

        $partner = $this->person('partner');
        $this->share($partner, false);
        $admin = $this->person('admin', true);

        $this->client->loginUser($admin);
        $page = $this->client->request('GET', '/admin/mailboxes');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter(sprintf('[data-admin-mailbox="%d"]', $this->account->id)));

        $this->client->request('GET', sprintf('/admin/mailboxes/%d/access', $this->account->id));
        self::assertResponseStatusCodeSame(404);

        $holders = static::getContainer()->get(MailboxKeys::class)->holderIds($this->account);
        self::assertContains((int) $partner->id, $holders);
        self::assertNotContains((int) $admin->id, $holders);
    }

    public function testThePolicyStopsNewSharesAndLeavesTheOldOnesToEnd(): void
    {
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
        $this->em->persist(PolicySetting::forEveryone(PolicyKey::ShareOwnMailboxes, PolicyKey::OFF));
        $this->em->flush();
        static::getContainer()->get(PolicyResolver::class)->reset();

        $old = $this->person('old');
        $this->share($old, false);
        $row = $this->rows()->findOneForUser($this->account, $old);
        self::assertInstanceOf(AccountAccess::class, $row);

        $this->client->loginUser($this->user);
        $token = $this->csrf('admin-mailbox-access-' . $this->account->id);

        $this->client->request('POST', sprintf('/account/%d/share/add', $this->account->id), [
            '_token' => $token,
            'member' => 'user:' . $this->person('new')->id,
        ]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->rows()->findBy(['account' => $this->account->id]));

        $this->client->request('POST', sprintf('/account/share/%d/remove', $row->id), ['_token' => $token]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->rows()->findBy(['account' => $this->account->id]));
    }

    /**
     * #1105: the editor's URL opened as a page goes to the accounts list,
     * which opens it in its modal; that is also the link an app uses.
     */
    public function testTheEditorOpenedAsAPageOpensInTheAccountsList(): void
    {
        $this->client->loginUser($this->user);

        $this->client->request('GET', sprintf('/account/%d/share', $this->account->id));
        self::assertResponseRedirects(sprintf('/settings/accounts?share=%d', $this->account->id));

        $page   = $this->client->request('GET', sprintf('/settings/accounts?share=%d', $this->account->id));
        $opener = $page->filter('[data-account-share-opener]');
        self::assertCount(1, $opener);
        self::assertSame('true', $opener->attr('data-ui--modal-auto-open-value'));
        self::assertSame(sprintf('/account/%d/share', $this->account->id), $opener->attr('data-ui--modal-src-value'));

        // Without `share`, or naming a mailbox that is not the reader's, nothing opens.
        self::assertCount(0, $this->client->request('GET', '/settings/accounts')->filter('[data-account-share-opener]'));

        $this->client->loginUser($this->person('stranger'));
        $other = $this->client->request('GET', sprintf('/settings/accounts?share=%d', $this->account->id));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $other->filter('[data-account-share-opener]'));
    }

    /**
     * As the account's menu does: with the policy off, the editor opens only
     * for a mailbox that has shares to take away.
     */
    public function testWithThePolicyOffItOpensOnlyWhereThereAreSharesToEnd(): void
    {
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
        $this->em->persist(PolicySetting::forEveryone(PolicyKey::ShareOwnMailboxes, PolicyKey::OFF));
        $this->em->flush();
        static::getContainer()->get(PolicyResolver::class)->reset();

        $url = sprintf('/settings/accounts?share=%d', $this->account->id);

        $this->client->loginUser($this->user);
        self::assertCount(0, $this->client->request('GET', $url)->filter('[data-account-share-opener]'));

        $this->share($this->person('old'), false);
        self::assertCount(1, $this->client->request('GET', $url)->filter('[data-account-share-opener]'));
    }

    private function share(User $member, bool $manage): void
    {
        $row            = AccountAccess::forUser($this->account, $member);
        $row->mailRight = MailRight::Organize;
        $row->manage    = $manage;
        $this->em->persist($row);
        $this->em->flush();
    }

    private function person(string $tag, bool $admin = false): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Share';
        $user->roles     = true === $admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function rows(): AccountAccessRepository
    {
        return static::getContainer()->get(AccountAccessRepository::class);
    }

    /** A token in the session the browser carries, as SharedMailboxTest does it. */
    private function csrf(string $id): string
    {
        $this->client->request('GET', '/settings/accounts');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $this->client->getRequest()->getSession()->save();
            $stack->pop();
        }
    }
}

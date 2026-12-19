<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\UserAccounts;
use App\Service\Policy\PolicyEditor;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Mailboxes an administrator sets up for somebody (#988): added from the
 * person's page, there for them without any setup, not theirs to remove, their
 * server settings theirs only where the policy says so — and, with team
 * features off, an ordinary mailbox again.
 *
 * Skips itself without the seeded admin, as the admin tests next door do.
 */
final class ManagedMailboxTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $admin;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container = static::getContainer();
        $this->em  = $container->get(EntityManagerInterface::class);

        $admin = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->admin = $admin;

        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM instance_features');
        $this->em->getConnection()->executeStatement('DELETE FROM policy_setting');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testTheAdministratorAddsAMailboxThatIsManagedAndPastTheLimit(): void
    {
        $this->teamOn();
        $person = $this->user('alex');
        $this->account($person, 'own');

        // One mailbox of their own allowed, and they have it: a managed one
        // is given, not spent from that.
        static::getContainer()->get(PolicyEditor::class)->set(PolicyKey::MaxMailboxes, '1');

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', sprintf('/admin/users/%d/edit', $person->id));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-user-mailboxes]'));

        $crawler = $this->client->request('GET', sprintf('/admin/users/%d/mailboxes/new', $person->id));
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('turbo-frame#modal form')->form();
        $form['account[email]']    = 'support-' . $person->id . '@example.test';
        $form['account[username]'] = 'support';
        $form['account[password]'] = 'support';
        $form['account[imapHost]'] = '127.0.0.1';
        $form['account[imapPort]'] = '1';
        $form['account[smtpHost]'] = '127.0.0.1';
        $form['account[smtpPort]'] = '1';
        $this->client->submit($form);

        self::assertResponseRedirects(sprintf('/admin/users/%d/edit', $person->id), 303);

        $added = static::getContainer()->get(AccountRepository::class)->findOneBy(['email' => 'support-' . $person->id . '@example.test']);
        self::assertInstanceOf(Account::class, $added);
        self::assertTrue($added->managed);
        self::assertSame($person->id, $added->usr?->id);

        $crawler = $this->client->request('GET', sprintf('/admin/users/%d/edit', $person->id));
        self::assertCount(1, $crawler->filter(sprintf('[data-user-mailbox="%d"]', $added->id)));
    }

    /** No mailboxes yet is the usual start, and the card has to be there for it (an empty list once hid it). */
    public function testThePersonsPageOffersAMailboxBeforeTheyHaveAny(): void
    {
        $this->teamOn();
        $person = $this->user('fay');

        $this->client->loginUser($this->admin);
        $crawler = $this->client->request('GET', sprintf('/admin/users/%d/edit', $person->id));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-user-mailboxes] [data-user-mailbox-add]'));
    }

    public function testTheOwnerCannotRemoveItOrChangeItsServerUnlessThePolicySaysSo(): void
    {
        $this->teamOn();
        $person  = $this->user('bea');
        $managed = $this->account($person, 'managed', managed: true);

        $this->client->loginUser($person);

        $crawler = $this->client->request('GET', '/settings/accounts');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter(sprintf('[data-account-id="%d"]', $managed->id));
        self::assertCount(1, $row->filter('[data-account-managed]'));
        self::assertCount(0, $row->filter(sprintf('form[action="/account/%d/delete"]', $managed->id)));
        self::assertCount(0, $row->filter(sprintf('[data-ui--modal-src-value="/account/%d/edit"]', $managed->id)));
        self::assertCount(1, $row->filter('[data-account-hide]'));

        $this->client->request('POST', sprintf('/account/%d/delete', $managed->id), [
            '_token' => $this->csrf('delete' . $managed->id),
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', sprintf('/account/%d/edit', $managed->id));
        self::assertResponseStatusCodeSame(403);

        static::getContainer()->get(PolicyEditor::class)->set(PolicyKey::ManagedServerSettings, PolicyKey::ON);
        static::getContainer()->get(PolicyResolver::class)->reset();

        $this->client->request('GET', sprintf('/account/%d/edit', $managed->id));
        self::assertResponseIsSuccessful();
    }

    public function testWithTeamFeaturesOffItIsAnOrdinaryMailbox(): void
    {
        $person  = $this->user('chris');
        $managed = $this->account($person, 'managed', managed: true);

        $this->client->loginUser($person);

        $this->client->request('GET', sprintf('/account/%d/edit', $managed->id));
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/settings/accounts');
        self::assertCount(0, $crawler->filter(sprintf('[data-account-id="%d"] [data-account-managed]', $managed->id)));

        $this->client->loginUser($this->admin);
        $this->client->request('GET', sprintf('/admin/users/%d/mailboxes/new', $person->id));
        self::assertResponseStatusCodeSame(404);
    }

    public function testAMailboxThePersonAddedThemselvesIsNotReachedFromAdmin(): void
    {
        $this->teamOn();
        $person = $this->user('dana');
        $own    = $this->account($person, 'own');

        $this->client->loginUser($this->admin);
        $this->client->request('GET', sprintf('/admin/users/%d/mailboxes/%d/edit', $person->id, $own->id));
        self::assertResponseStatusCodeSame(404);
    }

    public function testAHiddenMailboxLeavesWhatItsOwnerReadsAndComesBack(): void
    {
        $this->teamOn();
        $person  = $this->user('eve');
        $managed = $this->account($person, 'managed', managed: true);

        $this->client->loginUser($person);

        $this->client->request('POST', sprintf('/account/%d/hidden', $managed->id), [
            '_token' => $this->csrf('account-hidden' . $managed->id),
            'hidden' => '1',
        ]);
        self::assertResponseIsSuccessful();

        $managed = $this->reload($managed);
        self::assertTrue($managed->hidden);

        $accounts = static::getContainer()->get(UserAccounts::class);
        $accounts->reset();
        self::assertSame([], $accounts->inMail($person), 'not in the sidebar');
        self::assertSame([], $accounts->active($person));
        self::assertCount(1, $accounts->all($person), 'still in Settings → Accounts');
        self::assertSame([], static::getContainer()->get(AccountRepository::class)->findActiveIdsForUser($person), 'not searched');
        self::assertTrue($managed->mailEnabled, 'and it keeps syncing');

        $this->client->request('POST', sprintf('/account/%d/hidden', $managed->id), [
            '_token' => $this->csrf('account-hidden' . $managed->id),
            'hidden' => '0',
        ]);
        self::assertFalse($this->reload($managed)->hidden);
    }

    private function teamOn(): void
    {
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
        static::getContainer()->get(PolicyResolver::class)->reset();
    }

    /**
     * A token in the session the browser carries, as AccountColourTest does
     * it: there is no current request between two client calls.
     */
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

    /** Read again: the request in between cleared the entity manager. */
    private function reload(Account $account): Account
    {
        $found = static::getContainer()->get(AccountRepository::class)->find($account->id);
        self::assertInstanceOf(Account::class, $found);

        return $found;
    }

    private function user(string $tag): User
    {
        $user = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Managed';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function account(User $user, string $tag, bool $managed = false): Account
    {
        $account = new Account();
        $account->usr         = $user;
        $account->email       = $tag . '-' . uniqid('', true) . '@example.test';
        $account->username    = $tag;
        $account->password    = 'secret';
        $account->authType    = 'password';
        $account->imapHost    = 'imap.example.test';
        $account->smtpHost    = 'smtp.example.test';
        $account->mailEnabled = true;
        $account->sendEnabled = true;
        $account->managed     = $managed;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}

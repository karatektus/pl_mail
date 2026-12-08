<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Form\AccountType;
use App\Repository\User\User\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * An account's nickname (#673), and the address that stays put (#666).
 *
 * - the owner names an IMAP account, and the sidebar and Settings show the
 *   name, Settings with the address under it;
 * - an OAuth account can be named too — the reason this is a menu on the row
 *   and not a field in the edit modal, which is closed to OAuth accounts;
 * - blank clears it, and the account shows its address again;
 * - too long is refused rather than cut;
 * - somebody else's account cannot be renamed, nor without a token;
 * - the edit form shows the address but does not change it.
 *
 * Skips itself without the seeded users, as the other controller tests do.
 */
final class AccountNicknameTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Staged inside a rolled-back transaction, so the kernel must not
        // reboot between requests (see AccountColourTest).
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $user instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->user = $user;
        $this->client->loginUser($user);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheOwnerNamesAnAccountAndTheSidebarAndSettingsShowIt(): void
    {
        $account = $this->account($this->user, AuthType::Password);
        $name    = 'Alerts ' . bin2hex(random_bytes(3));

        $this->post($account, '  ' . $name . '  ', $this->csrfToken($account));

        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame($name, $this->em->find(Account::class, $account->id)?->nickname, 'trimmed and stored');

        $crawler = $this->client->request('GET', '/settings/accounts');

        $row = $crawler->filter(sprintf('li[data-account-id="%d"]', $account->id));
        self::assertSame($name, trim($row->filter('[data-account-label]')->text()));
        self::assertSame($account->email, trim($row->filter('[data-account-address]')->text()), 'a named account still says which address it is');

        $sidebar = $crawler->filter(sprintf('[data-sidebar-account="%d"], a[href$="/mail/account/%d"]', $account->id, $account->id));
        self::assertGreaterThanOrEqual(1, count($sidebar), 'the sidebar lists the account');
        self::assertStringContainsString($name, $sidebar->first()->text(), 'the sidebar names it by its nickname');
    }

    public function testAnOauthAccountCanBeNamedToo(): void
    {
        $account = $this->account($this->user, AuthType::OAuth2);

        $this->post($account, 'Personal', $this->csrfToken($account));

        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame('Personal', $this->em->find(Account::class, $account->id)?->nickname);
    }

    public function testBlankClearsTheNicknameAndTheAddressComesBack(): void
    {
        $account           = $this->account($this->user, AuthType::Password);
        $account->nickname = 'Old name';
        $this->em->flush();

        self::assertSame('Old name', $account->label);

        $this->post($account, '   ', $this->csrfToken($account));

        self::assertResponseIsSuccessful();

        $this->em->clear();
        $fresh = $this->em->find(Account::class, $account->id);

        self::assertNull($fresh?->nickname);
        self::assertSame($account->email, $fresh?->label);
    }

    public function testATooLongNicknameIsRefusedRatherThanCut(): void
    {
        $account = $this->account($this->user, AuthType::Password);

        $this->post($account, str_repeat('x', Account::NICKNAME_MAX_LENGTH + 1), $this->csrfToken($account));

        self::assertResponseStatusCodeSame(400);

        $this->em->clear();
        self::assertNull($this->em->find(Account::class, $account->id)?->nickname);
    }

    /** The row's ⋯ menu opens a dialog with the field, filled in (#988). */
    public function testTheDialogOffersTheCurrentNickname(): void
    {
        $account = $this->account($this->user, AuthType::Password);
        $account->nickname = 'Alerts';
        $this->em->flush();

        $crawler = $this->client->request('GET', '/account/' . $account->id . '/nickname');

        self::assertResponseIsSuccessful();
        self::assertSame('Alerts', $crawler->filter('form[data-account-nickname-form] input[name="nickname"]')->attr('value'));

        $theirs = $this->account($this->stranger(), AuthType::Password);
        $this->client->request('GET', '/account/' . $theirs->id . '/nickname');
        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);
    }

    public function testSomebodyElsesAccountCannotBeRenamed(): void
    {
        $theirs = $this->account($this->stranger(), AuthType::Password);

        $this->post($theirs, 'Mine now', $this->csrfToken($theirs));

        self::assertContains($this->client->getResponse()->getStatusCode(), [403, 404]);

        $this->em->clear();
        self::assertNull($this->em->find(Account::class, $theirs->id)?->nickname);
    }

    public function testAPostWithoutAValidTokenIsRefused(): void
    {
        $account = $this->account($this->user, AuthType::Password);

        $this->post($account, 'Sneaky', 'not-a-token');

        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());

        $this->em->clear();
        self::assertNull($this->em->find(Account::class, $account->id)?->nickname);
    }

    /**
     * #666: the edit form changed the address and nothing followed — the
     * account went on showing, and sending as, its primary alias. The address
     * is fixed now: shown, disabled, and a submitted value is ignored.
     */
    public function testTheEditFormDoesNotChangeTheAddress(): void
    {
        $account = $this->account($this->user, AuthType::Password);
        $address = $account->email;

        $form = static::getContainer()->get('form.factory')->create(AccountType::class, $account, [
            'require_password' => false,
            'address_locked'   => true,
            'csrf_protection'  => false,
        ]);

        self::assertTrue($form->get('email')->isDisabled());

        $form->submit(['email' => 'someone-else@example.test'], false);

        self::assertSame($address, $account->email);
    }

    public function testTheNewAccountFormStillTakesAnAddress(): void
    {
        $form = static::getContainer()->get('form.factory')->create(AccountType::class, new Account(), ['csrf_protection' => false]);

        self::assertFalse($form->get('email')->isDisabled());
    }

    // ── fixture ──────────────────────────────────────────────────────────────

    private function post(Account $account, string $nickname, string $token): void
    {
        $this->client->request('POST', '/account/' . $account->id . '/nickname', ['_token' => $token, 'nickname' => $nickname]);
    }

    /** As AccountColourTest::csrfToken(), for this route's token. */
    private function csrfToken(Account $account): string
    {
        $this->client->request('GET', '/settings/accounts');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()
                ->get('security.csrf.token_manager')
                ->getToken('account-nickname' . $account->id)
                ->getValue();
        } finally {
            $this->client->getRequest()->getSession()->save();
            $stack->pop();
        }
    }

    private function stranger(): User
    {
        $user = new User();

        $user->email     = 'stranger-' . bin2hex(random_bytes(4)) . '@joder.dev';
        $user->password  = 'not-a-real-hash';
        $user->nameFirst = 'Stran';
        $user->nameLast  = 'Ger';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function account(User $user, AuthType $auth): Account
    {
        $email   = 'nickname-' . bin2hex(random_bytes(4)) . '@example.test';
        $account = new Account();

        $account->usr         = $user;
        $account->username    = $email;
        $account->email       = $email;
        $account->authType    = $auth->value;
        $account->mailEnabled = true;
        $account->imapHost    = 'imap.example.test';

        if (AuthType::OAuth2 === $auth) {
            $account->oauthProvider     = MailProvider::Google->value;
            $account->oauthAccessToken  = 'access-token';
            $account->oauthRefreshToken = 'refresh-token';
        }

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}

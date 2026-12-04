<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Domain\Enum\Job\JobKind;
use App\Entity\Job\BackgroundJob;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SeverGmailifyLinksMessage;
use App\Repository\User\User\UserRepository;
use App\Tests\Command\MailFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Settings → Aliases: which Gmail account collects an account's mail
 * (#842). The switch was on the Gmail account before, and covered every other
 * account at once.
 *
 * Driven through the page's own form, as AliasSenderNameAndCatchAllTest is,
 * so a field that stops being drawn fails here as well as one that stops
 * being stored.
 */
final class AliasGmailifyTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private EntityManagerInterface $em;
    private Connection $connection;

    protected function tearDown(): void
    {
        if (true === isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnAccountIsOfferedTheUsersGmailAccountsAndStartsOnNo(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $gmail  = $this->account($user, 'me@gmail.test', true);
        $plain  = $this->account($user, 'me@joder.dev', false);

        $crawler = $client->request('GET', '/settings/aliases');
        $select  = $crawler->filter(sprintf('[data-gmailify="%d"] select[name="carrier"]', $plain->id));

        self::assertSame(1, $select->count());
        self::assertSame('Does Gmail also receive mail to me@joder.dev?', $crawler->filter(sprintf('[data-gmailify="%d"] label', $plain->id))->text());
        self::assertContains((string) $gmail->id, $select->filter('option')->each(static fn ($option): ?string => $option->attr('value')));
        self::assertSame(0, $select->filter('option[selected]')->count());
        self::assertSame(
            0,
            $crawler->filter(sprintf('[data-gmailify="%d"] option[value="%d"]', $gmail->id, $gmail->id))->count(),
            'an account cannot collect its own mail',
        );
        self::assertSame(0, $crawler->filter(sprintf('[data-gmailify="%d"] button', $plain->id))->count(), 'nothing to merge yet');
    }

    /**
     * Linking changes nothing stored and queues nothing. Unlinking queues the
     * detaching: a mailbox that collected for years carries tens of thousands
     * of copies, minutes of work a request has no time for.
     */
    public function testLinkingQueuesNothingAndUnlinkingQueuesTheDetaching(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $gmail  = $this->account($user, 'me@gmail.test', true);
        $plain  = $this->account($user, 'me@joder.dev', false);

        $url   = sprintf('/account/%d/alias/gmailify', $plain->id);
        $token = $this->token($client, $url);

        $client->request('POST', $url, ['_token' => $token, 'carrier' => (string) $gmail->id]);

        self::assertResponseRedirects();
        self::assertSame($gmail->id, $this->reload($plain)->gmailCollectedBy?->id);
        self::assertCount(0, $this->queued());

        $client->request('POST', $url, ['_token' => $token, 'carrier' => '0']);

        self::assertNull($this->reload($plain)->gmailCollectedBy);

        $queued = $this->queued();
        self::assertCount(1, $queued);
        self::assertSame([$gmail->id, $plain->id], [$queued[0]->accountId, $queued[0]->collectedId]);
    }

    public function testTheMergeIsAJobTheIndicatorShows(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $gmail  = $this->account($user, 'me@gmail.test', true);
        $plain  = $this->account($user, 'me@joder.dev', false);

        $this->em->find(Account::class, $plain->id)->gmailCollectedBy = $this->em->find(Account::class, $gmail->id);
        $this->em->flush();

        $url = sprintf('/account/%d/alias/gmailify/merge', $plain->id);

        $client->request('POST', $url, ['_token' => $this->token($client, $url)], [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Merging mail listed twice', (string) $client->getResponse()->getContent());

        $jobs = $this->em->getRepository(BackgroundJob::class)->findBy(['usr' => $user->id, 'kind' => JobKind::MergeGmailTwins]);

        self::assertContains((string) $plain->id, array_map(static fn (BackgroundJob $job): string => $job->view['value'], $jobs));
    }

    /** Two accounts at one address: the service is what tells them apart. */
    public function testAccountsAtOneAddressAreToldApartByTheirService(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $gmail  = $this->account($user, 'me@gmail.test', true);
        $icloud = $this->account($user, 'me@gmail.test', false);
        $icloud->imapHost = 'imap.mail.me.com';
        $this->em->flush();

        $crawler = $client->request('GET', '/settings/aliases');

        self::assertStringContainsString('Gmail', $crawler->filter(sprintf('[data-account-title="%d"] p', $gmail->id))->first()->text());
        self::assertStringContainsString('iCloud Mail', $crawler->filter(sprintf('[data-account-title="%d"] p', $icloud->id))->first()->text());
        self::assertSame("Yes, it's the same mail as in Gmail · me@gmail.test", $crawler->filter(sprintf('[data-gmailify="%d"] option[value="%d"]', $icloud->id, $gmail->id))->text());
        self::assertSame('Does iCloud Mail also receive mail to me@gmail.test?', $crawler->filter(sprintf('[data-gmailify="%d"] label', $icloud->id))->text());
        self::assertSame("No, it's only my login", $crawler->filter(sprintf('[data-gmailify="%d"] option[value="0"]', $icloud->id))->text());
    }

    /** Set to No with Gmail's mail still under it: the mail can be sent back. */
    public function testMailFromGmailCanBeMovedBack(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $gmail  = $this->account($user, 'me@gmail.test', true);
        $icloud = $this->account($user, 'me@gmail.test', false);

        $message                      = new Message();
        $message->account             = $this->em->find(Account::class, $icloud->id);
        $message->gmailCarrierAccount = $this->em->find(Account::class, $gmail->id);
        $message->gmailId             = 'filed-here';
        $message->providerThreadKey   = 'thread';
        $message->hasAttachments      = false;
        $message->flags               = [];
        $this->em->persist($message);
        $this->em->flush();

        $url = sprintf('/account/%d/alias/gmailify/return', $icloud->id);

        $client->request('POST', $url, ['_token' => $this->token($client, $url)], [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Moving mail to the Gmail account', (string) $client->getResponse()->getContent());
    }

    /** Another person's Gmail account is nobody's to choose. */
    public function testAnotherUsersGmailAccountIsRefused(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $plain  = $this->account($user, 'me@joder.dev', false);
        $this->account($user, 'me@gmail.test', true);

        $stranger = MailFixtures::user($this->em, 'gmailify-stranger');
        $theirs   = $this->account($stranger, 'them@gmail.test', true);

        $url = sprintf('/account/%d/alias/gmailify', $plain->id);

        $client->request('POST', $url, ['_token' => $this->token($client, $url), 'carrier' => (string) $theirs->id]);

        self::assertNull($this->reload($plain)->gmailCollectedBy);
    }

    public function testTheLinkCannotBeSetWithoutTheRowsToken(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $gmail  = $this->account($user, 'me@gmail.test', true);
        $plain  = $this->account($user, 'me@joder.dev', false);

        foreach (['gmailify', 'gmailify/merge', 'gmailify/return'] as $action) {
            $client->request('POST', sprintf('/account/%d/alias/%s', $plain->id, $action), [
                '_token'  => 'not-the-token',
                'carrier' => (string) $gmail->id,
            ]);

            self::assertResponseStatusCodeSame(403);
        }

        self::assertNull($this->reload($plain)->gmailCollectedBy);
    }

    /** The account form asks too, and the answer lands on a new account at once. */
    public function testTheFormForANewAccountStoresTheAnswer(): void
    {
        $client = static::createClient();
        $user   = $this->boot($client);
        $gmail  = $this->account($user, 'me@gmail.test', true);

        $crawler = $client->request('GET', '/account/new');
        $form    = $crawler->filter('form[action$="/account/new"]')->form();
        $address = uniqid('collected-', true) . '@joder.dev';

        self::assertSame(1, $crawler->filter('[data-gmail-collection]')->count());

        $client->request('POST', '/account/new', array_replace_recursive($form->getPhpValues(), ['account' => [
            'email'            => $address,
            'username'         => $address,
            'password'         => 'secret',
            'imapHost'         => '127.0.0.1',
            'imapPort'         => '1',
            'smtpHost'         => '127.0.0.1',
            'smtpPort'         => '1',
            'gmailCollectedBy' => (string) $gmail->id,
        ]]));

        self::assertResponseIsSuccessful();
        self::assertSame($gmail->id, $this->em->getRepository(Account::class)->findOneBy(['email' => $address])?->gmailCollectedBy?->id);
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /** @return list<SeverGmailifyLinksMessage> */
    private function queued(): array
    {
        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.maintenance');

        return array_values(array_filter(
            array_map(static fn (object $envelope): object => $envelope->getMessage(), $transport->getSent()),
            static fn (object $message): bool => $message instanceof SeverGmailifyLinksMessage,
        ));
    }

    private function token(KernelBrowser $client, string $formAction): string
    {
        $crawler = $client->request('GET', '/settings/aliases');

        self::assertResponseIsSuccessful();

        $form = $crawler->filter(sprintf('form[action="%s"]', $formAction));

        self::assertGreaterThan(0, $form->count(), sprintf('the panel renders a form posting to %s', $formAction));

        return (string) $form->filter('input[name="_token"]')->first()->attr('value');
    }

    private function reload(Account $account): Account
    {
        $this->em->clear();

        return $this->em->find(Account::class, $account->id);
    }

    private function boot(KernelBrowser $client): User
    {
        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (null === $user) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $client->loginUser($user);
        $client->disableReboot();

        $this->connection->beginTransaction();

        $this->em->createQuery(
            'UPDATE ' . Account::class . ' a SET a.mailEnabled = false WHERE a.usr = :usr',
        )->setParameter('usr', $user)->execute();

        $this->em->clear();

        return $this->em->find(User::class, $user->id);
    }

    private function account(User $user, string $email, bool $gmail): Account
    {
        $account = new Account();

        $account->usr       = $user;
        $account->name      = 'John Smith';
        $account->username  = $email;
        $account->email     = $email;
        $account->authType  = true === $gmail ? 'oauth2' : 'password';
        $account->mailEnabled = true;
        $account->isPrimary = false;
        $account->sortOrder = 0;
        $account->imapHost  = 'imap.example.test';

        if (true === $gmail) {
            $account->oauthProvider = 'google';
        }

        $this->em->persist($account);

        $primary = new EmailAlias($account, $email, EmailAliasSource::Manual, EmailAliasStatus::Primary);
        $account->addAlias($primary);
        $this->em->persist($primary);
        $this->em->flush();

        return $account;
    }
}

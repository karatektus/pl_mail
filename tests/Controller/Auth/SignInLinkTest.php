<?php

declare(strict_types=1);

namespace App\Tests\Controller\Auth;

use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\SendPasswordResetHandler;
use App\Infrastructure\Messaging\Message\SendPasswordResetMessage;
use App\Security\PasswordKdf;
use App\Tests\Support\User\SystemMailFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Invitations and password resets by one-time link (#97).
 *
 * What has to hold: "Forgot password?" says nothing about which addresses
 * exist; a link works once and not after it runs out; a new link ends the
 * earlier one; choosing a password signs the person out elsewhere; and an
 * administrator can copy a link whether or not system mail is set up.
 */
final class SignInLinkTest extends WebTestCase
{
    use SystemMailFixtures;

    private const string CHOSEN = 'a long password nobody else knows';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        // An address of its own per test: the reset limiter keys on it and
        // keeps its count between runs, as it must in production.
        $this->client->setServerParameter('REMOTE_ADDR', sprintf('2001:db8::%x:%x', random_int(0, 0xffff), random_int(0, 0xffff)));

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->useRecordingSender();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM system_mail_settings');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testForgotPasswordAnswersAlikeAndQueuesOnlyForAnAccount(): void
    {
        $this->withSender();
        $person = $this->person('forgetful');

        [$known, $queuedForKnown]     = $this->askForReset((string) $person->email);
        [$unknown, $queuedForUnknown] = $this->askForReset('nobody-' . uniqid('', true) . '@example.test');

        self::assertSame(
            str_replace((string) $person->email, '', $known),
            preg_replace('/nobody-[^ ]+@example\.test/', '', $unknown),
            'the answer differs by whether the address has an account',
        );
        self::assertCount(1, $queuedForKnown);
        self::assertSame($person->id, $queuedForKnown[0]->userId);
        self::assertCount(0, $queuedForUnknown);
        self::assertCount(0, $this->outbox->sent, 'the request itself sent mail, and took as long as that takes');
    }

    public function testForgotPasswordIsThrottledPerAddress(): void
    {
        $this->withSender();
        $person = $this->person('impatient');
        $queued = 0;

        for ($i = 0; $i < 5; ++$i) {
            $queued += count($this->askForReset(strtoupper((string) $person->email))[1]);
        }

        self::assertSame(3, $queued, 'other than three reset mails an hour went to one address');
    }

    public function testAResetLinkSetsThePasswordOnceAndSignsOutElsewhere(): void
    {
        $this->withSender();
        $person = $this->person('reset', locale: 'fr');
        $this->connection->insert('rememberme_token', [
            'series'   => 'series-' . uniqid(),
            'value'    => 'value',
            'lastused' => '2026-12-01 00:00:00',
            'class'    => User::class,
            'username' => $person->getUserIdentifier(),
        ]);

        static::getContainer()->get(SendPasswordResetHandler::class)(new SendPasswordResetMessage((int) $person->id));

        self::assertCount(1, $this->outbox->sent);

        $email = $this->outbox->sent[0]['email'];

        self::assertSame($person->email, $email->getTo()[0]->getAddress());
        self::assertSame('Réinitialiser votre mot de passe plMail', $email->getSubject());

        $link = $this->linkIn((string) $email->getTextBody());

        $this->choosePassword($link);

        self::assertResponseRedirects('/login');

        $this->em->clear();
        $fresh = $this->em->find(User::class, $person->id);

        self::assertNotNull($fresh);
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid(
            $fresh,
            PasswordKdf::derive(self::CHOSEN, (string) $fresh->kdfSalt, (int) $fresh->kdfIterations),
        ));
        self::assertSame(0, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM rememberme_token WHERE username = ?',
            [$person->getUserIdentifier()],
        ), 'a device that kept them signed in is still signed in');

        $this->client->request('GET', $link);

        self::assertResponseStatusCodeSame(410);
    }

    public function testALinkThatRanOutIsRefused(): void
    {
        $person = $this->person('late');
        $this->client->loginUser($this->person('admin', admin: true));

        $link = $this->copyLink($person);
        $this->connection->executeStatement('UPDATE user_token SET expires_at = NOW() - INTERVAL \'1 minute\'');
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', $link);

        self::assertResponseStatusCodeSame(410);
        self::assertSelectorExists('[data-password-link-invalid]');
    }

    public function testAnAdministratorCopiesALinkWithoutASenderAndANewOneEndsTheLast(): void
    {
        $person = $this->person('copied');
        $admin  = $this->person('admin', admin: true);
        $this->client->loginUser($admin);

        $this->client->request('GET', sprintf('/admin/users/%d/edit', $person->id));

        self::assertSelectorExists('[data-user-sign-in-link="reset"]');
        self::assertSelectorExists('[data-user-sign-in-link-copy]');
        self::assertSelectorNotExists('[data-user-sign-in-link-send]');

        $first  = $this->copyLink($person);
        $second = $this->copyLink($person);

        self::assertNotSame($first, $second);

        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $first);

        self::assertResponseStatusCodeSame(410);

        $this->client->request('GET', $second);

        self::assertResponseIsSuccessful();
    }

    public function testAnAdministratorInvitesSomebodyNew(): void
    {
        $this->withSender();
        $admin = $this->person('admin', admin: true, locale: 'de');
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/users/create');
        $address = 'invited-' . uniqid('', true) . '@example.test';

        $form = $crawler->filter('form[name="user_form"]')->form([
            'user_form[email]'     => $address,
            'user_form[nameFirst]' => 'Ida',
            'user_form[nameLast]'  => 'Invited',
        ]);
        $invite = $form['user_form[invite]'];
        self::assertInstanceOf(ChoiceFormField::class, $invite);
        $invite->tick();

        $this->client->submit($form);

        self::assertResponseIsSuccessful();

        $invited = $this->em->getRepository(User::class)->findOneBy(['email' => $address]);

        self::assertNotNull($invited);
        self::assertFalse($invited->hasUsablePassword, 'an invited person has a password nobody chose');
        self::assertFalse($invited->passwordChangeRequired);
        self::assertCount(1, $this->outbox->sent);
        self::assertSame($address, $this->outbox->sent[0]['email']->getTo()[0]->getAddress());
        self::assertStringStartsWith('Dein plMail-Konto', (string) $this->outbox->sent[0]['email']->getSubject(), 'an invitation is in the inviter\'s language');

        $this->client->request('GET', sprintf('/admin/users/%d/edit', $invited->id));

        self::assertSelectorExists('[data-user-sign-in-link="invitation"]');

        $this->client->getCookieJar()->clear();
        $this->choosePassword($this->linkIn((string) $this->outbox->sent[0]['email']->getTextBody()));

        self::assertResponseRedirects('/login');
    }

    public function testCreatingWithoutInvitingStillNeedsAPassword(): void
    {
        $this->client->loginUser($this->person('admin', admin: true));

        $crawler = $this->client->request('GET', '/admin/users/create');
        $form    = $crawler->filter('form[name="user_form"]')->form([
            'user_form[email]'     => 'pw-' . uniqid('', true) . '@example.test',
            'user_form[nameFirst]' => 'Pat',
            'user_form[nameLast]'  => 'Password',
        ]);

        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->outbox->sent);
    }

    private function withSender(): void
    {
        $mailbox = $this->mailbox($this->person('office'), managed: true, alias: 'noreply@example.test');
        $this->useSender($mailbox, 'noreply@example.test');
    }

    /**
     * The answer's text, and what the request queued: read straight away,
     * because the test client resets the in-memory queues between requests.
     *
     * @return array{string, list<SendPasswordResetMessage>}
     */
    private function askForReset(string $address): array
    {
        $crawler = $this->client->request('GET', '/password/forgot');

        $this->client->submit($crawler->filter('form[name="password_forgot"]')->form([
            'password_forgot[email]' => $address,
        ]));

        self::assertResponseIsSuccessful();

        return [
            trim((string) $this->client->getCrawler()->filter('[data-password-forgot-sent]')->text()),
            $this->queued(),
        ];
    }

    private function copyLink(User $person): string
    {
        $crawler = $this->client->request('GET', sprintf('/admin/users/%d/edit', $person->id));
        $token   = $crawler->filter('#admin-user-link-copy input[name="_token"]')->attr('value');

        $crawler = $this->client->request('POST', sprintf('/admin/users/%d/sign-in-link/copy', $person->id), ['_token' => $token]);

        self::assertResponseIsSuccessful();

        return trim($crawler->filter('[data-user-sign-in-link-url]')->text());
    }

    private function choosePassword(string $link): void
    {
        $crawler = $this->client->request('GET', $link);

        self::assertResponseIsSuccessful();

        $form       = $crawler->filter('form[name="required_password"]')->form();
        $salt       = base64_encode(random_bytes(PasswordKdf::SALT_BYTES));
        $iterations = (int) $form->get('required_password[new][iterations]')->getValue();

        $this->client->request('POST', $link, ['required_password' => [
            '_token' => $form->get('required_password[_token]')->getValue(),
            'new'    => [
                'authHash'   => PasswordKdf::derive(self::CHOSEN, $salt, $iterations),
                'salt'       => $salt,
                'iterations' => (string) $iterations,
            ],
        ]]);
    }

    private function linkIn(string $body): string
    {
        self::assertSame(1, preg_match('#https?://\S+/password/set/[A-Za-z0-9_-]+#', $body, $match), 'no link in: ' . $body);

        return $match[0];
    }

    private function queue(): InMemoryTransport
    {
        $queue = static::getContainer()->get('messenger.transport.export');
        self::assertInstanceOf(InMemoryTransport::class, $queue);

        return $queue;
    }

    /** @return list<SendPasswordResetMessage> */
    private function queued(): array
    {
        return array_values(array_filter(
            array_map(static fn (object $envelope): object => $envelope->getMessage(), $this->queue()->getSent()),
            static fn (object $message): bool => $message instanceof SendPasswordResetMessage,
        ));
    }
}

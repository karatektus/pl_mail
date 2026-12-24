<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Tests\Support\User\SystemMailFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Admin → System mail (#97): the administrator picks a mailbox and one of its
 * addresses, the test goes out from there in the administrator's language, and
 * without a sender the sign-in page offers no "Forgot password?".
 */
final class SystemMailControllerTest extends WebTestCase
{
    use SystemMailFixtures;

    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->useRecordingSender();
        $this->connection->beginTransaction();

        // Whatever an earlier run or the seed left: these tests start with none.
        $this->connection->executeStatement('DELETE FROM system_mail_settings');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnAliasIsPickedAndTheTestGoesOutFromIt(): void
    {
        $admin   = $this->person('admin', admin: true, locale: 'de');
        $mailbox = $this->mailbox($admin, alias: 'noreply@example.test');
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/system-mail');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-system-mail-none]');

        $this->client->submit($crawler->filter('form[name="system_mail"]')->form([
            'system_mail[sender]' => $mailbox->id . ':noreply@example.test',
        ]));

        self::assertResponseIsSuccessful();
        self::assertSame($mailbox->id, $this->settings()?->account?->id);
        self::assertSame('noreply@example.test', $this->settings()?->address);
        self::assertSelectorNotExists('[data-system-mail-none]');

        $token = $this->client->getCrawler()->filter('#admin-system-mail-test input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system-mail/test', ['_token' => $token]);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-system-mail-tested="sent"]');
        self::assertCount(1, $this->outbox->sent);

        $email = $this->outbox->sent[0]['email'];

        self::assertSame('noreply@example.test', $email->getFrom()[0]->getAddress());
        self::assertSame($admin->email, $email->getTo()[0]->getAddress());
        self::assertSame($mailbox->id, $this->outbox->sent[0]['account']->id);
        self::assertSame('plMail-Testnachricht', $email->getSubject(), 'the test is in the administrator\'s language');
    }

    public function testSomebodyElsesOwnMailboxIsNotOffered(): void
    {
        $admin   = $this->person('admin', admin: true);
        $other   = $this->person('colleague');
        $theirs  = $this->mailbox($other);
        $managed = $this->mailbox($other, managed: true);
        $this->client->loginUser($admin);

        $this->client->request('GET', '/admin/system-mail');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(sprintf('option[value^="%d:"]', $theirs->id));
        self::assertSelectorExists(sprintf('option[value^="%d:"]', $managed->id));

        // Nor accepted when posted anyway.
        $this->client->request('POST', '/admin/system-mail', ['system_mail' => [
            'sender' => $theirs->id . ':' . $theirs->email,
            '_token' => $this->client->getCrawler()->filter('input[name="system_mail[_token]"]')->attr('value'),
        ]]);

        self::assertNull($this->settings()?->account);
    }

    public function testWithoutASenderThereIsNoForgotPassword(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-login-forgot]');

        $this->client->request('GET', '/password/forgot');

        self::assertResponseStatusCodeSame(404);

        $mailbox = $this->mailbox($this->person('owner'), managed: true);
        $this->useSender($mailbox, (string) $mailbox->email);

        $this->client->request('GET', '/login');

        self::assertSelectorExists('[data-login-forgot]');

        $this->client->request('GET', '/password/forgot');

        self::assertResponseIsSuccessful();
    }

    public function testASenderThatMaySendNoMoreIsNone(): void
    {
        $owner   = $this->person('owner');
        $mailbox = $this->mailbox($owner, managed: true);
        $this->useSender($mailbox, (string) $mailbox->email);

        $mailbox->sendEnabled = false;
        $this->em->flush();

        $this->client->request('GET', '/password/forgot');

        self::assertResponseStatusCodeSame(404);
    }
}

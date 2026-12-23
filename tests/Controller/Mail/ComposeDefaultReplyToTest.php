<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use App\Tests\Support\Mail\OpensComposeWindow;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * #1237. A From address with a default Reply-To opens the compose window with
 * the row already open and filled, and the word on the From line gone — a
 * Reply-To that will be sent is never out of sight.
 */
final class ComposeDefaultReplyToTest extends WebTestCase
{
    use OpensComposeWindow;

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

    public function testTheFromAddressesDefaultOpensTheRowFilled(): void
    {
        $client = static::createClient();
        $this->account($this->boot($client), ['team@joder.dev', 'ann@joder.dev']);

        $crawler = $client->request('GET', '/compose/new', server: self::DOCK_FRAME);
        $chosen  = $crawler->filter('select[name$="[replyToAddresses][]"] option[selected]');

        self::assertResponseIsSuccessful();
        self::assertSame(['team@joder.dev', 'ann@joder.dev'], $chosen->each(static fn (Crawler $option): string => trim($option->text())));
        self::assertStringNotContainsString('hidden', $this->classOf($crawler, 'replyToField'));
        self::assertStringContainsString('hidden', $this->classOf($crawler, 'replyToBtn'));
    }

    private function classOf(Crawler $crawler, string $target): string
    {
        return (string) $crawler->filter(sprintf('[data-compose--compose-target="%s"]', $target))->attr('class');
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

    /**
     * @param list<string> $replyTo
     */
    private function account(User $user, array $replyTo): Account
    {
        $account = new Account();

        $account->usr         = $user;
        $account->name        = 'me@joder.dev';
        $account->username    = 'me@joder.dev';
        $account->email       = 'me@joder.dev';
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->isPrimary   = true;
        $account->sortOrder   = 0;
        $account->imapHost    = 'imap.example.test';

        $account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, $replyTo);

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** The sender lists on the settings page: folded behind their count, and each left as its reader left it. */
final class SenderListTest extends WebTestCase
{
    private const string EMAIL = 'sender-list@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = self::EMAIL;
        $user->nameFirst = 'Sender';
        $user->nameLast  = 'List';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        $this->client->loginUser($user);

        foreach (['/settings/images/senders', '/settings/as-sent'] as $action) {
            $token = $this->page()->filter('form[action="' . $action . '"] input[name="_token"]')->attr('value');

            $this->client->request('POST', $action, ['entries' => 'news@example.com example.org', '_token' => $token]);
        }
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function lists(): iterable
    {
        yield 'images' => ['images', 'trusted-image-sender', 'as-sent-entry'];
        yield 'shown as sent' => ['as_sent', 'as-sent-entry', 'trusted-image-sender'];
    }

    #[DataProvider('lists')]
    public function testAListIsFoldedUntilOpenedAndEachIsRememberedOnItsOwn(string $key, string $list, string $other): void
    {
        $page = $this->page();

        self::assertSame('2 senders', trim($this->list($page, $list)->filter('summary')->text()));
        self::assertNull($this->list($page, $list)->attr('open'));

        $this->toggle($page, ['key' => $key, 'collapsed' => false]);
        self::assertResponseIsSuccessful();

        $page = $this->page();

        self::assertNotNull($this->list($page, $list)->attr('open'));
        self::assertNull($this->list($page, $other)->attr('open'));

        $this->toggle($page, ['key' => $key, 'collapsed' => true]);

        self::assertNull($this->list($this->page(), $list)->attr('open'));
        self::assertNull($this->reread()->getSetting(User::SETTING_EXPANDED_SENDER_LISTS), 'the default is the absent key');
    }

    public function testAnUnknownListIsRefused(): void
    {
        $this->toggle($this->page(), ['key' => 'nonsense', 'collapsed' => false]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->reread()->expandedSenderLists);
    }

    public function testAPostWithoutATokenIsRefused(): void
    {
        $this->client->jsonRequest('POST', '/settings/sender-list', ['key' => 'images', 'collapsed' => false]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->reread()->expandedSenderLists);
    }

    private function page(): Crawler
    {
        return $this->client->request('GET', '/settings/reading');
    }

    private function list(Crawler $page, string $testid): Crawler
    {
        return $page->filter('details[data-testid="' . $testid . '-list"]');
    }

    /** @param array<string, mixed> $payload */
    private function toggle(Crawler $page, array $payload): void
    {
        $token = (string) $this->list($page, 'trusted-image-sender')->attr('data-admin--admin-panel-csrf-value');

        $this->client->jsonRequest('POST', '/settings/sender-list', $payload, ['HTTP_X_CSRF_TOKEN' => $token]);
    }

    private function reread(): User
    {
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}

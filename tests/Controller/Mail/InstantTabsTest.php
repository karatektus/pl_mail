<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Which requests for the inbox run on a copy of the session (#1302): what the
 * page reads by itself, with the setting on. Never a page somebody opened.
 */
final class InstantTabsTest extends WebTestCase
{
    private const array LOOK_AHEAD = ['HTTP_TURBO_FRAME' => 'inbox-list-frame', 'HTTP_X_SEC_PURPOSE' => 'prefetch'];
    private const array IN_PLACE   = ['HTTP_X_LIST_FRAGMENT' => 'inbox-list-frame'];

    private KernelBrowser $client;
    private Connection $connection;
    private User $user;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();

        $this->user              = new User();
        $this->user->email       = 'instant-tabs-' . bin2hex(random_bytes(4)) . '@example.test';
        $this->user->password    = 'not-a-real-hash';
        $this->user->nameFirst   = 'Instant';
        $this->user->nameLast    = 'Tabs';
        $this->user->instantTabs = true;

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($this->user);
        $em->flush();

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** @return iterable<string, array{array<string, string>, string, bool, bool}> */
    public static function requests(): iterable
    {
        yield 'a tab read ahead'                    => [self::LOOK_AHEAD, '/mail/inbox?tab=social', true, true];
        yield 'the open list, refreshed in place'   => [self::IN_PLACE, '/mail/inbox?tab=social', true, true];
        yield 'a whole page read ahead'             => [['HTTP_X_SEC_PURPOSE' => 'prefetch'], '/mail/inbox?tab=social', true, false];
        yield 'a page somebody opened'              => [[], '/mail/inbox?tab=social', true, false];
        yield 'a tab somebody clicked'              => [['HTTP_TURBO_FRAME' => 'inbox-list-frame'], '/mail/inbox?tab=social', true, false];
        yield 'with the setting off, a look ahead'  => [self::LOOK_AHEAD, '/mail/inbox?tab=social', false, false];
        yield 'with the setting off, a refresh'     => [self::IN_PLACE, '/mail/inbox?tab=social', false, false];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('requests')]
    #[IgnoreDeprecations] // A listener for one request.
    public function testOnlyWhatThePageReadsByItselfRunsOnACopy(array $headers, string $url, bool $setting, bool $copied): void
    {
        $this->user->instantTabs = $setting;
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $seen   = null;
        $listen = static function (ResponseEvent $event) use (&$seen): void {
            if (true === $event->isMainRequest()) {
                $storage = new \ReflectionProperty($event->getRequest()->getSession(), 'storage')->getValue($event->getRequest()->getSession());
                $seen    = MockArraySessionStorage::class === $storage::class;
            }
        };

        $dispatcher = static::getContainer()->get('event_dispatcher');
        $dispatcher->addListener(KernelEvents::RESPONSE, $listen, 2048);

        try {
            $this->client->request('GET', $url, server: $headers);
        } finally {
            $dispatcher->removeListener(KernelEvents::RESPONSE, $listen);
        }

        self::assertResponseIsSuccessful();
        self::assertSame($copied, $seen);
        self::assertSame([], array_filter(
            $this->client->getResponse()->headers->getCookies(),
            static fn ($cookie): bool => 'PHPSESSID' === $cookie->getName(),
        ));

        // And the reader is still signed in.
        $this->client->request('GET', '/mail/inbox');
        self::assertResponseIsSuccessful();
    }

    /** An order asked for is stored, whoever asks. */
    public function testAnOrderAskedForIsKept(): void
    {
        $this->client->request('GET', '/mail/inbox?sort=oldest', server: self::LOOK_AHEAD);
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/mail/inbox');
        self::assertSame('oldest', $this->client->getRequest()->getSession()->get('mail.list_sort'));
    }
}

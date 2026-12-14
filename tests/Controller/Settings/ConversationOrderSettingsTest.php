<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Settings → Reading: which way round an open conversation is drawn (#976).
 *
 * What the choice does to a conversation is ConversationNewestFirstTest's.
 * Here: that oldest first is the default and the absent key, that the choice
 * is kept and can be taken back, and that a post which names nothing moves
 * nothing.
 */
final class ConversationOrderSettingsTest extends WebTestCase
{
    private const string EMAIL = 'conversation-order-pref@plmail.test';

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
        $user->nameFirst = 'Conversation';
        $user->nameLast  = 'Order';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testOldestFirstForSomebodyWhoHasNeverBeenAsked(): void
    {
        self::assertFalse($this->reread()->conversationNewestFirst);

        $page = $this->client->request('GET', '/settings/reading');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('#card-conversation-order'));
        self::assertSame('oldest', $page->filter('input[name="order"]:checked')->attr('value'));
    }

    public function testNewestFirstAndBackToOldestFirst(): void
    {
        $this->post(['order' => 'newest']);

        self::assertResponseRedirects('/settings/reading#card-conversation-order');
        self::assertTrue($this->reread()->conversationNewestFirst);
        self::assertSame('newest', $this->client->request('GET', '/settings/reading')->filter('input[name="order"]:checked')->attr('value'));

        // Oldest first is the absent key again, not a stored false.
        $this->post(['order' => 'oldest']);

        self::assertFalse($this->reread()->conversationNewestFirst);
        self::assertNull($this->reread()->getSetting(User::SETTING_CONVERSATION_NEWEST_FIRST));
    }

    /** A post that does not name a choice, or names one that does not exist, does not move it. */
    public function testAPostWithoutAChoiceChangesNothing(): void
    {
        $this->post(['order' => 'newest']);
        $this->post([]);
        $this->post(['order' => 'sideways']);

        self::assertTrue($this->reread()->conversationNewestFirst);
    }

    public function testAPostWithoutATokenIsRefused(): void
    {
        $this->client->request('POST', '/settings/conversation-order', ['order' => 'newest']);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->reread()->conversationNewestFirst);
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): void
    {
        $page  = $this->client->request('GET', '/settings/reading');
        $token = (string) $page->filter('form[action="/settings/conversation-order"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/settings/conversation-order', $fields + ['_token' => $token]);
    }

    private function reread(): User
    {
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}

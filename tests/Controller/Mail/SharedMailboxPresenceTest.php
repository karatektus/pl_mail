<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Mail\ConversationPresence;
use App\Service\Mail\MailboxAccess;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use App\Tests\Support\Mercure\RecordingHub;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Who is reading or replying to a shared mailbox's conversation (#1052, step
 * 3 of #980): the beat, what the others are told over Mercure, what their
 * pages draw, and the entry running out.
 */
final class SharedMailboxPresenceTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private User $member;
    private AccountAccess $access;
    private RecordingHub $hub;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->hub   = new RecordingHub();
        $this->clock = new MockClock();
        $container->get('app.presence')->clear();
        $container->set(ConversationPresence::class, new ConversationPresence(
            $container->get('app.presence'),
            $container->get(MailboxAccess::class),
            $this->hub,
            new NullLogger(),
            $this->clock,
        ));

        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->account->managed = true;
        $this->member           = $this->person('Chris');

        $this->access            = AccountAccess::forUser($this->account, $this->member);
        $this->access->mailRight = MailRight::Read;
        $this->access->sendRight = SendRight::None;
        $this->em->persist($this->access);
        $this->em->flush();

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        static::getContainer()->get('app.presence')->clear();

        parent::tearDown();
    }

    public function testABeatIsShownToTheOthersAndToldToThem(): void
    {
        $thread = $this->thread('Order 4411');

        $this->beat($this->member, $thread, 'reading');
        self::assertResponseStatusCodeSame(204);

        self::assertCount(1, $this->hub->updates);
        self::assertSame(['mail/user/' . $this->user->id], $this->hub->updates[0]->getTopics(), 'the owner, not the one beating');
        $sent = json_decode($this->hub->updates[0]->getData(), true);
        self::assertSame(['presence.changed', $thread->id, $this->member->id, 'reading', 'Chris'], [$sent['type'], $sent['thread'], $sent['user'], $sent['state'], $sent['name']]);

        $this->client->loginUser($this->user);
        $list = $this->client->request('GET', '/mail/account/' . $this->account->id);
        $chip = $list->filter(sprintf('[data-row-presence-slot="%d"] [data-presence="%d"]', $thread->id, $this->member->id));
        self::assertCount(1, $chip);
        self::assertSame('reading', $chip->attr('data-presence-state'));
        self::assertStringContainsString('Chris is reading', $chip->text());

        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertStringContainsString('Chris is reading this conversation.', $page->filter(sprintf('[data-thread-presence-slot="%d"]', $thread->id))->text());
        self::assertCount(1, $page->filter('[data-controller~="mail--presence-beat"]'));

        // Never one's own.
        $this->client->loginUser($this->member);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(0, $page->filter('[data-presence]'));
    }

    public function testReplyingThenLeaving(): void
    {
        $thread = $this->thread('Order 4411');

        $this->beat($this->member, $thread, 'replying');

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertStringContainsString('Chris is writing a reply right now. Check before you answer too.', $page->filter('[data-thread-presence-slot]')->text());

        $this->beat($this->member, $thread, 'left');
        self::assertSame('left', json_decode($this->hub->updates[1]->getData(), true)['state']);

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(0, $page->filter('[data-presence]'));
    }

    /** Opening another conversation of the mailbox leaves the first. */
    public function testMovingOnLeavesTheFirstConversation(): void
    {
        $first  = $this->thread('Order 4411');
        $second = $this->thread('Invoice INV-2291');

        $this->beat($this->member, $first, 'reading');
        $this->beat($this->member, $second, 'reading');

        $told = array_map(static fn ($update): array => json_decode($update->getData(), true), $this->hub->updates);
        self::assertSame([[$first->id, 'reading'], [$first->id, 'left'], [$second->id, 'reading']], array_map(static fn (array $u): array => [$u['thread'], $u['state']], $told));

        // A late "left" from the first tab does not end the presence on the second.
        $this->beat($this->member, $first, 'left');

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/mail/thread/' . $second->id);
        self::assertCount(1, $page->filter(sprintf('[data-presence="%d"]', $this->member->id)));
    }

    public function testABeatRunsOut(): void
    {
        $thread = $this->thread('Order 4411');
        $this->beat($this->member, $thread, 'reading');

        $this->clock->sleep(ConversationPresence::TTL + 1);
        static::getContainer()->get(ConversationPresence::class)->reset();

        $this->client->loginUser($this->user);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);
        self::assertCount(0, $page->filter('[data-presence]'));
    }

    public function testOnlyThoseWhoReadASharedMailboxBeat(): void
    {
        $thread = $this->thread('Order 4411');

        $this->client->loginUser($this->person('Stranger'));
        $this->client->request('GET', '/mail/inbox');
        $this->client->request('POST', sprintf('/mail/thread/%d/presence', $thread->id), server: $this->ajax(), content: '{"state":"reading"}');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->member);
        $this->client->request('POST', sprintf('/mail/thread/%d/presence', $thread->id), server: ['HTTP_X_CSRF_TOKEN' => 'forged', 'CONTENT_TYPE' => 'application/json'], content: '{"state":"reading"}');
        self::assertResponseStatusCodeSame(403);

        // Not shared any more: nothing recorded, nobody told.
        $this->connection->executeStatement('DELETE FROM account_access WHERE id = ?', [$this->access->id]);

        $this->beat($this->user, $thread, 'reading');
        self::assertResponseStatusCodeSame(204);
        self::assertSame([], $this->hub->updates);
    }

    private function beat(User $who, MessageThread $thread, string $state): void
    {
        $this->client->loginUser($who);
        $this->client->request('GET', '/mail/inbox');
        $this->client->request('POST', sprintf('/mail/thread/%d/presence', $thread->id), server: $this->ajax(), content: json_encode(['state' => $state], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> the layout's `ajax` token, as the page carries it */
    private function ajax(): array
    {
        $meta = $this->client->getCrawler()->filter('meta[name="csrf-token"]');

        return ['HTTP_X_CSRF_TOKEN' => (string) $meta->attr('content'), 'CONTENT_TYPE' => 'application/json'];
    }

    private function person(string $first): User
    {
        $user            = new User();
        $user->email     = strtolower($first) . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = $first;
        $user->nameLast  = 'Weber';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}

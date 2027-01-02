<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\User\User\UserRepository;
use App\Tests\Support\Mail\OpensComposeWindow;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The undo send time is the person's (#1228): the send job is held for it,
 * the Undo is offered for two seconds less, and Off holds nothing and offers
 * nothing.
 *
 * Two numbers have to move together, and each failing alone is a different
 * bug. A hold that follows the setting while the toast keeps its old eight
 * seconds offers an Undo that outlives the hold at five seconds — the race
 * #1155's margin was there to prevent. A toast that follows while the hold
 * does not takes the cancel away early at thirty. So every case reads both:
 * the DelayStamp the job was dispatched with, and the window the response
 * hands the page.
 */
final class UndoSendDelayTest extends WebTestCase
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

    /** Nobody who never chose notices #1228: ten seconds held, eight offered. */
    public function testTheDefaultIsTheTenSecondsEverybodyHad(): void
    {
        $client  = static::createClient();
        $user    = $this->boot($client);
        $account = $this->account($user);

        $this->send($client, $account);

        self::assertResponseIsSuccessful();
        self::assertSame(10_000, $this->lastSend()?->last(DelayStamp::class)?->getDelay());
        self::assertSame('8000', $this->toastDuration($client));
    }

    /**
     * Hovering a toast stops its clock, but not the queue's. A "Sending…" that
     * waited for the pointer would offer an Undo for a mail already gone.
     */
    public function testTheSendingToastDoesNotPauseUnderThePointer(): void
    {
        $client  = static::createClient();
        $user    = $this->boot($client);
        $account = $this->account($user);

        $this->send($client, $account);

        $toast = $this->streamed($client)->filter('[data-ui--toast-pausable-value]');

        self::assertCount(1, $toast);
        self::assertSame('false', $toast->attr('data-ui--toast-pausable-value'));
    }

    public function testALongerChoiceHoldsLongerAndOffersUndoTwoSecondsLess(): void
    {
        $client  = static::createClient();
        $user    = $this->boot($client);
        $account = $this->account($user);

        $user->undoSendSeconds = 30;
        $this->em->flush();

        $this->send($client, $account);

        self::assertSame(30_000, $this->lastSend()?->last(DelayStamp::class)?->getDelay());
        self::assertSame('28000', $this->toastDuration($client));
    }

    /**
     * The shape the window stays open in takes the same window: its Send pill
     * is the cancel, and the element that arms it carries the duration.
     */
    public function testTheKeptOpenWindowCountsTheSameShorterWindow(): void
    {
        $client  = static::createClient();
        $user    = $this->boot($client);
        $account = $this->account($user);

        $user->undoSendSeconds = 5;
        $user->setSetting(User::SETTING_COMPOSE_SEND_FEEDBACK, User::SEND_FEEDBACK_HOLD);
        $this->em->flush();

        $this->send($client, $account);

        self::assertSame(5_000, $this->lastSend()?->last(DelayStamp::class)?->getDelay());
        self::assertSame(
            '3000',
            $this->streamed($client)->filter('[data-controller="compose--send-hold"]')->attr('data-compose--send-hold-delay-value'),
        );
    }

    /**
     * Off: the job goes with no hold at all, the window closes at once, and
     * there is no Undo anywhere — in either shape — because there is nothing
     * left to call off.
     */
    public function testOffSendsAtOnceAndOffersNoUndo(): void
    {
        $client  = static::createClient();
        $user    = $this->boot($client);
        $account = $this->account($user);

        $user->undoSendSeconds = 0;
        $this->em->flush();

        foreach ([User::SEND_FEEDBACK_OPTIMISTIC, User::SEND_FEEDBACK_HOLD] as $feedback) {
            $this->em->find(User::class, $user->id)?->setSetting(User::SETTING_COMPOSE_SEND_FEEDBACK, $feedback);
            $this->em->flush();
            $this->transport()->reset();

            $this->send($client, $account);

            self::assertResponseIsSuccessful();

            $envelope = $this->lastSend();

            self::assertNotNull($envelope, sprintf('%s: the mail is sent', $feedback));
            self::assertNull($envelope->last(DelayStamp::class), sprintf('%s: and not held', $feedback));

            $body = (string) $client->getResponse()->getContent();

            self::assertStringNotContainsString('/compose/undo/', $body, sprintf('%s: no Undo is offered', $feedback));
            self::assertStringNotContainsString('compose--send-hold', $body, sprintf('%s: nothing counts down', $feedback));
            self::assertStringContainsString('action="update" target="compose_dock"', $body, sprintf('%s: the window closes', $feedback));
        }
    }

    /**
     * And the window is not told to hold: its pill would otherwise read
     * "click to cancel" while the request is out, offering a cancel that has
     * nothing to call off.
     */
    public function testWithUndoOffTheKeptOpenWindowDoesNotInviteACancel(): void
    {
        $client  = static::createClient();
        $user    = $this->boot($client);
        $this->account($user);

        $user->setSetting(User::SETTING_COMPOSE_SEND_FEEDBACK, User::SEND_FEEDBACK_HOLD);
        $this->em->flush();

        self::assertSame('true', $this->holdSendValue($client), 'held while there is a hold');

        $this->em->find(User::class, $user->id)->undoSendSeconds = 0;
        $this->em->flush();

        self::assertSame('false', $this->holdSendValue($client));
    }

    /**
     * The property keeps only the offered choices and stores the default as
     * nothing, so a stored value no control could show reads as the default.
     */
    public function testOnlyTheOfferedChoicesAreKept(): void
    {
        $user = new User();

        self::assertSame(10, $user->undoSendSeconds);

        $user->undoSendSeconds = 20;
        self::assertSame(20, $user->getSetting(User::SETTING_COMPOSE_UNDO_SEND_SECONDS));

        $user->undoSendSeconds = 10;
        self::assertNull($user->getSetting(User::SETTING_COMPOSE_UNDO_SEND_SECONDS), 'the default is the absent value');

        $user->undoSendSeconds = 3_600;
        self::assertNull($user->getSetting(User::SETTING_COMPOSE_UNDO_SEND_SECONDS), 'a value off the list is not stored');

        $user->setSetting(User::SETTING_COMPOSE_UNDO_SEND_SECONDS, 7);
        self::assertSame(10, $user->undoSendSeconds, 'nor trusted when it is found stored');
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function send(KernelBrowser $client, Account $account): void
    {
        $crawler = $client->request('GET', '/compose/new', server: self::DOCK_FRAME);
        $token   = $crawler->filter('input[name="compose[_token]"]')->attr('value');

        $client->request('POST', '/compose/send', [
            'compose' => [
                '_token'      => $token,
                'account'     => $account->id . '|' . $account->email,
                'toAddresses' => ['rike@example.test'],
                'subject'     => 'Held',
                'bodyHtml'    => '<p>Wait for it.</p>',
            ],
        ], server: self::DOCK_FRAME);
    }

    /** The turbo-stream response, its templates' contents parsed as HTML. */
    private function streamed(KernelBrowser $client): Crawler
    {
        $body = (string) $client->getResponse()->getContent();

        return new Crawler((string) preg_replace('#</?template>#', '', $body));
    }

    /** How long the optimistic toast — and so its Undo — stays. */
    private function toastDuration(KernelBrowser $client): ?string
    {
        return $this->streamed($client)->filter('[data-ui--toast-duration-value]')->attr('data-ui--toast-duration-value');
    }

    private function holdSendValue(KernelBrowser $client): ?string
    {
        $crawler = $client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        return $crawler->filter('[data-compose--compose-hold-send-value]')->first()->attr('data-compose--compose-hold-send-value');
    }

    private function lastSend(): ?Envelope
    {
        foreach (array_reverse($this->transport()->getSent()) as $envelope) {
            if (true === $envelope->getMessage() instanceof SendMessageMessage) {
                return $envelope;
            }
        }

        return null;
    }

    private function transport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.export');

        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    // ── fixture ───────────────────────────────────────────────────────────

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

        // The fixtures live in a transaction rolled back in tearDown, so they
        // exist only on this connection — a rebooted kernel would build a new
        // one and see none of them.
        $client->disableReboot();

        $this->connection->beginTransaction();

        $this->em->createQuery(
            'UPDATE ' . Account::class . ' a SET a.mailEnabled = false WHERE a.usr = :usr',
        )->setParameter('usr', $user)->execute();

        $this->em->clear();
        $this->transport()->reset();

        return $this->em->find(User::class, $user->id);
    }

    private function account(User $user): Account
    {
        $email   = 'undo-send@joder.dev';
        $account = new Account();

        $account->usr         = $user;
        $account->name        = $email;
        $account->username    = $email;
        $account->email       = $email;
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->isPrimary   = true;
        $account->sortOrder   = 0;
        $account->imapHost    = 'imap.example.test';

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}

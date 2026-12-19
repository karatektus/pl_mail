<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Tests\Support\Mail\OpensComposeWindow;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The forward-quote fold, round-tripped: who may set it, what is stored, and
 * what the compose window is told.
 *
 * The storage convention is the assertion worth having: "folded" is the
 * default and is stored as NOTHING — the absent key — so a user who never
 * visited the setting and one who set it back to folded are the same user.
 * Only "open" writes.
 */
final class ComposeBehaviorTest extends WebTestCase
{
    use OpensComposeWindow;

    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';
    private const string PATH = '/settings/compose-behavior';

    private ?Account $account = null;

    protected function tearDown(): void
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);

        if (null !== $user = $this->find()) {
            $user->setSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED, null);
            $user->setSetting(User::SETTING_COMPOSE_DEFAULT_REPLY, null);
            $user->setSetting(User::SETTING_COMPOSE_UNDO_SEND_SECONDS, null);
        }

        // The window test's throwaway account — the PHPUnit seed admin has no
        // mailbox of their own, and /compose/new answers "connect an account"
        // instead of a window without one.
        if (null !== $this->account && null !== $this->account->id) {
            $em->remove($em->find(Account::class, $this->account->id) ?? $this->account);
        }

        $em->flush();

        parent::tearDown();
    }

    public function testOpenIsStoredAndFoldedIsUnstored(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', self::PATH, [
            'forwardQuoteCollapsed' => '0',
            '_token' => $this->token($client),
        ]);

        self::assertResponseRedirects();
        self::assertFalse(
            $this->reread()->getSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED, true),
        );

        $client->request('POST', self::PATH, [
            'forwardQuoteCollapsed' => '1',
            '_token' => $this->token($client),
        ]);

        // Back to the default means back to the absent key, not a stored true.
        self::assertNull(
            $this->reread()->getSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED),
        );
    }

    /** The default reply (#1139): Reply is the default and the absent key. */
    public function testReplyAllFirstIsStoredAndReplyIsUnstored(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', self::PATH, ['defaultReply' => 'reply_all', '_token' => $this->token($client)]);

        self::assertResponseRedirects();
        self::assertTrue($this->reread()->replyAllByDefault);
        self::assertNull(
            $this->reread()->getSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED),
            'a form that posts one choice leaves the others alone',
        );

        $client->request('POST', self::PATH, ['defaultReply' => 'reply', '_token' => $this->token($client)]);

        self::assertFalse($this->reread()->replyAllByDefault);
        self::assertNull($this->reread()->getSetting(User::SETTING_COMPOSE_DEFAULT_REPLY));
    }

    /**
     * The undo send time (#1228): a choice is stored, the default ten is the
     * absent key, and a value no control offers lands on the default.
     */
    public function testTheUndoSendTimeIsStoredOnlyWhenItIsAnOfferedChoice(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', self::PATH, ['undoSendSeconds' => '0', '_token' => $this->token($client)]);

        self::assertResponseRedirects();
        self::assertSame(0, $this->reread()->undoSendSeconds, 'Off is a choice, not the absent value');

        $client->request('POST', self::PATH, ['undoSendSeconds' => '3600', '_token' => $this->token($client)]);

        self::assertSame(10, $this->reread()->undoSendSeconds);
        self::assertNull($this->reread()->getSetting(User::SETTING_COMPOSE_UNDO_SEND_SECONDS));
    }

    /** The card draws the five choices with the stored one checked. */
    public function testTheCardOffersTheChoicesWithTheCurrentOneChecked(): void
    {
        [$client, $user] = $this->signedIn();

        $user->undoSendSeconds = 20;
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $crawler = $client->request('GET', '/settings/compose');
        $radios  = $crawler->filter('input[name="undoSendSeconds"]');

        self::assertSame(['0', '5', '10', '20', '30'], $radios->each(static fn ($radio): string => (string) $radio->attr('value')));
        self::assertSame('20', $crawler->filter('input[name="undoSendSeconds"][checked]')->attr('value'));
    }

    public function testATokenlessPostIsRefusedAndWritesNothing(): void
    {
        [$client] = $this->signedIn();

        $client->request('POST', self::PATH, ['forwardQuoteCollapsed' => '0']);

        self::assertSame(403, $client->getResponse()->getStatusCode());
        self::assertNull($this->reread()->getSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED));
    }

    public function testTheComposeWindowIsToldTheChoice(): void
    {
        [$client, $user] = $this->signedIn();

        $user->setSetting(User::SETTING_COMPOSE_FORWARD_QUOTE_COLLAPSED, false);

        $em = static::getContainer()->get(EntityManagerInterface::class);

        $this->account                 = new Account();
        $this->account->usr            = $user;
        $this->account->name           = 'Compose fixture';
        $this->account->email          = uniqid('compose-', true) . '@example.test';
        $this->account->username       = uniqid('compose-', true);
        $this->account->imapHost       = 'imap.example.test';
        $this->account->imapPort       = 993;
        $this->account->imapEncryption = 'ssl';
        $this->account->authType       = 'password';
        $this->account->mailEnabled    = true;
        $em->persist($this->account);
        $em->flush();

        $crawler = $client->request('GET', '/compose/new', server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertSame(
            'false',
            $crawler->filter('[data-compose--compose-collapse-forward-quote-value]')
                ->first()->attr('data-compose--compose-collapse-forward-quote-value'),
        );
    }

    /** @return array{KernelBrowser, User} */
    private function signedIn(): array
    {
        $client = static::createClient();

        $user = $this->find();

        if (null === $user) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $client->loginUser($user);

        return [$client, $user];
    }

    private function token(KernelBrowser $client): string
    {
        $crawler = $client->request('GET', '/settings/compose');

        return (string) $crawler
            ->filter('form[action$="/settings/compose-behavior"] input[name="_token"]')
            ->first()->attr('value');
    }

    private function reread(): User
    {
        static::getContainer()->get(EntityManagerInterface::class)->clear();

        $user = $this->find();

        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function find(): ?User
    {
        $user = static::getContainer()->get(UserRepository::class)
            ->findOneBy(['email' => self::ADMIN_EMAIL]);

        return $user instanceof User ? $user : null;
    }
}

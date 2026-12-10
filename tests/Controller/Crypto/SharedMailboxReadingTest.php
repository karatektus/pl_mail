<?php

declare(strict_types=1);

namespace App\Tests\Controller\Crypto;

use App\Domain\Enum\Crypto\ContactKeyOrigin;
use App\Domain\Enum\Crypto\ContactKeyStatus;
use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Crypto\MessageCrypto;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Crypto\ContactKey;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\MailboxKeyCopy;
use App\Entity\Crypto\ReceivingKey;
use App\Entity\Crypto\UserKey;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\System\InstanceSwitches;
use App\Tests\Command\MailFixtures;
use App\Tests\Support\Mail\SendsAjaxCsrf;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Reading encrypted mail in a shared mailbox (#1033), as far as the server
 * takes part: which keys a message opens with, whose contact keys it is
 * checked against, who hands its decrypted text in, and who may switch
 * keeping it on. The decryption itself is the browser's.
 */
final class SharedMailboxReadingTest extends WebTestCase
{
    use SendsAjaxCsrf;

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $owner;
    private User $reader;
    private User $organizer;
    private Account $mailbox;
    private Message $message;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->owner     = MailFixtures::user($this->em, 'owner');
        $this->reader    = MailFixtures::user($this->em, 'reader');
        $this->organizer = MailFixtures::user($this->em, 'organizer');

        $this->mailbox                = MailFixtures::account($this->em, $this->owner);
        $this->mailbox->email         = uniqid('desk-', true) . '@example.test';
        $this->mailbox->managed       = true;
        $this->mailbox->keepDecrypted = true;

        $this->share($this->reader, MailRight::Read);
        $this->share($this->organizer, MailRight::Organize);

        $thread                    = new MessageThread();
        $thread->account           = $this->mailbox;
        $thread->subject           = 'Sealed';
        $thread->normalizedSubject = 'sealed';
        $thread->lastMessageAt     = new \DateTimeImmutable('-1 hour');
        $thread->unreadCount       = 0;
        $thread->messageCount      = 1;
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $this->em->persist($thread);
        $this->message           = MailFixtures::message($this->em, $this->mailbox, 'Sealed');
        $this->message->thread   = $thread;
        $this->message->crypto   = MessageCrypto::PgpEncrypted;
        $this->message->bodyText = '';
        $this->message->bodyHtml = '';
        $this->em->flush();

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** A member opens it with the mailbox's keys, never their own. */
    public function testAMessageInASharedMailboxOpensWithTheMailboxsKeys(): void
    {
        $this->client->loginUser($this->reader);
        self::assertSame($this->mailbox->id, $this->mailboxValue());

        // The owner too, once the mailbox has a key of its own.
        $this->client->loginUser($this->owner);
        self::assertSame(0, $this->mailboxValue(), 'their own keys, until the mailbox has one');

        $this->key();
        $this->client->loginUser($this->owner);
        self::assertSame($this->mailbox->id, $this->mailboxValue());
    }

    /** The keys known for a sender in a shared mailbox are the mailbox's. */
    public function testTheSendersKeysAreTheMailboxsOwn(): void
    {
        $from = (string) $this->message->fromAddress;
        $this->em->persist(new ContactKey($this->owner, $from, str_repeat('e', 40), "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nx\n-----END PGP PUBLIC KEY BLOCK-----", ContactKeyOrigin::Manual, ContactKeyStatus::Current, null, new \DateTimeImmutable()));
        $this->em->flush();

        $this->client->loginUser($this->reader);
        $this->client->request('GET', '/contact-keys/sender', ['email' => $from, 'account' => $this->mailbox->id]);
        self::assertSame([str_repeat('e', 40)], array_column($this->json(), 'fingerprint'));

        // Somebody the mailbox is not shared with gets their own, i.e. none.
        $this->client->loginUser(MailFixtures::user($this->em, 'outsider'));
        $this->client->request('GET', '/contact-keys/sender', ['email' => $from, 'account' => $this->mailbox->id]);
        self::assertSame([], $this->json());
    }

    /** Keeping a sender's key changes the mailbox: not for a reader. */
    public function testOnlyAnOrganizerKeepsASendersKeyFromTheBanner(): void
    {
        foreach ([[$this->reader, 403], [$this->organizer, 302]] as [$person, $status]) {
            $this->client->loginUser($person);
            $page = $this->client->request('GET', sprintf('/mail/thread/%d', $this->threadId()));

            self::assertSame(403 === $status ? 'false' : 'true', $page->filter('[data-testid="crypto-attached-key-inside"]')->attr('data-may-keep'));

            $this->client->request('POST', sprintf('/contact-keys/message/%d/lookup', $this->message->id), [
                '_token' => (string) $page->filter('[data-testid="crypto-attached-key-inside"] input[name="_token"]')->attr('value'),
            ]);

            self::assertResponseStatusCodeSame($status);
        }
    }

    /**
     * Any holder catches up on a mailbox that keeps decrypted mail, and only
     * a holder hands the text in.
     */
    public function testHoldersDecryptAKeepingMailboxInTheBackground(): void
    {
        $key = $this->key();

        $this->client->loginUser($this->reader);
        $this->client->request('GET', '/mail/decrypted/pending');
        self::assertSame([], array_column($this->json()['messages'], 'id'), 'no copy, nothing to open');

        $mime = "Content-Type: text/plain; charset=utf-8\r\n\r\nShared mango.";
        $this->client->request('POST', sprintf('/mail/message/%d/plaintext', $this->message->id), server: $this->ajaxCsrf($this->client) + ['CONTENT_TYPE' => 'application/octet-stream'], content: $mime);
        self::assertResponseStatusCodeSame(403);

        $this->copy($key, $this->reader);
        $this->client->loginUser($this->reader);
        $this->client->request('GET', '/mail/decrypted/pending');
        $pending = $this->json()['messages'];
        self::assertSame([$this->message->id], array_column($pending, 'id'));
        self::assertSame($this->mailbox->id, $pending[0]['mailbox']);

        $this->client->request('POST', sprintf('/mail/message/%d/plaintext', $this->message->id), server: $this->ajaxCsrf($this->client) + ['CONTENT_TYPE' => 'application/octet-stream'], content: $mime);
        self::assertResponseStatusCodeSame(204);
    }

    public function testOnlySomebodyWhoManagesTheMailboxSwitchesKeepingOff(): void
    {
        $this->client->loginUser($this->reader);
        $this->client->request('POST', sprintf('/settings/encryption/decrypted/%d', $this->mailbox->id), [
            '_token' => 'irrelevant: refused before the token is read',
            'keep'   => '0',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->share($manager = MailFixtures::user($this->em, 'manager'), MailRight::Read, manage: true);
        $this->client->loginUser($manager);
        $page = $this->client->request('GET', '/settings/encryption');
        $form = $page->filter(sprintf('form[action="/settings/encryption/decrypted/%d"]', $this->mailbox->id));
        self::assertGreaterThan(0, $form->count(), 'offered to a manager');

        $this->client->request('POST', sprintf('/settings/encryption/decrypted/%d', $this->mailbox->id), [
            '_token' => (string) $form->filter('input[name="_token"]')->attr('value'),
            'keep'   => '0',
        ]);
        self::assertResponseRedirects();

        $this->em->clear();
        self::assertFalse($this->em->find(Account::class, $this->mailbox->id)->keepDecrypted);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function mailboxValue(): int
    {
        $page = $this->client->request('GET', sprintf('/mail/thread/%d', $this->threadId()));
        self::assertResponseIsSuccessful();

        return (int) $page->filter('[data-controller="mail--encrypted-message"]')->attr('data-mail--encrypted-message-mailbox-value');
    }

    private function threadId(): int
    {
        return (int) $this->connection->fetchOne('SELECT thread_id FROM message WHERE id = ?', [$this->message->id]);
    }

    private function key(): MailboxKey
    {
        $key = new MailboxKey($this->em->find(Account::class, $this->mailbox->id), str_repeat('a', 40), "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nx\n-----END PGP PUBLIC KEY BLOCK-----", "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\nx\n-----END PGP PRIVATE KEY BLOCK-----", MailboxKeyOrigin::Generated, null, null, null);
        $this->em->persist($key);
        $this->em->flush();

        return $key;
    }

    private function copy(MailboxKey $key, User $holder): void
    {
        // Requests in between may have cleared the entity manager.
        $key    = $this->em->find(MailboxKey::class, $key->id);
        $holder = $this->em->find(User::class, $holder->id);

        $userKey = new UserKey($holder, 'wrapped');
        $this->em->persist($userKey);

        $receiving = new ReceivingKey($userKey, bin2hex(random_bytes(20)), "-----BEGIN PGP PUBLIC KEY BLOCK-----\n\nx\n-----END PGP PUBLIC KEY BLOCK-----", "-----BEGIN PGP PRIVATE KEY BLOCK-----\n\nx\n-----END PGP PRIVATE KEY BLOCK-----", 'sealed');
        $this->em->persist($receiving);
        $this->em->persist(new MailboxKeyCopy($key, $receiving, "-----BEGIN PGP MESSAGE-----\n\nx\n-----END PGP MESSAGE-----", null));
        $this->em->flush();
    }

    private function share(User $member, MailRight $mail, bool $manage = false): void
    {
        $access            = AccountAccess::forUser($this->em->find(Account::class, $this->mailbox->id), $this->em->find(User::class, $member->id));
        $access->mailRight = $mail;
        $access->sendRight = SendRight::None;
        $access->manage    = $manage;
        $this->em->persist($access);
        $this->em->flush();
    }

    /** @return array<mixed> */
    private function json(): array
    {
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}

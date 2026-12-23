<?php

declare(strict_types=1);

namespace App\Tests\Migrations;

use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261224110000;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which conversations a reply draft had renamed get their subject back (#1223),
 * and which keep the one they have.
 *
 * Against rows, prepared as Doctrine Migrations runs it, like
 * CanonicalFlagsMigrationTest: prepared is also what would choke on a `?` in
 * the statement, which the migration's pattern avoids.
 */
final class ReplyRenamedThreadSubjectMigrationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->account = $this->seedAccount($this->seedUser());
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAConversationRenamedByAReplyGetsItsSubjectBack(): void
    {
        $thread = $this->thread('Re: Bookshelf dimensions', [
            ['Bookshelf dimensions', '-2 hours', false],
            ['Re: Bookshelf dimensions', null, true],
        ]);

        $this->migrate();

        self::assertSame('Bookshelf dimensions', $this->subjectOf($thread));
    }

    /** The reply was sent since, and its copy is no draft: still repaired. */
    public function testSoIsOneWhoseReplyHasBeenSent(): void
    {
        $thread = $this->thread('AW: Angebot und Rechnung', [
            ['Angebot und Rechnung', '-2 hours', false],
            ['AW: Angebot und Rechnung', '-1 hour', false],
        ]);

        $this->migrate();

        self::assertSame('Angebot und Rechnung', $this->subjectOf($thread));
    }

    /** The first mail synced here was a reply: "Re:" is the subject it was created with. */
    public function testAConversationThatBeganWithAReplyKeepsItsSubject(): void
    {
        $thread = $this->thread('Re: Quarterly figures', [
            ['Re: Quarterly figures', '-2 hours', false],
            ['Re: Quarterly figures', '-1 hour', false],
        ]);

        $this->migrate();

        self::assertSame('Re: Quarterly figures', $this->subjectOf($thread));
    }

    /** A subject that is not the first one with a prefix in front is somebody's own. */
    public function testASubjectThatIsNotAPrefixedCopyIsLeftAlone(): void
    {
        $thread = $this->thread('Re: Something else entirely', [
            ['Bookshelf dimensions', '-2 hours', false],
        ]);

        $this->migrate();

        self::assertSame('Re: Something else entirely', $this->subjectOf($thread));
    }

    /** A thread that is only a draft has no first message to go back to. */
    public function testADraftOnItsOwnIsLeftAlone(): void
    {
        $thread = $this->thread('Re: Notes', [['Re: Notes', null, true]]);

        $this->migrate();

        self::assertSame('Re: Notes', $this->subjectOf($thread));
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function migrate(): void
    {
        // The migrations directory is read by Doctrine's own loader, not by
        // Composer, so nothing has autoloaded the class by the time a test runs.
        require_once dirname(__DIR__, 2) . '/migrations/Version20261224110000.php';

        $migration = new Version20261224110000($this->connection, new NullLogger());
        $migration->up(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->connection->prepare($query->getStatement())->executeStatement();
        }

        $this->em->clear();
    }

    private function subjectOf(int $thread): mixed
    {
        return $this->connection->fetchOne('SELECT subject FROM message_thread WHERE id = ?', [$thread]);
    }

    /** @param list<array{string, string|null, bool}> $messages subject, received, draft */
    private function thread(string $subject, array $messages): int
    {
        $thread                    = new MessageThread();
        $thread->account           = $this->account;
        $thread->subject           = $subject;
        $thread->normalizedSubject = mb_strtolower($subject);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable();
        $thread->messageCount      = count($messages);
        $this->em->persist($thread);

        foreach ($messages as $index => [$messageSubject, $received, $draft]) {
            $message                 = new Message();
            $message->account        = $this->account;
            $message->thread         = $thread;
            $message->subject        = $messageSubject;
            $message->fromAddress    = 'sender@example.test';
            $message->messageId      = sprintf('<subject-%s-%d@example.test>', uniqid('', true), $index);
            $message->receivedAt     = null === $received ? null : new DateTimeImmutable($received);
            $message->sentAt         = $message->receivedAt;
            $message->flags          = $draft ? [MessageFlag::DRAFT->value] : [];
            $message->hasAttachments = false;
            $thread->addMessage($message);
            $this->em->persist($message);
        }

        $this->em->flush();

        return (int) $thread->id;
    }

    private function seedAccount(User $user): Account
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'Subject fixture';
        $account->email          = 'subject-' . uniqid('', true) . '@example.test';
        $account->username       = uniqid('subject-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = AuthType::Password->value;
        $account->mailEnabled    = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function seedUser(): User
    {
        $user            = new User();
        $user->email     = 'subject-migration-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Subject';
        $user->nameLast  = 'Migration';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }
}

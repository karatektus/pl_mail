<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\SafeHtmlWideScreenMediaBackfillTask;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use Dom\HTMLDocument;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * How mail stored with its phone layout gets its desktop layout back.
 *
 * The stored copy is what is wrong, not the mail: bodyHtml still has its
 * minimum-width media query, and bodyHtmlSafe was written while the inliner
 * left every media query out. Sanitising again repairs it, with no mail
 * server involved.
 */
final class SafeHtmlWideScreenMediaBackfillTest extends KernelTestCase
{
    private const string PHONE_FIRST = '<html><head><style>p{display:block}@media only screen and (min-width:640px){.x{color:red}p{display:table-cell}}</style></head><body><p>Hallo</p></body></html>';

    private EntityManagerInterface $em;
    private Connection $connection;
    private SafeHtmlWideScreenMediaBackfillTask $task;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->task       = $container->get(SafeHtmlWideScreenMediaBackfillTask::class);

        $this->connection->beginTransaction();
        $this->seed();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testItGivesTheMailItsDesktopLayout(): void
    {
        // What the sanitizer used to write: the desktop rule lost.
        $message = $this->message(self::PHONE_FIRST, '<p style="display: block">Hallo</p>');
        $id      = (int) $message->id;

        self::assertSame(Command::SUCCESS, $this->runTask());

        $paragraph = HTMLDocument::createFromString((string) $this->reload($id)->bodyHtmlSafe, LIBXML_NOERROR, 'UTF-8')->querySelector('p');

        self::assertSame('640{display:table-cell}', $paragraph?->getAttribute('data-plmail-wide'));
    }

    /** The sender's own copy is what the repair reads, and stays as it was. */
    public function testItLeavesTheRawBodyAlone(): void
    {
        $message = $this->message(self::PHONE_FIRST, '');
        $id      = (int) $message->id;

        $this->runTask();

        self::assertSame(self::PHONE_FIRST, $this->reload($id)->bodyHtml);
    }

    /** A body with no minimum-width query is not in the walk, and keeps its copy. */
    public function testItLeavesABodyWithoutAMinimumWidthAlone(): void
    {
        $message = $this->message('<html><head><style>p { margin: 0 } @media (max-width: 620px) { p { display: none } }</style></head><body><p>Hallo</p></body></html>', '<p>stale</p>');
        $id      = (int) $message->id;

        $this->runTask();

        self::assertSame('<p>stale</p>', (string) $this->reload($id)->bodyHtmlSafe);
    }

    private function runTask(): int
    {
        return $this->task->run(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
    }

    private function reload(int $id): Message
    {
        $message = $this->em->getRepository(Message::class)->find($id);

        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    private function message(string $bodyHtml, string $bodyHtmlSafe): Message
    {
        $message                 = new Message();
        $message->account        = $this->account;
        $message->subject        = 'Newsletter';
        $message->fromAddress    = 'sender@example.test';
        $message->receivedAt     = new DateTimeImmutable();
        $message->hasAttachments = false;
        $message->messageId      = sprintf('<%s@example.test>', uniqid('', true));
        $message->bodyHtml       = $bodyHtml;
        $message->bodyHtmlSafe   = $bodyHtmlSafe;

        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function seed(): void
    {
        $user            = new User();
        $user->email     = 'wide-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Wide';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = 'Wide Fixture';
        $account->username       = 'wide-fixture@example.test';
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);
        $this->em->flush();

        $this->account = $account;
    }
}

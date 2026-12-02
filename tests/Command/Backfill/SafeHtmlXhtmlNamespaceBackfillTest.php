<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\SafeHtmlXhtmlNamespaceBackfillTask;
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
 * How mail stored without its stylesheet gets it back.
 *
 * The stored copy is what is wrong, not the mail: bodyHtml still has its
 * `<style>`, and bodyHtmlSafe was written while the inliner matched nothing in
 * a mail that declared the XHTML namespace. Sanitising again repairs it, with
 * no mail server involved.
 */
final class SafeHtmlXhtmlNamespaceBackfillTest extends KernelTestCase
{
    private const string XHTML = '<html xmlns="http://www.w3.org/1999/xhtml"><head><style>p { margin: 0 }</style></head><body><p>Hallo</p></body></html>';

    private EntityManagerInterface $em;
    private Connection $connection;
    private SafeHtmlXhtmlNamespaceBackfillTask $task;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->task       = $container->get(SafeHtmlXhtmlNamespaceBackfillTask::class);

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

    public function testItPutsTheStylesheetBackOnTheMail(): void
    {
        // What the sanitizer used to write: the paragraph without its rule.
        $message = $this->message(self::XHTML, '<p>Hallo</p>');
        $id      = (int) $message->id;

        self::assertSame(Command::SUCCESS, $this->runTask());

        $paragraph = HTMLDocument::createFromString((string) $this->reload($id)->bodyHtmlSafe, LIBXML_NOERROR, 'UTF-8')->querySelector('p');

        self::assertSame('margin: 0', $paragraph?->getAttribute('style'));
    }

    /** The sender's own copy is what the repair reads, and stays as it was. */
    public function testItLeavesTheRawBodyAlone(): void
    {
        $message = $this->message(self::XHTML, '');
        $id      = (int) $message->id;

        $this->runTask();

        self::assertSame(self::XHTML, $this->reload($id)->bodyHtml);
    }

    /** A body without the namespace is not in the walk, and keeps its copy. */
    public function testItLeavesABodyWithoutTheNamespaceAlone(): void
    {
        $message = $this->message('<html><head><style>p { margin: 0 }</style></head><body><p>Hallo</p></body></html>', '<p>stale</p>');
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
        $user->email     = 'xhtml-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Xhtml';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = 'Xhtml Fixture';
        $account->username       = 'xhtml-fixture@example.test';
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

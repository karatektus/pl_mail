<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\SafeHtmlMediaQueryBackfillTask;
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
 * How mail stored with its phone layout inlined gets its desktop layout back.
 *
 * The stored copy is what is wrong, not the mail: bodyHtml still has its
 * media query, and bodyHtmlSafe was written while the inliner read the rules
 * inside `@media(` as rules for every screen. Sanitising again repairs it,
 * with no mail server involved.
 */
final class SafeHtmlMediaQueryBackfillTest extends KernelTestCase
{
    private const string MINIFIED = '<html><head><style>p{margin:0}@media(max-width:620px){.x{color:red}p{display:none}}</style></head><body><p>Hallo</p></body></html>';

    private EntityManagerInterface $em;
    private Connection $connection;
    private SafeHtmlMediaQueryBackfillTask $task;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->task       = $container->get(SafeHtmlMediaQueryBackfillTask::class);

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

    public function testItTakesTheNarrowScreenRuleOffTheMail(): void
    {
        // What the sanitizer used to write: the phone rule inlined.
        $message = $this->message(self::MINIFIED, '<p style="margin: 0; display: none">Hallo</p>');
        $id      = (int) $message->id;

        self::assertSame(Command::SUCCESS, $this->runTask());

        $paragraph = HTMLDocument::createFromString((string) $this->reload($id)->bodyHtmlSafe, LIBXML_NOERROR, 'UTF-8')->querySelector('p');

        self::assertSame('margin: 0', $paragraph?->getAttribute('style'));
    }

    /** The sender's own copy is what the repair reads, and stays as it was. */
    public function testItLeavesTheRawBodyAlone(): void
    {
        $message = $this->message(self::MINIFIED, '');
        $id      = (int) $message->id;

        $this->runTask();

        self::assertSame(self::MINIFIED, $this->reload($id)->bodyHtml);
    }

    /** A media query the library always recognised is not in the walk, and the body keeps its copy. */
    public function testItLeavesABodyWithARecognisedMediaQueryAlone(): void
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
        $user->email     = 'media-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Media';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = 'Media Fixture';
        $account->username       = 'media-fixture@example.test';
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

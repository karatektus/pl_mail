<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\SafeHtmlNarrowScreenMediaBackfillTask;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Dom\HTMLDocument;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * How desktop-first mail stored without its mobile rules gets them back (#1325).
 *
 * bodyHtml still holds the sender's maximum-width media queries; re-sanitizing
 * populates data-plmail-narrow on bodyHtmlSafe without touching bodyHtml.
 */
final class SafeHtmlNarrowScreenMediaBackfillTest extends KernelTestCase
{
    private const string DESKTOP_FIRST = '<html><head><style>'
        . '.box{width:600px}@media only screen and (max-width:600px){.box{width:100% !important;color:red}}'
        . '</style></head><body><table class="box" style="width:600px"><tr><td>Hallo</td></tr></table></body></html>';

    private EntityManagerInterface $em;
    private Connection $connection;
    private SafeHtmlNarrowScreenMediaBackfillTask $task;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->task       = $container->get(SafeHtmlNarrowScreenMediaBackfillTask::class);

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

    public function testItGivesDesktopFirstMailItsMobileLayout(): void
    {
        $message = $this->message(self::DESKTOP_FIRST, '<table style="width: 600px"><tbody><tr><td>Hallo</td></tr></tbody></table>');
        $id      = (int) $message->id;

        self::assertSame(Command::SUCCESS, $this->runTask());

        $table = HTMLDocument::createFromString((string) $this->reload($id)->bodyHtmlSafe, LIBXML_NOERROR, 'UTF-8')->querySelector('table');

        self::assertSame('600{width:100%}', $table?->getAttribute('data-plmail-narrow'));
    }

    public function testItLeavesTheRawBodyAlone(): void
    {
        $message = $this->message(self::DESKTOP_FIRST, '');
        $id      = (int) $message->id;

        $this->runTask();

        self::assertSame(self::DESKTOP_FIRST, $this->reload($id)->bodyHtml);
    }

    public function testItLeavesABodyWithoutAMaximumWidthAlone(): void
    {
        $message = $this->message(
            '<html><head><style>p { margin: 0 } @media (min-width: 640px) { p { display: table-cell } }</style></head><body><p>Hallo</p></body></html>',
            '<p>stale</p>',
        );
        $id = (int) $message->id;

        $this->runTask();

        self::assertSame('<p>stale</p>', (string) $this->reload($id)->bodyHtmlSafe);
    }

    /**
     * `max-width` as an inline style is on nearly every newsletter's outer
     * table; only a maximum width inside a media query puts a body in the set.
     */
    public function testAnInlineMaximumWidthDoesNotPutABodyInTheSet(): void
    {
        $before = $this->task->countCandidates(null);

        $message = $this->message(
            '<html><head><style>@media (min-width: 640px) { p { display: table-cell } }</style></head>'
            . '<body><table style="max-width:600px"><tr><td><p>Hallo</p></td></tr></table></body></html>',
            '<p>stale</p>',
        );
        $id = (int) $message->id;

        self::assertSame($before, $this->task->countCandidates(null));

        $this->message(self::DESKTOP_FIRST, '');

        self::assertSame($before + 1, $this->task->countCandidates(null));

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
        $user->email     = 'narrow-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Narrow';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = 'Narrow Fixture';
        $account->username       = 'narrow-fixture@example.test';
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

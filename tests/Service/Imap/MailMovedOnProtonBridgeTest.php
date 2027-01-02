<?php

declare(strict_types=1);

namespace App\Tests\Service\Imap;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageLocation;
use App\Infrastructure\ImapClient\ImapLoop;
use App\Infrastructure\ImapClient\ImapSession;
use App\Service\Imap\ImapCopies;
use App\Tests\Infrastructure\ImapClient\FakeImapServer;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Mail moved in another client, on a server that refuses a search finding
 * nothing (#1366).
 *
 * Proton Mail Bridge answers `UID SEARCH UID n` for a UID that is gone with
 * `NO no such message` (#219). That is exactly what the copy a move left
 * behind finds, so ImapCopies took the refusal as "no answer" and kept the
 * copy until the folder's next full listing. MailMovedElsewhereTest covers
 * the move itself on Dovecot, which answers an empty SEARCH; this is the
 * server that does not, scripted, since Bridge cannot run in the test stack.
 */
final class MailMovedOnProtonBridgeTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;
    private FakeImapServer $server;
    private ImapSession $session;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->server = new FakeImapServer(static::getContainer()->get(ImapLoop::class), ['INBOX' => [], 'Spam' => []]);
        $this->server->on('UID FETCH', fn (string $arguments): array => $this->index($arguments));
        $this->session = $this->server->session();
    }

    protected function tearDown(): void
    {
        $this->session->logout();
        $this->server->stop();

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testACopyBridgeSaysIsGoneIsForgotten(): void
    {
        $this->bridgeSearch(strict: false);
        $moved = $this->stored('moved', spamUid: 7);

        $this->server->messages['INBOX'][3] = $this->mail('moved');
        $this->attach([3]);

        self::assertSame([['INBOX', 3]], $this->locations($moved));
    }

    /**
     * Refused as a whole for the one UID that is gone: asked again one UID at
     * a time, so the copy that is left stays and the moved one goes.
     */
    public function testASetRefusedForOneGoneUidIsAskedOneByOne(): void
    {
        $this->bridgeSearch(strict: true);
        $moved  = $this->stored('moved', spamUid: 7);
        $copied = $this->stored('copied', spamUid: 8);

        $this->server->messages['Spam'][8]  = $this->mail('copied');
        $this->server->messages['INBOX'][3] = $this->mail('moved');
        $this->server->messages['INBOX'][4] = $this->mail('copied');
        $this->attach([3, 4]);

        self::assertSame([['INBOX', 3]], $this->locations($moved));
        self::assertSame([['Spam', 8], ['INBOX', 4]], $this->locations($copied));
        self::assertContains('UID SEARCH UID 7', $this->server->received('UID SEARCH'));
        self::assertContains('UID SEARCH UID 8', $this->server->received('UID SEARCH'));
    }

    /** Any other refusal is no answer: the copy stays until the folder's own listing. */
    public function testAnotherRefusalKeepsTheCopy(): void
    {
        $this->server->on('UID SEARCH', static fn (): array => ['NO [SERVERBUG] try again later']);
        $moved = $this->stored('moved', spamUid: 7);

        $this->server->messages['INBOX'][3] = $this->mail('moved');
        $this->attach([3]);

        self::assertSame([['Spam', 7], ['INBOX', 3]], $this->locations($moved));
    }

    // ---------------------------------------------------------------- helpers

    /**
     * UID SEARCH the way Bridge answers it: `NO no such message` where nothing
     * matches. Strict also refuses a set of which any one UID is gone, the
     * worst a server could do with the same words.
     */
    private function bridgeSearch(bool $strict): void
    {
        $this->server->on('UID SEARCH', function (string $arguments) use ($strict): array {
            self::assertSame(1, preg_match('~^UID ([\d,:]+)$~', $arguments, $match));

            $asked = self::uids($match[1]);
            $held  = array_keys($this->server->messages[$this->selected()] ?? []);
            $found = array_values(array_intersect($asked, $held));

            if ([] === $found || (true === $strict && count($found) < count($asked))) {
                return ['NO no such message'];
            }

            return ['* SEARCH ' . implode(' ', $found), 'OK done'];
        });
    }

    /** The index ImapCopies asks for: size, Message-ID and flags, nothing else. */
    private function index(string $arguments): array
    {
        self::assertSame(1, preg_match('~^([\d,:]+) ~', $arguments, $match));

        $held  = $this->server->messages[$this->selected()] ?? [];
        $lines = [];

        foreach (self::uids($match[1]) as $sequence => $uid) {
            $raw = $held[$uid] ?? null;

            if (null === $raw) {
                continue;
            }

            $header  = "Message-ID: <{$this->idIn($raw)}>\r\n\r\n";
            $lines[] = sprintf(
                "* %d FETCH (UID %d FLAGS () RFC822.SIZE %d BODY[HEADER.FIELDS (MESSAGE-ID)] {%d}\r\n%s)",
                $sequence + 1,
                $uid,
                strlen($raw),
                strlen($header),
                $header,
            );
        }

        return [...$lines, 'OK done'];
    }

    /** @return list<int> the UIDs a set as sent names: `7`, `3:4`, `3,5:6` */
    private static function uids(string $set): array
    {
        $uids = [];

        foreach (explode(',', $set) as $part) {
            [$low, $high] = array_map('intval', explode(':', $part . ':' . $part));
            $uids         = [...$uids, ...range($low, $high)];
        }

        return $uids;
    }

    private function selected(): string
    {
        $opened = [...$this->server->received('SELECT'), ...$this->server->received('EXAMINE')];
        $last   = array_values(array_filter(
            $this->server->commands,
            static fn (string $command): bool => true === in_array($command, $opened, true),
        ));

        return trim((string) preg_replace('~^\S+ ~', '', (string) end($last)), '"');
    }

    /** @param list<int> $uids new in INBOX */
    private function attach(array $uids): void
    {
        static::getContainer()->get(ImapCopies::class)->attachKnownCopies($this->folder('INBOX'), $this->session, $uids);
        $this->em->flush();
        $this->em->clear();
    }

    /** Stored here, with its one copy in Spam. */
    private function stored(string $name, int $spamUid): Message
    {
        $message             = $this->thread("Mail {$name}")->messages->first();
        self::assertInstanceOf(Message::class, $message);
        $message->messageId  = "{$name}@example.test";
        $message->rfc822Size = strlen($this->mail($name));
        $message->addLocation($this->folder('Spam'), $spamUid);
        $this->em->flush();

        return $message;
    }

    /** @return list<array{string, int|null}> */
    private function locations(Message $message): array
    {
        $message = $this->em->find(Message::class, $message->id);
        self::assertInstanceOf(Message::class, $message);

        return array_map(
            static fn (MessageLocation $location): array => [(string) $location->mailbox->fullPath, $location->imapUid],
            $message->locations->getValues(),
        );
    }

    private function folder(string $path): Mailbox
    {
        $mailbox = $this->em->getRepository(Mailbox::class)->findOneBy(['account' => $this->account->id, 'fullPath' => $path]);

        if (null === $mailbox) {
            $mailbox                 = new Mailbox();
            $mailbox->account        = $this->account;
            $mailbox->name           = $path;
            $mailbox->fullPath       = $path;
            $mailbox->isSyncEnabled  = true;
            $mailbox->isIdleEnabled  = false;
            $mailbox->importFloorUid = 0;
            $this->em->persist($mailbox);
            $this->em->flush();
        }

        return $mailbox;
    }

    private function idIn(string $raw): string
    {
        self::assertSame(1, preg_match('~^Message-ID: <([^>]+)>~m', $raw, $match));

        return $match[1];
    }

    private function mail(string $name): string
    {
        return "From: Sender <sender@example.test>\r\n"
            . "Subject: Mail {$name}\r\n"
            . "Message-ID: <{$name}@example.test>\r\n"
            . "\r\n"
            . "The {$name} mail.\r\n";
    }
}

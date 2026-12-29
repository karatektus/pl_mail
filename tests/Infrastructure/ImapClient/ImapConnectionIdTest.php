<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\ImapClient;

use App\Infrastructure\ImapClient\Exception\ImapConnectionException;
use App\Infrastructure\ImapClient\ImapConnection;
use App\Infrastructure\ImapClient\ImapCredentials;
use App\Infrastructure\ImapClient\ImapEndpoint;
use App\Infrastructure\ImapClient\ImapLoop;
use App\Infrastructure\ImapClient\ImapSecurity;
use PHPUnit\Framework\TestCase;

/**
 * RFC 2971 IMAP ID identification after login.
 *
 * Coremail servers such as NetEase 163 and 126 allow LOGIN and advertise
 * `ID` / `X-CM-EXT-1`, then refuse SELECT with "NO SELECT Unsafe Login" until
 * the client identifies itself. These tests pin the wire format and the
 * failure boundaries: a refused ID (NO/BAD) leaves the session usable, while
 * a dropped socket still fails as a connection error.
 */
final class ImapConnectionIdTest extends TestCase
{
    private ImapLoop $loop;

    /** @var list<ScriptedImapServer> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->loop = new ImapLoop();
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->finish();
        }
    }

    public function testSendsRfc2971IdAfterLoginWhenServerAdvertisesId(): void
    {
        $server = $this->server(static function (ScriptedImapPeer $peer): void {
            $peer->greetAndLogin('IMAP4rev1 ID IDLE');

            $idTag = $peer->expect('ID ("name" "plMail" "version" "0.6.1" "vendor" "plMail")');
            $peer->send('* ID ("name" "Coremail" "version" "1.0")');
            $peer->send(sprintf('%s OK ID completed', $idTag));

            $selectTag = $peer->expect('SELECT "INBOX"');
            $peer->send('* 3 EXISTS');
            $peer->send(sprintf('%s OK Selected', $selectTag));
        });

        $connection = ImapConnection::open($this->loop, $this->endpoint($server));
        $connection->authenticate(new ImapCredentials('user', 'secret'), '0.6.1');

        self::assertTrue($connection->isAuthenticated);
        self::assertSame(3, $connection->select('INBOX')->number('EXISTS'));
    }

    public function testSendsIdWhenServerAdvertisesCoremailExtensionWithoutId(): void
    {
        $server = $this->server(static function (ScriptedImapPeer $peer): void {
            $peer->greetAndLogin('IMAP4rev1 X-CM-EXT-1');

            $idTag = $peer->expect('ID ("name" "plMail" "vendor" "plMail")');
            $peer->send(sprintf('%s OK ID completed', $idTag));

            $selectTag = $peer->expect('SELECT "INBOX"');
            $peer->send(sprintf('%s OK Selected', $selectTag));
        });

        $connection = ImapConnection::open($this->loop, $this->endpoint($server));
        $connection->authenticate(new ImapCredentials('user', 'secret'));

        self::assertTrue($connection->isAuthenticated);
        self::assertSame('OK', $connection->select('INBOX')->completion->status);
    }

    public function testSkipsIdWhenServerDoesNotAdvertiseSupport(): void
    {
        $server = $this->server(static function (ScriptedImapPeer $peer): void {
            $peer->greetAndLogin('IMAP4rev1 IDLE');

            $selectTag = $peer->expect('SELECT "INBOX"');
            $peer->send(sprintf('%s OK Selected', $selectTag));
        });

        $connection = ImapConnection::open($this->loop, $this->endpoint($server));
        $connection->authenticate(new ImapCredentials('user', 'secret'), '0.6.1');

        self::assertSame('OK', $connection->select('INBOX')->completion->status);
    }

    public function testIgnoresRefusedIdAndKeepsConnectionUsable(): void
    {
        $server = $this->server(static function (ScriptedImapPeer $peer): void {
            $peer->greetAndLogin('IMAP4rev1 ID');

            $idTag = $peer->expect('ID ("name" "plMail" "version" "0.6.1" "vendor" "plMail")');
            $peer->send(sprintf('%s NO ID not accepted', $idTag));

            $selectTag = $peer->expect('SELECT "INBOX"');
            $peer->send(sprintf('%s OK Selected', $selectTag));
        });

        $connection = ImapConnection::open($this->loop, $this->endpoint($server));
        $connection->authenticate(new ImapCredentials('user', 'secret'), '0.6.1');

        self::assertTrue($connection->isAuthenticated);
        self::assertFalse($connection->isClosed);
        self::assertSame('OK', $connection->select('INBOX')->completion->status);
    }

    public function testPropagatesConnectionDropDuringId(): void
    {
        $server = $this->server(static function (ScriptedImapPeer $peer): void {
            $peer->greetAndLogin('IMAP4rev1 ID');
            $peer->expect('ID ("name" "plMail" "version" "0.6.1" "vendor" "plMail")');
            $peer->close();
        });

        $connection = ImapConnection::open($this->loop, $this->endpoint($server));

        try {
            $connection->authenticate(new ImapCredentials('user', 'secret'), '0.6.1');
            self::fail('A dropped connection during ID was swallowed.');
        } catch (ImapConnectionException) {
            self::assertTrue($connection->isClosed);
        }
    }

    /**
     * @param callable(ScriptedImapPeer): void $script
     */
    private function server(callable $script): ScriptedImapServer
    {
        return $this->servers[] = new ScriptedImapServer($this->loop, $script);
    }

    private function endpoint(ScriptedImapServer $server): ImapEndpoint
    {
        return new ImapEndpoint('127.0.0.1', $server->port, ImapSecurity::None);
    }
}

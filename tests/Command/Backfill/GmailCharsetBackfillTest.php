<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\GmailCharsetBackfillTask;
use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Repository\Mail\Message\MessageBackfillRepository;
use App\Service\Gmail\GmailMessageBuilder;
use App\Service\Gmail\GmailQuotaPacer;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\MailBodySanitizer;
use App\Service\OAuth\OAuthTokenManager;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Gmail mail stored garbled is fetched again and put right (#1234).
 *
 * The characters are gone from the row, so nothing local can repair it. What
 * is pinned is which messages Gmail is asked about: the damaged ones, found by
 * what a double conversion leaves behind, and never a draft, whose row may
 * hold writing Gmail has not seen.
 */
final class GmailCharsetBackfillTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private const string TEXT = 'ソニー銀行からのお知らせ';

    private Connection $connection;

    /** @var list<string> the ids Gmail was asked for */
    private array $asked = [];

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->asked      = [];

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->account->authType         = AuthType::OAuth2->value;
        $this->account->oauthProvider    = MailProvider::Google->value;
        $this->account->oauthAccessToken = 'token';
        $this->account->oauthTokenExpiry = new DateTimeImmutable('+1 day');
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testGarbledTextIsReplacedWithWhatGmailSends(): void
    {
        $garbled = $this->garbled();
        $id      = $this->message('g-damaged', $garbled, '<p>' . $garbled . '</p>');

        $this->runTask();

        $message = $this->reload($id);

        self::assertSame(self::TEXT, $message->bodyText);
        self::assertSame('<p>' . self::TEXT . '</p>', $message->bodyHtml);
        self::assertStringContainsString(self::TEXT, (string) $message->bodyHtmlSafe, 'the copy on screen is repaired too');
    }

    public function testAMessageIsFoundByTheCharsetItsHeadersName(): void
    {
        $id = $this->message('g-header', '????', null, ['subject' => '=?GB2312?B?1tDOxA==?=']);

        $this->runTask();

        self::assertSame(self::TEXT, $this->reload($id)->bodyText);
    }

    public function testOrdinaryMailAndDraftsAreNotAskedAbout(): void
    {
        $this->message('g-plain', 'Grüße 🎉', '<p>Grüße</p>', ['content-type' => 'text/html; charset=UTF-8']);
        $draft = $this->message('g-draft', $this->garbled(), null, flags: ['\\Draft']);

        $this->runTask();

        self::assertNotContains('g-plain', $this->asked);
        self::assertNotContains('g-draft', $this->asked);
        self::assertSame($this->garbled(), $this->reload($draft)->bodyText);
    }

    // ── fixture ───────────────────────────────────────────────────────────

    /** What the sync used to store: UTF-8 read as the charset on the label. */
    private function garbled(): string
    {
        $garbled = (string) mb_convert_encoding(self::TEXT, 'UTF-8', 'ISO-2022-JP');

        self::assertNotSame(self::TEXT, $garbled);

        return $garbled;
    }

    /**
     * @param array<string,string> $headers
     * @param list<string>         $flags
     */
    private function message(string $gmailId, string $text, ?string $html, array $headers = [], array $flags = []): int
    {
        $message           = $this->thread('Japanisch', body: $text)->messages->first();
        $message->gmailId  = $gmailId;
        $message->bodyHtml = $html;
        $message->headers  = $headers;
        $message->flags    = $flags;

        $this->em->flush();

        return (int) $message->id;
    }

    private function reload(int $id): Message
    {
        $this->em->clear();

        return $this->em->find(Message::class, $id);
    }

    private function runTask(): void
    {
        $container = self::getContainer();
        $http      = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            preg_match_all('#/messages/([^?]+)\?format=full#', (string) $options['body'], $matches);

            $parts = '';

            foreach ($matches[1] as $id) {
                $this->asked[] = $id;
                $parts .= "--batch_x\r\nContent-Type: application/http\r\nContent-ID: <response-{$id}>\r\n\r\n"
                    . "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n"
                    . json_encode($this->payload($id), JSON_THROW_ON_ERROR) . "\r\n";
            }

            return new MockResponse($parts . '--batch_x--', [
                'response_headers' => ['content-type' => 'multipart/mixed; boundary=batch_x'],
            ]);
        });

        $task = new GmailCharsetBackfillTask(
            $container->get(MessageBackfillRepository::class),
            new GmailApiClient($http, $container->get(OAuthTokenManager::class), new GmailQuotaPacer(new MockClock())),
            $container->get(GmailMessageBuilder::class),
            $container->get(MailBodySanitizer::class),
            $this->em,
            new NullLogger(),
        );

        $task->run(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
    }

    /** @return array<string,mixed> */
    private function payload(string $id): array
    {
        $part = static fn (string $type, string $body): array => [
            'mimeType' => $type,
            'headers'  => [['name' => 'Content-Type', 'value' => $type . '; charset=ISO-2022-JP']],
            'body'     => ['data' => rtrim(strtr(base64_encode($body), '+/', '-_'), '=')],
        ];

        return ['id' => $id, 'payload' => [
            'mimeType' => 'multipart/alternative',
            'headers'  => [],
            'parts'    => [$part('text/plain', self::TEXT), $part('text/html', '<p>' . self::TEXT . '</p>')],
        ]];
    }
}

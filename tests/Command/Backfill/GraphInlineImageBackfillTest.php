<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\GraphInlineImageBackfillTask;
use App\Domain\Enum\Account\AuthType;
use App\Domain\Enum\Account\MailProvider;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Repository\Mail\Message\MessageBackfillRepository;
use App\Repository\Mail\MessageThread\MessageThreadRebuildRepository;
use App\Service\Graph\GraphMessageBuilder;
use App\Service\Mail\GraphApiClient;
use App\Service\Mail\MailBodySanitizer;
use App\Service\OAuth\OAuthTokenManager;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Microsoft 365 mail stored without its embedded image gets it back (#1202).
 *
 * The sync never builds a message it already has, so the ones that arrived
 * before the fix would show a blank rectangle for good.
 */
final class GraphInlineImageBackfillTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private Connection $connection;

    /** @var list<string> the listings Graph was asked for */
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
        $this->account->oauthProvider    = MailProvider::Microsoft->value;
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

    public function testTheImageIsStoredAndTheBodyPointsAtIt(): void
    {
        $id = $this->message('AAimage', '<p>Hi <img src="cid:logo@example.test"></p>');

        $this->runTask();

        $message = $this->reload($id);

        self::assertCount(1, $message->messageParts);
        self::assertTrue($message->messageParts->first()->isInline);
        self::assertStringContainsString('/attachment/' . $message->messageParts->first()->id, (string) $message->bodyHtmlSafe);
        self::assertFalse($message->hasAttachments);
    }

    public function testASecondRunAsksAboutNothingItRepaired(): void
    {
        $this->message('AAimage', '<img src="cid:logo@example.test">');

        $this->runTask();
        $this->asked = [];
        $this->runTask();

        self::assertSame([], $this->asked);
    }

    public function testMailWithoutAnEmbeddedImageIsNotAskedAbout(): void
    {
        $this->message('AAplain', '<p>Hi</p>');

        $this->runTask();

        self::assertSame([], $this->asked);
    }

    // ── fixture ───────────────────────────────────────────────────────────

    private function message(string $graphId, string $html): int
    {
        $message           = $this->thread('Bild')->messages->first();
        $message->graphId  = $graphId;
        $message->bodyHtml = $html;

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
            $responses = [];

            foreach (json_decode((string) $options['body'], true)['requests'] as $request) {
                $this->asked[] = (string) $request['url'];
                $responses[]   = ['id' => $request['id'], 'status' => 200, 'body' => ['value' => [[
                    '@odata.type' => '#microsoft.graph.fileAttachment',
                    'id'          => 'att-1',
                    'name'        => 'logo.png',
                    'contentType' => 'image/png',
                    'size'        => 120,
                    'isInline'    => true,
                    'contentId'   => 'logo@example.test',
                ]]]];
            }

            return new MockResponse(json_encode(['responses' => $responses], JSON_THROW_ON_ERROR), [
                'response_headers' => ['content-type' => 'application/json'],
            ]);
        });

        $task = new GraphInlineImageBackfillTask(
            $container->get(MessageBackfillRepository::class),
            $container->get(MessageThreadRebuildRepository::class),
            new GraphApiClient($http, $container->get(OAuthTokenManager::class)),
            $container->get(GraphMessageBuilder::class),
            $container->get(MailBodySanitizer::class),
            $this->em,
            new NullLogger(),
        );

        $task->run(new SymfonyStyle(new ArrayInput([]), new BufferedOutput()));
    }
}

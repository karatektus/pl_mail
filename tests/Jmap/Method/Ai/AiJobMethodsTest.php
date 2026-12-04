<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Ai;

use App\Entity\Ai\AiSettings;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Jmap\Method\Ai\AiJobGetMethod;
use App\Jmap\Method\Ai\AiJobSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Session\SessionBuilder;
use App\Service\Ai\Job\AiJobRunner;
use App\Service\Ai\OllamaClient;
use App\Service\Ai\ThreadSummariser;
use App\Service\Ai\ThreadSummaryStore;
use App\Service\Ai\ThreadTranscript;
use App\Tests\Jmap\JmapTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The web's AI features over JMAP (#946): the Session says what is on, a job
 * is started with AiJob/set, run after the response and read with AiJob/get.
 * The model host is a MockHttpClient; everything else is the production path.
 */
final class AiJobMethodsTest extends JmapTestCase
{
    private const string MODEL = 'qwen3:30b';

    /** @var list<array<string, mixed>> what was sent to /api/chat */
    private array $sent = [];

    /** @var list<string> the tokens the model host answers with */
    private array $answer = ['Send the ', 'invoice.'];

    private AiJobSetMethod $set;
    private AiJobGetMethod $get;
    private AiJobRunner $runner;

    protected function replaceServices(): void
    {
        self::getContainer()->set(OllamaClient::class, new OllamaClient(new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if (false === str_ends_with($url, '/api/chat')) {
                return new MockResponse('{"models":[]}');
            }

            $this->sent[] = (array) json_decode((string) ($options['body'] ?? ''), true);

            $lines = array_map(
                static fn (string $token): string => json_encode(['message' => ['content' => $token], 'done' => false], JSON_UNESCAPED_UNICODE) . "\n",
                $this->answer,
            );

            return new MockResponse(implode('', $lines) . json_encode(['done' => true, 'eval_count' => count($this->answer)]) . "\n");
        }), new NullLogger()));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $container    = self::getContainer();
        $this->set    = $container->get(AiJobSetMethod::class);
        $this->get    = $container->get(AiJobGetMethod::class);
        $this->runner = $container->get(AiJobRunner::class);
    }

    public function testTheSessionListsOnlyWhatIsSwitchedOn(): void
    {
        $this->configureAi(writing: true, summary: false, translation: true);
        $this->user->aiPreferences->translationOff = true;

        $features = $this->features();

        self::assertContains(Capability::AI, Capability::SUPPORTED);
        self::assertSame(['writing'], array_keys($features));
        self::assertSame(['reply', 'shorten', 'formal', 'proofread'], $features['writing']['tasks']);
    }

    public function testASessionWithNothingOnStillCarriesTheCapability(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertEquals(new \stdClass(), $session['capabilities'][Capability::AI]['features']);
    }

    public function testASwitchedOffFeatureIsForbiddenAndNothingReachesTheModel(): void
    {
        $this->configureAi(writing: false);

        $result = $this->create('writing', ['task' => 'proofread', 'draft' => 'Helo']);

        self::assertSame('forbidden', $result['notCreated']['k1']['type']);
        self::assertSame([], $this->sent);
    }

    public function testWritingRunsAfterTheResponseAndIsReadBack(): void
    {
        $this->configureAi();

        $created = $this->create('writing', ['task' => 'proofread', 'draft' => 'Pleese send the invoice.'])['created']['k1'];

        self::assertSame('waiting', $created['status']);
        self::assertSame([], $this->sent, 'nothing is asked before the response has gone');

        $this->runner->runPending();

        $job = $this->read($created['id']);

        self::assertSame('done', $job['status']);
        self::assertSame(['text' => 'Send the invoice.'], $job['result']);
        self::assertSame('Send the invoice.', $job['text']);
        self::assertStringContainsString('Pleese send the invoice.', json_encode($this->sent, JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testAReplyReadsTheConversationFromTheServer(): void
    {
        $this->configureAi();
        $message           = $this->receivedMessage();
        $message->bodyText = 'Could you send me the March invoice?';
        $this->em->flush();

        $id = $this->create('writing', ['task' => 'reply', 'inReplyToEmailId' => (string) $message->id])['created']['k1']['id'];
        $this->runner->runPending();

        self::assertSame('done', $this->read($id)['status']);
        self::assertStringContainsString('March invoice', json_encode($this->sent, JSON_UNESCAPED_UNICODE) ?: '');
    }

    public function testAnotherAccountsEmailIsNotFound(): void
    {
        $this->configureAi();
        $message = $this->receivedMessage();
        $other   = $this->secondAccount();

        $result = ($this->set)->handle([
            'accountId' => (string) $other->id,
            'create'    => ['k1' => ['feature' => 'translation', 'input' => ['emailId' => (string) $message->id]]],
        ], $this->context());

        self::assertSame('notFound', $result['notCreated']['k1']['type']);
        self::assertSame([], $this->sent);
    }

    public function testAnUnknownFeatureOrTaskIsRefusedWithAReason(): void
    {
        $this->configureAi();

        self::assertSame('unknownFeature', $this->create('composeFromNotes', [])['notCreated']['k1']['reason']);
        self::assertSame('unknownTask', $this->create('writing', ['task' => 'poem'])['notCreated']['k1']['reason']);
    }

    public function testATranslationIsStoredAndTheNextRequestIsAnsweredFromTheStore(): void
    {
        $this->configureAi();
        $this->answer = ["Language: fr\n", "\nSend the invoice."];

        $message           = $this->receivedMessage();
        $message->bodyText = 'Envoyez la facture, s\'il vous plaît.';
        $this->em->flush();

        $id = $this->create('translation', ['emailId' => (string) $message->id, 'language' => 'en-GB'])['created']['k1']['id'];
        $this->runner->runPending();

        $job = $this->read($id);

        self::assertSame('done', $job['status']);
        self::assertSame('Send the invoice.', $job['result']['text']);
        self::assertSame('fr', $job['result']['from']);
        self::assertSame('French', $job['result']['fromLabel']);

        $again = $this->create('translation', ['emailId' => (string) $message->id, 'language' => 'en'])['created']['k1'];

        self::assertSame('done', $again['status'], 'answered from the store, at once');
        self::assertCount(1, $this->sent);
    }

    public function testAnEmptyMessageIsRefusedBeforeTheModelIsAsked(): void
    {
        $this->configureAi();
        $message = $this->receivedMessage();

        self::assertSame('empty', $this->create('translation', ['emailId' => (string) $message->id])['notCreated']['k1']['reason']);
    }

    public function testAShortConversationIsNotSummarised(): void
    {
        $this->configureAi();
        $message = $this->receivedMessage();

        $result = $this->create('summary', ['threadId' => (string) $message->thread?->id]);

        self::assertSame('tooShort', $result['notCreated']['k1']['reason']);
    }

    public function testASummaryIsWrittenStoredAndShownFromTheStore(): void
    {
        $this->configureAi();
        $thread = $this->conversation();

        $none = $this->create('summary', ['threadId' => (string) $thread->id], onlyStored: true)['created']['k1'];

        self::assertSame('failed', $none['status']);
        self::assertSame('notStored', $none['error']);

        $id = $this->create('summary', ['threadId' => (string) $thread->id])['created']['k1']['id'];
        $this->runner->runPending();

        $job = $this->read($id);

        self::assertSame('done', $job['status']);
        self::assertSame('Send the invoice.', $job['result']['text']);
        self::assertTrue($job['result']['fresh']);

        $stored = $this->create('summary', ['threadId' => (string) $thread->id], onlyStored: true)['created']['k1'];

        self::assertSame('done', $stored['status']);
        self::assertCount(1, $this->sent);
    }

    public function testAFullSummaryIsHandedToTheWorkerAndFoundInTheStore(): void
    {
        $this->configureAi();
        $thread = $this->conversation();

        $id = $this->create('summary', ['threadId' => (string) $thread->id, 'full' => true])['created']['k1']['id'];
        $this->runner->runPending();

        self::assertSame('waiting', $this->read($id)['status']);
        self::assertSame([], $this->sent, 'the worker asks, not the web process');

        // What SummariseThreadHandler stores for a full run.
        $container  = self::getContainer();
        $transcript = $container->get(ThreadTranscript::class)->forThread($thread);
        $container->get(ThreadSummaryStore::class)->save((int) $thread->id, 'All of it.', ThreadTranscript::hash($transcript), self::MODEL, $container->get(ThreadSummariser::class)->promptFingerprint(), true);

        $job = $this->read($id);

        self::assertSame('done', $job['status']);
        self::assertSame('All of it.', $job['result']['text']);
    }

    public function testADestroyedJobIsGoneAndStoresNothing(): void
    {
        $this->configureAi();
        $thread = $this->conversation();

        $id = $this->create('summary', ['threadId' => (string) $thread->id])['created']['k1']['id'];

        $result = ($this->set)->handle(['accountId' => $this->accountId(), 'destroy' => [$id, 'aaaaaaaaaaaaaaaaaaaaaaaa']], $this->context());

        self::assertSame([$id], $result['destroyed']);
        self::assertSame('notFound', $result['notDestroyed']['aaaaaaaaaaaaaaaaaaaaaaaa']['type']);

        $this->runner->runPending();

        $get = ($this->get)->handle(['accountId' => $this->accountId(), 'ids' => [$id]], $this->context());

        self::assertSame([$id], $get['notFound']);
        self::assertSame('failed', $this->create('summary', ['threadId' => (string) $thread->id], onlyStored: true)['created']['k1']['status']);
    }

    public function testAnotherUsersJobIsNotFound(): void
    {
        $this->configureAi();

        $id = $this->create('writing', ['task' => 'shorten', 'draft' => 'A long text.'])['created']['k1']['id'];

        $get = ($this->get)->handle(['accountId' => (string) $this->secondAccount()->id, 'ids' => [$id]], $this->context());

        self::assertSame([$id], $get['notFound'], 'a job belongs to the account it was started under');
    }

    // ── Helpers ─────────────────────────────────────────────────────────

    private function configureAi(bool $writing = true, bool $summary = true, bool $translation = true): void
    {
        $this->connection->executeStatement('DELETE FROM ai_settings');

        $settings                     = new AiSettings();
        $settings->isEnabled          = true;
        $settings->baseUrl            = 'http://model-host.invalid:11434';
        $settings->chatModel          = self::MODEL;
        $settings->writingHelpEnabled = $writing;
        $settings->summaryEnabled     = $summary;
        $settings->translationEnabled = $translation;

        $this->em->persist($settings);
        $this->em->flush();
    }

    /** @return array<string, mixed> */
    private function features(): array
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        return json_decode((string) json_encode($session['capabilities'][Capability::AI]['features']), true);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function create(string $feature, array $input, bool $onlyStored = false): array
    {
        return ($this->set)->handle([
            'accountId' => $this->accountId(),
            'create'    => ['k1' => ['feature' => $feature, 'input' => $input, 'onlyStored' => $onlyStored]],
        ], $this->context());
    }

    /** @return array<string, mixed> */
    private function read(string $id): array
    {
        $result = ($this->get)->handle(['accountId' => $this->accountId(), 'ids' => [$id]], $this->context());

        self::assertCount(1, $result['list'], 'the job is there');

        return $result['list'][0];
    }

    /** A thread of two messages, long enough to summarise. */
    private function conversation(): MessageThread
    {
        $first           = $this->receivedMessage();
        $first->bodyText = 'Could you send me the March invoice?';

        $thread = $first->thread;
        self::assertInstanceOf(MessageThread::class, $thread);

        $second                 = new Message();
        $second->account        = $this->account;
        $second->subject        = 'Re: Jmap fixture';
        $second->fromAddress    = 'me@example.test';
        $second->bodyText       = 'Here it is.';
        $second->receivedAt     = new \DateTimeImmutable('-30 minutes');
        $second->hasAttachments = false;
        $second->messageId      = sprintf('<jmap-%s@example.test>', uniqid('', true));
        $second->mailbox        = $this->mailbox;
        $second->imapUid        = 99001;
        $thread->addMessage($second);
        $this->em->persist($second);
        $thread->messageCount = 2;
        $this->em->flush();

        return $thread;
    }
}

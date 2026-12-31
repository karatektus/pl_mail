<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\DTO\Mail\IngestedMessage;
use App\Domain\Enum\Mail\ArrivalPlace;
use App\Domain\Enum\Mail\CategorySource;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Ai\AiSettings;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\ClassifyMailHandler;
use App\Infrastructure\Messaging\Message\ClassifyMailMessage;
use App\Infrastructure\Messaging\Message\ExtractEventsMessage;
use App\Infrastructure\Messaging\Message\ExtractInsightsMessage;
use App\Infrastructure\Messaging\Message\ProcessReadReceiptsMessage;
use App\Infrastructure\Messaging\Message\ProposeEventsMessage;
use App\Infrastructure\Messaging\Message\ReleaseHeldMailMessage;
use App\Jmap\State\StateManager;
use App\Repository\Ai\AiSettings\AiSettingsRepository;
use App\Repository\Mail\Contact\ContactRepository;
use App\Repository\Mail\MessageThread\MessageThreadBadgeRepository;
use App\Repository\Mail\MessageThread\MessageThreadCategoryRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Repository\Mail\Message\MessageAiRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Ai\AiAssistant;
use App\Service\Ai\AiCallRecorder;
use App\Service\Ai\AiPermissions;
use App\Service\Ai\LiveMailPriority;
use App\Service\Ai\OllamaClient;
use App\Service\Ai\OpenAiClient;
use App\Service\Ai\PromptLibrary;
use App\Service\Label\LabelResolver;
use App\Service\Mail\HeldMailReleaser;
use App\Service\Mail\MessageCategorizer;
use App\Service\Mail\PostIngestPipeline;
use App\Service\Mail\SyncNotifier;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use App\Tests\Support\Mercure\RecordingHub;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * What happens to a message between being fetched and being seen, end to end
 * through the real pipeline and its real steps.
 *
 * TWO PROMISES ARE PINNED HERE, and they pull in opposite directions:
 *
 *   · Fetching mail is all the fetching worker does. Everything that follows
 *     a message is queued somewhere other than `ingest`, old mail is not
 *     queued at all, and mail that has just arrived goes to a queue no import
 *     can be in front of.
 *
 *   · Mail that the assistant is going to sort is not shown in a tab until it
 *     has been — and is shown regardless once the wait runs out.
 *
 * The real container's pipeline rather than one built by hand, unlike
 * PostIngestPipelineTest: the steps are the subject.
 */
final class ClassificationHoldFlowTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;
    private Account $account;
    private Mailbox $mailbox;

    /** What the handlers built by hand here publish. */
    private RecordingHub $hub;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        // Never committed, so the suite leaves nothing behind.
        $this->connection->beginTransaction();

        $this->hub = new RecordingHub();

        $this->seed();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testNothingThatFollowsAMessageIsQueuedBesideTheFetching(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $this->ingest($this->message('fresh', '-1 hour'));

        self::assertSame([], $this->transport('ingest')->getSent(), 'ingest is for talking to a mail provider');
    }

    public function testMailThatHasJustArrivedGoesToTheLiveQueue(): void
    {
        $this->importFinished();

        $message = $this->message('fresh', '-1 hour');
        $this->ingest($message);

        $live = $this->classesOn('enrich_live');

        self::assertContains(ExtractEventsMessage::class, $live);
        self::assertContains(ExtractInsightsMessage::class, $live);
        self::assertContains(ProposeEventsMessage::class, $live);
        self::assertContains(ProcessReadReceiptsMessage::class, $live);
        self::assertSame([], $this->classesOn('enrich'), 'nothing of a finished account is behind an import');
    }

    /**
     * The same recent message, on an account still being imported: wanted,
     * not watched, and so on the shared queue rather than the live one.
     */
    public function testRecentMailOfAnImportGoesToTheSharedQueue(): void
    {
        $this->assistantSorts();
        // No importFinished(): the folder has never completed a sync.

        $message = $this->message('fresh', '-1 hour');
        $this->ingest($message);

        self::assertSame([], $this->classesOn('enrich_live'));
        self::assertContains(ClassifyMailMessage::class, $this->classesOn('enrich'));
        self::assertNull($message->categoryHeldAt, 'an import that held its mail would hide a mailbox behind a model');
        self::assertNotNull($message->thread?->category);
    }

    /**
     * The newsletter from 2019. It gets a row, a thread and the rules' answer
     * — and no job of any kind.
     */
    public function testOldMailIsStoredAndNothingElse(): void
    {
        $this->assistantSorts();

        $message = $this->message('ancient', '-3 years');
        $this->ingest($message);

        self::assertNotNull($message->thread);
        self::assertNotNull($message->category);

        foreach (['ingest', 'enrich_live', 'enrich', 'enrich_backlog'] as $queue) {
            self::assertSame([], $this->classesOn($queue), $queue . ' holds nothing for mail this old');
        }
    }

    /**
     * An import is bulk work, and a week's limit in Admin → AI (#208) means a
     * week for it too — even though the mail is recent enough for every other
     * step's thirty days.
     */
    public function testAnImportDoesNotQueueMailOlderThanTheLimit(): void
    {
        $this->assistantSorts(backlogDays: 7);
        // No importFinished(): the folder has never completed a sync.

        $this->ingest($this->message('last-fortnight', '-10 days'));

        self::assertNotContains(ClassifyMailMessage::class, $this->classesOn('enrich'));
        self::assertContains(ExtractEventsMessage::class, $this->classesOn('enrich'), 'only the sorting is limited');
    }

    /**
     * The same message, arriving on a finished account: live mail is never
     * limited, however low the number. Not held, so it takes the chunked path
     * rather than the one-message envelope held mail always gets.
     */
    public function testLiveMailIsQueuedHoweverLowTheLimit(): void
    {
        $this->assistantSorts(hold: false, backlogDays: 1);
        $this->importFinished();

        $this->ingest($this->message('last-fortnight', '-10 days'));

        self::assertContains(ClassifyMailMessage::class, $this->classesOn('enrich_live'));
    }

    public function testArrivingMailIsKeptOutOfTheTabsWhileTheAssistantSorts(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        self::assertTrue($message->isCategoryHeld());
        self::assertNotNull($message->category, 'the rules\' answer is kept: it is what a release without a verdict files under');
        self::assertNull($message->thread?->category, 'no category is how a thread says it is in no tab');

        // One message to an envelope, on the live queue, with the timed way
        // out queued behind it.
        $classify = $this->sentOn('enrich_live', ClassifyMailMessage::class);

        self::assertCount(1, $classify);
        self::assertSame([(int) $message->id], $classify[0]->getMessage()->messageIds);

        // On its own queue. NOT the live one, whose worker may be inside the
        // very model call that is taking too long when this falls due, and not
        // export, where it would share a worker with mail leaving.
        self::assertSame([], $this->sentOn('enrich_live', ReleaseHeldMailMessage::class));
        self::assertSame([], $this->sentOn('export', ReleaseHeldMailMessage::class));

        $release = $this->sentOn('release', ReleaseHeldMailMessage::class);

        self::assertCount(1, $release);
        self::assertSame([(int) $message->id], $release[0]->getMessage()->messageIds);

        $delay = $release[0]->last(DelayStamp::class);

        self::assertNotNull($delay);
        self::assertSame(AiSettings::DEFAULT_HOLD_MAX_SECONDS * 1000, $delay->getDelay(), 'the hold ends when its ceiling does');
    }

    public function testAReleaseFilesTheMailWhereTheRulesPutItAndOnlyOnce(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        $releaser = self::getContainer()->get(HeldMailReleaser::class);

        self::assertSame(1, $releaser->release([$message]));

        $this->em->refresh($message->thread);

        self::assertFalse($message->isCategoryHeld());
        self::assertNotNull($message->categoryReleasedAt);
        self::assertSame($message->category, $message->thread->category);

        // The timed release arriving after the verdict has already released
        // the message is the ordinary case, and must be a no-op.
        self::assertSame(0, $releaser->release([$message]));
    }

    /**
     * Held mail is announced once, when the hold ends, under the tab it ended
     * in (#369). On arrival its tab is not known, so it falls under no switch;
     * announcing it then as Primary would tell a Primary-only reader about a
     * promotion, and announcing it twice would ring every phone twice.
     */
    public function testHeldMailIsAnnouncedWhenItIsReleasedUnderItsTab(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $state = self::getContainer()->get(StateManager::class);
        $state->drainArrivals();

        $message = $this->inboxMessage('fresh', '-1 minute');
        $this->ingest($message);

        self::assertTrue($message->isCategoryHeld());
        self::assertSame([], $state->drainArrivals(), 'its tab is not known yet');

        $message->category = MessageCategory::Updates;
        $this->em->flush();

        self::getContainer()->get(HeldMailReleaser::class)->release([$message]);

        self::assertSame(
            [(int) $message->account->id => ['category:updates']],
            $state->drainArrivals(),
            'presence: announced now, with the tab it ended in',
        );
    }

    /** Mail the reader has meanwhile read is no news when its hold ends. */
    public function testHeldMailThatWasReadMeanwhileIsNoNewsOnRelease(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $state = self::getContainer()->get(StateManager::class);

        $message = $this->inboxMessage('fresh', '-1 minute');
        $this->ingest($message);

        $message->seenAt = new DateTimeImmutable();
        $this->em->flush();

        $state->drainArrivals();

        self::getContainer()->get(HeldMailReleaser::class)->release([$message]);

        self::assertSame([], $state->drainArrivals());
    }

    /**
     * The sidebar's Inbox row and the category tabs light up for the same
     * arrival at the same moment (#371).
     *
     * The tabs have never shown held mail; the sidebar's Inbox dot and badge
     * did, so a new message announced itself in two steps a model call apart.
     * Both read the counts of one answer, so agreeing in the data is what
     * makes them agree on the screen.
     */
    public function testHeldMailLightsTheSidebarAndTheTabsTogether(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('together', '-1 minute');
        $message->addLabel(self::getContainer()->get(LabelResolver::class)->systemLabel(LabelRole::Inbox, $this->account));
        $this->em->flush();

        $this->ingest($message);

        self::assertTrue($message->isCategoryHeld());

        $threads = self::getContainer()->get(MessageThreadRepository::class);

        $messageThreadBadgeRepository = self::getContainer()->get(MessageThreadBadgeRepository::class);
        $now     = new DateTimeImmutable('+1 second');
        $inbox   = LabelRole::Inbox->value;

        // A held thread still comes back from the grouped count, under '':
        // its NULL category folded to a key no tab has. Nothing else may.
        $tabs = $messageThreadBadgeRepository->countNewByCategoryForUnifiedInbox($this->user, $now);
        unset($tabs['']);

        self::assertSame([], $tabs, 'held mail is in no tab');
        self::assertSame(0, $messageThreadBadgeRepository->countNewPerRole($this->user, $now)[$inbox] ?? 0, 'so the Inbox dot waits too');
        self::assertSame(0, $messageThreadBadgeRepository->countUnreadPerRole($this->user)[$inbox] ?? 0, 'and so does the Inbox badge');

        self::getContainer()->get(HeldMailReleaser::class)->release([$message]);
        $this->em->refresh($message->thread);

        // Keyed by the tab the release filed it in, whichever the rules chose.
        $tab = (string) $message->thread->category?->value;

        self::assertSame(1, $messageThreadBadgeRepository->countNewByCategoryForUnifiedInbox($this->user, $now)[$tab] ?? 0);
        self::assertSame(1, $messageThreadBadgeRepository->countNewPerRole($this->user, $now)[$inbox] ?? 0);
        self::assertSame(1, $messageThreadBadgeRepository->countUnreadPerRole($this->user)[$inbox] ?? 0);
    }

    public function testMailHeldTooLongIsFoundByTheSweep(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        $repository = self::getContainer()->get(MessageRepository::class);

        $messageAiRepository = self::getContainer()->get(MessageAiRepository::class);

        self::assertSame([], $messageAiRepository->findHeldBefore(new DateTimeImmutable('-1 hour')));

        $found = $messageAiRepository->findHeldBefore(new DateTimeImmutable('+1 minute'));

        self::assertCount(1, $found);
        self::assertSame($message->id, $found[0]->id);
    }

    /**
     * The model host is a box on somebody's network and may simply be off.
     * Held mail must come out anyway, at once, under the rules' answer. It is
     * not stamped as asked, because nothing was: the catch-up sweep offers it
     * again once the host is back (#222).
     */
    public function testAHostThatDoesNotAnswerReleasesTheMailUnderTheRules(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        self::getContainer()->get(ClassifyMailHandler::class)(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message->thread);

        self::assertFalse($message->isCategoryHeld());
        self::assertNull($message->aiCategorisedAt, 'an unreachable host asked nothing');
        self::assertSame(MessageCategory::Primary, $message->thread->category);
    }

    /**
     * #222. A minute's outage left 327 messages with no category and no second
     * attempt, because the failed call was stamped as an answer. A refusal
     * that says "not now" is the same case: a credential being rotated, a
     * proxy in front of a host that is restarting, a rate limit, any 5xx.
     */
    #[DataProvider('passingRefusals')]
    public function testARefusalThatWillPassLeavesTheMessageForTheCatchUp(int $status): void
    {
        $message = $this->askedAbout(new MockResponse('', ['http_code' => $status]));

        self::assertNull($message->aiCategorisedAt, $status . ' is not an answer');
        self::assertContains((int) $message->id, $this->unclassified());
    }

    /** @return iterable<string, array{int}> */
    public static function passingRefusals(): iterable
    {
        foreach ([401, 403, 408, 429, 500, 502, 503, 504] as $status) {
            yield (string) $status => [$status];
        }
    }

    /**
     * A refusal of the request itself comes back the same on every retry: a
     * content filter's 400 for this mail, a 413, a 422. Retried, a handful of
     * them would take the catch-up's whole budget (it offers the newest
     * unstamped mail first) every quarter of an hour, for good. And a 404 is a
     * model the host does not have: a setting to change, not an outage.
     */
    #[DataProvider('lastingRefusals')]
    public function testARefusalThatWouldRepeatIsStamped(int $status): void
    {
        $message = $this->askedAbout(new MockResponse('', ['http_code' => $status]));

        self::assertNotNull($message->aiCategorisedAt, $status . ' would only repeat');
        self::assertNotContains((int) $message->id, $this->unclassified());
    }

    /** @return iterable<string, array{int}> */
    public static function lastingRefusals(): iterable
    {
        foreach ([400, 404, 413, 422] as $status) {
            yield (string) $status => [$status];
        }
    }

    /**
     * The other half of the promise: a host that did answer is not asked
     * twice, however useless the answer. The stamp is what keeps a message the
     * model cannot sort from being offered on every pass for ever.
     */
    public function testAHostThatAnswersWithNothingUsableIsNotAskedAgain(): void
    {
        $message = $this->askedAbout(new MockResponse((string) json_encode(['message' => ['content' => 'hmm']])));

        self::assertNotNull($message->aiCategorisedAt);
        self::assertNotContains((int) $message->id, $this->unclassified());
    }

    /**
     * A BUILT-IN TAB'S KEY IS A WORD, and an answer that names one is that tab.
     *
     * The prompt asks for a key; for the seeded tabs the key IS the enum
     * word (`forums`), and only a reader's own tab is `c<id>`. Matching only the
     * `c` shape filed the mail under the right category and recorded no row, so
     * the very tab the answer named never showed it.
     */
    public function testAnAnswerNamingABuiltInTabsKeyFilesTheMessageInThatTab(): void
    {
        $this->assistantSorts(hold: false);
        $this->importFinished();

        $message = $this->message('owed', '-1 minute');
        $this->ingest($message);

        ($this->handlerWithAModelThatSays('forums'))(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message);
        $this->em->refresh($message->thread);

        // The VERDICT is what a built-in answer records: the row beside it is
        // not a second fact, and writing it would report a move for mail the
        // rules already had right.
        self::assertSame(MessageCategory::Forums, $message->aiCategory, 'the answer named a tab and it was not read');
        self::assertNull($message->aiCategoryTab);
        self::assertSame(MessageCategory::Forums, $message->thread->category, 'the conversation is in the tab the answer named');
    }

    /**
     * A reader's own tab is answered by its `c<id>` key — said once, or said
     * twice, which a model does ("c12. c12") and which is still one key.
     */
    public function testAnAnswerNamingTheReadersOwnTabFilesTheConversationThere(): void
    {
        $this->assistantSorts(hold: false);
        $this->importFinished();

        $tab     = $this->ownTab();
        $message = $this->message('school', '-1 minute');
        $this->ingest($message);

        $key = $tab->tabKey();
        ($this->handlerWithAModelThatSays($key . '. ' . $key))(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message);
        $this->em->refresh($message->thread);

        self::assertSame($tab->id, $message->aiCategoryTab?->id, 'the answer named the tab and it was not read');
        self::assertTrue($message->aiTabDecides);
        self::assertSame($tab->id, $message->thread->userCategory?->id, 'the conversation is in the tab the answer named');
    }

    /**
     * SORTING BY RULES MEANS THE ASSISTANT MOVES NOTHING, its own tabs
     * included. The answer is kept — switching back must not need the mail
     * asked again — and counts the moment the reader chooses the assistant.
     */
    public function testAReaderSortingByRulesIsNotMovedIntoTheirOwnTabByTheAssistant(): void
    {
        $this->assistantSorts(source: CategorySource::Rules, hold: false);
        $this->importFinished();

        $tab     = $this->ownTab();
        $message = $this->message('rules', '-1 minute');
        $this->ingest($message);

        ($this->handlerWithAModelThatSays($tab->tabKey()))(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message);
        $this->em->refresh($message->thread);

        self::assertSame($tab->id, $message->aiCategoryTab?->id, 'the answer is still recorded');
        self::assertFalse($message->aiTabDecides);
        self::assertNull($message->thread->userCategory, 'a rules reader\'s mail was moved by the assistant');

        $this->assistantSorts(hold: false);
        self::getContainer()->get(MessageCategorizer::class)->file($message, [], $this->user->categorySorting);
        $this->em->flush();
        self::getContainer()->get(MessageThreadCategoryRepository::class)->recomputeCategoriesForThreads([(int) $message->thread->id]);
        $this->em->refresh($message->thread);

        self::assertSame($tab->id, $message->thread->userCategory?->id, 'choosing the assistant did not let its answer count');
    }

    /** A filter into a built-in tab outranks the assistant's tab, as it outranks its category. */
    public function testAFilterIntoABuiltInTabOutranksTheAssistantsOwnTab(): void
    {
        $this->assistantSorts(hold: false);
        $this->importFinished();

        $tab     = $this->ownTab();
        $message = $this->message('filtered', '-1 minute');
        $this->ingest($message);

        $message->ruleBuiltinCategory = MessageCategory::Promotions;
        $this->em->flush();

        ($this->handlerWithAModelThatSays($tab->tabKey()))(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message);
        $this->em->refresh($message->thread);

        self::assertFalse($message->aiTabDecides);
        self::assertNull($message->thread->userCategory, 'the assistant overruled the reader\'s filter');
        self::assertSame(MessageCategory::Promotions, $message->thread->category);
    }

    /**
     * What Admin → AI shows beside the switch: how long holding delayed mail,
     * and how often the wait ran out with nothing to show for it.
     */
    public function testTheDelayIsMeasuredFromTheHoldToTheRelease(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $answered = $this->message('answered', '-1 minute');
        $timedOut = $this->message('timed-out', '-1 minute');

        $this->ingest($answered);
        $this->ingest($timedOut);

        $heldAt = new DateTimeImmutable('-1 minute');

        $answered->categoryHeldAt     = $heldAt;
        $answered->aiCategorisedAt    = $heldAt->modify('+2 seconds');
        $answered->categoryReleasedAt = $heldAt->modify('+2 seconds');

        $timedOut->categoryHeldAt     = $heldAt;
        $timedOut->categoryReleasedAt = $heldAt->modify('+10 seconds');

        $this->em->flush();

        $messageAiRepository = self::getContainer()->get(MessageAiRepository::class);
        $stats               = $messageAiRepository->holdDelayStats(new DateTimeImmutable('-1 hour'));

        self::assertSame(2, $stats['held']);
        self::assertSame(1, $stats['timedOut']);
        self::assertEqualsWithDelta(6.0, $stats['median'], 0.01);
        self::assertGreaterThan(9.0, $stats['p95']);

        self::assertSame(
            ['held' => 0, 'timedOut' => 0, 'median' => null, 'p95' => null, 'max' => null],
            $messageAiRepository->holdDelayStats(new DateTimeImmutable('+1 hour')),
            'no data is null, not zero: a median of zero would read as instant',
        );
    }

    /**
     * The wait ran out, the mail was shown under the rules' answer, and then
     * the assistant's answer arrived. It still decides — the same question,
     * asked once, moves the mail — and the release time is left alone, because
     * that pair of timestamps is the measurement.
     */
    public function testAnAnswerThatArrivesAfterTheWaitStillMovesTheMail(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        // The timed release got there first.
        self::getContainer()->get(HeldMailReleaser::class)->release([$message], new DateTimeImmutable('-30 seconds'));

        $this->em->refresh($message->thread);
        self::assertSame(MessageCategory::Primary, $message->thread->category);

        $releasedAt = $message->categoryReleasedAt;

        $this->handlerWithAModelThatSays('promotions')(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message->thread);

        self::assertSame(MessageCategory::Promotions, $message->aiCategory);
        self::assertNotNull($message->aiCallMs, 'where the time went is recorded with the answer');
        self::assertNotNull($message->aiQueueMs);
        self::assertSame(MessageCategory::Promotions, $message->thread->category);
        // To the second: the column keeps no fraction, and the handler re-reads the row.
        self::assertSame($releasedAt?->getTimestamp(), $message->categoryReleasedAt?->getTimestamp());
    }

    /**
     * "Sort recent mail again" asks about mail that has had its answer. Such
     * mail did not wait in the queue since it was held, and for mail held more
     * than 24.8 days ago the number did not fit the column (#1292).
     */
    public function testMailAskedAboutAgainRecordsNoQueueTime(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('again', '-26 days');
        $message->categoryHeldAt     = new DateTimeImmutable('-26 days');
        $message->categoryReleasedAt = new DateTimeImmutable('-26 days +5 seconds');
        $message->aiCategorisedAt    = new DateTimeImmutable('-26 days +5 seconds');
        $message->aiQueueMs          = 1200;
        $this->em->flush();

        $this->handlerWithAModelThatSays('promotions')(new ClassifyMailMessage([(int) $message->id], force: true));

        $this->em->refresh($message);

        self::assertSame(MessageCategory::Promotions, $message->aiCategory);
        self::assertNull($message->aiQueueMs);
        self::assertNotNull($message->aiCallMs);
    }

    /**
     * Sorting again kept the time of the new answer, which is always later than
     * the release, so mail answered in time was counted as shown before its
     * answer (#1292).
     */
    public function testMailAskedAboutAgainStillCountsAsAnsweredInTime(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $heldAt     = new DateTimeImmutable('-10 minutes');
        $answeredAt = $heldAt->modify('+2 seconds');

        $message = $this->message('in-time', '-10 minutes');
        $message->categoryHeldAt     = $heldAt;
        $message->categoryReleasedAt = $answeredAt;
        $message->aiCategorisedAt    = $answeredAt;
        $this->em->flush();

        $this->handlerWithAModelThatSays('promotions')(new ClassifyMailMessage([(int) $message->id], force: true));

        $this->em->refresh($message);

        self::assertSame(MessageCategory::Promotions, $message->aiCategory);
        self::assertSame($answeredAt->getTimestamp(), $message->aiCategorisedAt?->getTimestamp());

        $stats = self::getContainer()->get(MessageAiRepository::class)->holdDelayStats(new DateTimeImmutable('-1 hour'));

        self::assertSame(1, $stats['held']);
        self::assertSame(0, $stats['timedOut']);
    }

    /** A first question put after more than 24.8 days records the longest wait the column holds (#1292). */
    public function testAWaitTooLongForTheColumnIsRecordedAsTheLongestItHolds(): void
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('unasked', '-26 days');
        $message->categoryHeldAt = new DateTimeImmutable('-26 days');
        $this->em->flush();

        $this->handlerWithAModelThatSays('promotions')(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message);

        self::assertSame(MessageCategory::Promotions, $message->aiCategory);
        self::assertSame(2_147_483_647, $message->aiQueueMs);
    }

    /**
     * Mail that was never held is shown in the rules' tab when it arrives, and
     * the assistant's answer can move it afterwards. That move was recorded
     * for the change log and the badges, but no sync event went out, and an
     * open list re-reads itself only on one — so the tab said "1" over a list
     * without the mail until somebody clicked it (#807).
     */
    public function testAMoveOfMailThatWasNeverHeldTellsOpenListsToLookAgain(): void
    {
        $this->assistantSorts(hold: false);
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        $this->em->refresh($message->thread);
        self::assertSame(MessageCategory::Primary, $message->thread->category);

        $this->handlerWithAModelThatSays('promotions')(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message->thread);
        self::assertSame(MessageCategory::Promotions, $message->thread->category);
        self::assertSame([(int) $this->account->id], $this->accountsSynced());
    }

    /** An answer that leaves the mail where it was moves nothing, and says nothing. */
    public function testAnAnswerThatAgreesWithTheRulesAnnouncesNothing(): void
    {
        $this->assistantSorts(hold: false);
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        $this->handlerWithAModelThatSays('primary')(new ClassifyMailMessage([(int) $message->id]));

        self::assertSame([], $this->accountsSynced());
    }

    /** @return list<int> the accounts an account.synced went out for */
    private function accountsSynced(): array
    {
        $ids = [];

        foreach ($this->hub->updates as $update) {
            $data = json_decode($update->getData(), true, flags: JSON_THROW_ON_ERROR);

            if ('account.synced' === ($data['type'] ?? null)) {
                $ids[] = (int) $data['accountId'];
            }
        }

        return $ids;
    }

    public function testNothingIsHeldWhenAnAdministratorSwitchedHoldingOff(): void
    {
        $this->assistantSorts(hold: false);
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        self::assertNull($message->categoryHeldAt);
        self::assertNotNull($message->thread?->category);
        self::assertSame([], $this->sentOn('release', ReleaseHeldMailMessage::class));
    }

    /**
     * Somebody sorting by rules has an answer that is already final — no
     * verdict is ever consulted — so there is nothing to wait for.
     */
    public function testNothingIsHeldForSomebodyWhoSortsByRules(): void
    {
        $this->assistantSorts(source: CategorySource::Rules);
        $this->importFinished();

        $message = $this->message('fresh', '-1 minute');
        $this->ingest($message);

        self::assertNull($message->categoryHeldAt);
        self::assertSame(MessageCategory::Primary, $message->thread?->category);
    }

    /**
     * The real handler around a model host that answers.
     *
     * Built by hand because the container's OllamaClient is already in use by
     * the time a test body runs and cannot be swapped; everything but the
     * assistant is the container's own.
     */
    private function handlerWithAModelThatSays(string $answer): ClassifyMailHandler
    {
        return $this->handlerAround(new MockResponse((string) json_encode(['message' => ['content' => $answer]])));
    }

    /** One fresh message put to a host that gives this response, and the message as the handler left it. */
    private function askedAbout(MockResponse $response): Message
    {
        $this->assistantSorts();
        $this->importFinished();

        $message = $this->message('asked', '-1 minute');
        $this->ingest($message);

        ($this->handlerAround($response))(new ClassifyMailMessage([(int) $message->id]));

        $this->em->refresh($message);

        return $message;
    }

    /** @return list<int> what the catch-up sweep would offer this person */
    private function unclassified(): array
    {
        return self::getContainer()->get(MessageAiRepository::class)->unclassifiedIdsForUser((int) $this->user->id, 100);
    }

    private function handlerAround(MockResponse $response): ClassifyMailHandler
    {
        $container = self::getContainer();

        $assistant = new AiAssistant(
            $container->get(AiSettingsRepository::class),
            new OllamaClient(
                new MockHttpClient($response),
                new NullLogger(),
            ),
            new OpenAiClient(new MockHttpClient([]), new NullLogger()),
            $container->get(AiCallRecorder::class),
            new NullLogger(),
        );

        return new ClassifyMailHandler(
            $container->get(MessageRepository::class),
            self::getContainer()->get(MessageThreadCategoryRepository::class),
            $container->get(ContactRepository::class),
            $container->get(MessageCategorizer::class),
            $assistant,
            $container->get(AiPermissions::class),
            $container->get(PromptLibrary::class),
            $container->get(LiveMailPriority::class),
            $container->get(HeldMailReleaser::class),
            $this->em,
            new NullLogger(),
            $container->get(\App\Jmap\State\StateManager::class),
            new SyncNotifier($this->hub, new NullLogger()),
            $container->get(\App\Repository\Mail\InboxCategory\InboxCategoryRepository::class),
        );
    }

    private function ingest(Message $message): void
    {
        self::getContainer()->get(PostIngestPipeline::class)->run(
            $this->account,
            [new IngestedMessage($message, $this->account, null)],
        );
    }

    /** @return list<class-string> */
    private function classesOn(string $queue): array
    {
        return array_map(
            static fn ($envelope): string => $envelope->getMessage()::class,
            $this->transport($queue)->getSent(),
        );
    }

    /**
     * @param class-string $class
     *
     * @return list<\Symfony\Component\Messenger\Envelope>
     */
    private function sentOn(string $queue, string $class): array
    {
        return array_values(array_filter(
            $this->transport($queue)->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof $class,
        ));
    }

    private function transport(string $name): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.' . $name);

        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    /** The installation has the assistant sorting mail, and so does this person. */
    private function assistantSorts(CategorySource $source = CategorySource::Assistant, bool $hold = true, int $backlogDays = AiSettings::DEFAULT_CATEGORISE_BACKLOG_DAYS): void
    {
        $settings = $this->em->getRepository(AiSettings::class)->findOneBy([]) ?? new AiSettings();

        $settings->isEnabled             = true;
        $settings->baseUrl               = 'http://model-host.invalid:11434';
        $settings->chatModel             = 'qwen3:4b-instruct';
        $settings->categorisationEnabled = true;
        $settings->holdUntilClassified   = $hold;
        $settings->holdMaxSeconds        = AiSettings::DEFAULT_HOLD_MAX_SECONDS;
        $settings->categoriseBacklogDays = $backlogDays;

        $this->em->persist($settings);

        $this->user->categorySorting->source = $source->value;

        $this->em->flush();
    }

    /** What ends an IMAP import: no folder has history left to bring in. */
    private function importFinished(): void
    {
        $this->mailbox->syncedAt       = new DateTimeImmutable('-1 day');
        $this->mailbox->importFloorUid = 0;

        $this->em->flush();
    }

    /** An Inbox arrival, the kind a hold applies to. */
    private function inboxMessage(string $slug, string $received): Message
    {
        $message = $this->message($slug, $received);
        $message->arrivedIn = ArrivalPlace::Inbox;
        $message->addLabel(self::getContainer()->get(LabelResolver::class)->systemLabel(LabelRole::Inbox, $this->account));
        $this->em->flush();

        return $message;
    }

    /** A tab of the reader's own, described so the assistant is offered it. */
    private function ownTab(): \App\Entity\Mail\InboxCategory
    {
        $tab              = new \App\Entity\Mail\InboxCategory();
        $tab->usr         = $this->user;
        $tab->name        = 'Kids';
        $tab->description = 'Mail from the school.';
        $this->em->persist($tab);
        $this->em->flush();

        return $tab;
    }

    /** Persisted and flushed, which is the pipeline's stated precondition. */
    private function message(string $slug, string $received): Message
    {
        $message = new Message();
        $message->account = $this->account;
        $message->addLocation($this->mailbox, null);
        $message->subject = 'Hold fixture ' . $slug;
        $message->fromAddress = 'somebody@elsewhere.test';
        $message->receivedAt = new DateTimeImmutable($received);
        $message->hasAttachments = false;
        $message->bodyHtml = '<p>hello</p>';
        $message->messageId = sprintf('<hold-%s-%s@example.test>', $slug, uniqid('', true));

        $this->em->persist($message);
        $this->em->flush();

        return $message;
    }

    private function seed(): void
    {
        $this->user = new User();
        $this->user->email = 'hold-' . uniqid('', true) . '@example.test';
        $this->user->nameFirst = 'Hold';
        $this->user->nameLast = 'Flow';
        $this->user->roles = ['ROLE_USER'];
        $this->user->password = 'x';
        $this->em->persist($this->user);

        $this->account = new Account();
        $this->account->usr = $this->user;
        $this->account->email = 'hold-fixture@example.test';
        $this->account->username = 'hold-fixture@example.test';
        $this->account->imapHost = 'localhost';
        $this->account->imapPort = 993;
        $this->account->imapEncryption = 'ssl';
        $this->account->smtpHost = 'localhost';
        $this->account->smtpPort = 587;
        $this->account->smtpEncryption = 'starttls';
        $this->account->password = 'x';
        $this->account->authType = 'password';
        $this->account->mailEnabled = true;
        $this->em->persist($this->account);

        $this->mailbox = new Mailbox();
        $this->mailbox->account = $this->account;
        $this->mailbox->name = 'INBOX';
        $this->mailbox->fullPath = 'INBOX';
        $this->mailbox->isSyncEnabled = true;
        $this->mailbox->isIdleEnabled = false;
        $this->em->persist($this->mailbox);

        $this->em->flush();
    }
}

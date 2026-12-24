<?php

declare(strict_types=1);

namespace App\Tests\Service\Ai;

use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Ai\OllamaClient;
use App\Service\Ai\ThreadSummariser;
use App\Service\Ai\ThreadTranscript;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which end of a long conversation survives, and what the hash notices.
 *
 * THE TRUNCATION IS THE OPPOSITE OF ReplyContextReader'S, ON PURPOSE
 * ─────────────────────────────────────────────────────────────────
 * That class keeps the newest turns because a reply is shaped by what it
 * answers. A summary is shaped by what the thread is FOR, which is stated at
 * the top and never again — so this keeps the head, and keeps the newest turn
 * as well because where a conversation has got to is the other half of what a
 * reader wants. Getting that backwards produces a summary that describes three
 * replies to a question it never states, and nothing errors.
 *
 * THE HASH IS THE OTHER SUBJECT, AND IT IS THE REASON THE FEATURE WORKS
 * ────────────────────────────────────────────────────────────────────
 * Every timestamp and counter candidate fails silently — see
 * Version20260902100100, which lists them. The highest-value assertion in this
 * file is the one that says marking a thread READ leaves the hash alone, since
 * opening a thread is what marks it read and a key that moved there would make
 * every summary stale on the very next open.
 *
 * Everything happens inside one transaction that is rolled back, so the shared
 * test database is left as it was found.
 */
final class ThreadTranscriptTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $em;
    private ThreadTranscript $transcript;
    private MessageRepository $messages;

    /** @var list<Message> oldest first */
    private array $turns = [];

    private MessageThread $thread;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->messages   = $container->get(MessageRepository::class);
        $this->transcript = new ThreadTranscript($this->messages);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /** Oldest first, each turn named by its sender. */
    public function testTheConversationArrivesOldestFirst(): void
    {
        $this->seedThread(['what time do you open', 'nine, most days', 'and on Sunday?']);

        $text = $this->transcript->forThread($this->thread);

        self::assertLessThan(
            mb_strpos($text, 'and on Sunday?'),
            mb_strpos($text, 'what time do you open'),
            'the transcript arrived newest-first, which is not how a conversation reads',
        );

        self::assertSame(3, substr_count($text, 'From: '));
    }

    /**
     * A thread written in HTML alone is summarised from what it says (#477).
     * Its messages have no text part, and the summariser was handed headers
     * and nothing else: "exchanged emails, but no message content".
     */
    public function testAnHtmlOnlyTurnContributesItsWords(): void
    {
        $this->seedThread(['what time do you open', null]);

        $this->turns[1]->bodyHtml = '<html><head><style>p { margin: 0 }</style></head><body><p>Nine, <b>most</b> days</p></body></html>';
        $this->em->flush();

        $text = $this->transcript->forThread($this->thread);

        self::assertStringContainsString('Nine, most days', $text);
        self::assertStringNotContainsString('margin', $text, 'the stylesheet reached the model as if it were prose');
    }

    /**
     * THE ONE THAT MATTERS. A thread past the budget keeps its opening AND its
     * newest turn, and drops the middle.
     *
     * The opening is the request the thread is about; the newest turn is where
     * it has got to. Everything in between is the "as discussed" and the
     * scheduling, which is what a summary can afford to lose.
     */
    public function testAnOversizedThreadKeepsTheOpeningAndTheNewestTurn(): void
    {
        $long = str_repeat('x', (int) (ThreadSummariser::TRANSCRIPT_BUDGET * 0.4));

        $this->seedThread([
            'THE-OPENING-TURN ' . $long,
            'A-MIDDLE-TURN ' . $long,
            'ANOTHER-MIDDLE-TURN ' . $long,
            'THE-NEWEST-TURN ' . $long,
        ]);

        $text = $this->transcript->forThread($this->thread);

        self::assertStringContainsString('THE-OPENING-TURN', $text, 'the request the thread is about was dropped');
        self::assertStringContainsString('THE-NEWEST-TURN', $text, 'where the thread has got to was dropped');
        self::assertStringNotContainsString('ANOTHER-MIDDLE-TURN', $text);
    }

    /**
     * And the gap is announced, with a count.
     *
     * A model told a conversation was cut says so; a model handed a silently
     * truncated one invents the middle — and an invented middle is
     * indistinguishable from a real one to somebody who asked for a summary
     * precisely so they would not have to read the messages.
     */
    public function testTheDroppedMiddleIsAnnouncedRatherThanSilentlyClosed(): void
    {
        $long = str_repeat('x', (int) (ThreadSummariser::TRANSCRIPT_BUDGET * 0.4));

        $this->seedThread([
            'first ' . $long,
            'second ' . $long,
            'third ' . $long,
            'fourth ' . $long,
        ]);

        $text = $this->transcript->forThread($this->thread);

        self::assertMatchesRegularExpression('/\[… \d+ messages omitted here …\]/u', $text);
    }

    /** A conversation that fits carries no marker, because there is no gap to announce. */
    public function testAThreadThatFitsCarriesNoElisionMarker(): void
    {
        $this->seedThread(['short one', 'short two', 'short three']);

        self::assertStringNotContainsString('omitted here', $this->transcript->forThread($this->thread));
    }

    /**
     * A single turn past the budget on its own is kept anyway.
     *
     * An empty transcript makes ThreadSummariser refuse outright, which is a
     * worse answer than a long one — and a one-message thread is refused for
     * being one message, not for being long.
     */
    public function testASingleOversizedTurnIsStillHandedOver(): void
    {
        $this->seedThread(['ONLY-TURN ' . str_repeat('y', ThreadSummariser::TRANSCRIPT_BUDGET * 2)]);

        self::assertStringContainsString('ONLY-TURN', $this->transcript->forThread($this->thread));
    }

    /**
     * A two-message thread is bounded, which it was not.
     *
     * trimmed() drops whole TURNS, and it keeps the first and the last whatever
     * they cost. On a two-message thread the first and the last are the entire
     * thread, so TRANSCRIPT_BUDGET was not applied at all — not rarely, by
     * construction, on most threads there are.
     *
     * One deeply forwarded mail is a single turn of several hundred kilobytes,
     * and it went to the model whole. Nothing reported it: measured, Ollama
     * answers an 800,000-character prompt with HTTP 200 and silently truncates
     * it to num_ctx. So the model read whichever end of the chain survived the
     * truncation and summarised that — a summary confidently about the wrong
     * message, with no error anywhere.
     *
     * The assertion is on the ORDER of magnitude rather than an exact length:
     * the clip is per turn, so two clipped turns plus their header lines can
     * exceed the budget somewhat, and pinning the arithmetic would make this a
     * test of intdiv() rather than of the bound existing at all.
     */
    public function testATwoTurnThreadOfHugeMessagesIsStillBounded(): void
    {
        $this->seedThread([
            'FIRST ' . str_repeat('a', ThreadSummariser::TRANSCRIPT_BUDGET * 5),
            'LAST '  . str_repeat('b', ThreadSummariser::TRANSCRIPT_BUDGET * 5),
        ]);

        $transcript = $this->transcript->forThread($this->thread);

        self::assertLessThan(
            ThreadSummariser::TRANSCRIPT_BUDGET * 2,
            mb_strlen($transcript),
            'two oversized turns must not hand the model ten times the budget',
        );

        // Both turns still present, and both said to be incomplete. A clipped
        // message that does not announce itself is the silent failure again in
        // a smaller place: a summary written from the first third of a mail
        // must not read as one written from all of it.
        self::assertStringContainsString('FIRST', $transcript);
        self::assertStringContainsString('LAST', $transcript);
        self::assertSame(
            2,
            substr_count($transcript, 'is not shown'),
            'each clipped turn says so',
        );
    }

    /**
     * isPartial() is what the card reads, so it has to answer both trims.
     *
     * The reader's question is not which mechanism trimmed the conversation —
     * whole turns dropped from the middle and one turn clipped at its end are
     * the same sentence to somebody deciding whether to read the thread
     * underneath. Getting either wrong means a summary written from part of a
     * conversation presented as one written from all of it, which is the exact
     * silent degradation the elision marker already exists to prevent one level
     * up.
     *
     * seedThread() builds its own user, account and thread on every call, so
     * the three cases here do not share a fixture.
     */
    public function testPartialIsTrueForBothKindsOfTrimAndFalseForNeither(): void
    {
        $this->seedThread(['short one', 'short two']);
        self::assertFalse(
            ThreadTranscript::isPartial($this->transcript->forThread($this->thread)),
            'a conversation that fits was shown in full',
        );

        $this->seedThread([
            'FIRST ' . str_repeat('a', ThreadSummariser::TRANSCRIPT_BUDGET * 5),
            'LAST '  . str_repeat('b', ThreadSummariser::TRANSCRIPT_BUDGET * 5),
        ]);
        self::assertTrue(
            ThreadTranscript::isPartial($this->transcript->forThread($this->thread)),
            'a clipped turn is a partial conversation',
        );

        $this->seedThread(array_fill(0, 12, str_repeat('c', 2000)));
        self::assertTrue(
            ThreadTranscript::isPartial($this->transcript->forThread($this->thread)),
            'dropped turns are a partial conversation',
        );
    }

    /**
     * A full run sends the conversation, and is still bounded.
     *
     * Both halves matter. It has to actually send more — otherwise the button
     * spends a much longer wait to produce the same summary — and it must still
     * stop somewhere, because the whole mechanism behind it is asking the host
     * to reserve a context window, and a window is memory. An unbounded
     * "send everything" would let one absurd thread ask a modest machine for an
     * allocation it cannot make, and a failed allocation costs the reader the
     * entire wait and produces nothing.
     */
    public function testAFullRunSendsMoreButStillStopsSomewhere(): void
    {
        $this->seedThread([
            'FIRST ' . str_repeat('a', ThreadSummariser::TRANSCRIPT_BUDGET * 40),
            'LAST '  . str_repeat('b', ThreadSummariser::TRANSCRIPT_BUDGET * 40),
        ]);

        $normal = $this->transcript->forThread($this->thread);
        $full   = $this->transcript->forThread($this->thread, true);

        self::assertGreaterThan(
            mb_strlen($normal) * 4,
            mb_strlen($full),
            'a full run has to send substantially more, or the wait buys nothing',
        );

        self::assertLessThanOrEqual(
            ThreadSummariser::FULL_TRANSCRIPT_CEILING * 2 + 500,
            mb_strlen($full),
            'and it still has a ceiling, because num_ctx is memory on somebody else\'s machine',
        );

        // Past the ceiling it is STILL partial, and says so. The button is
        // withdrawn on that answer rather than inviting a second identical wait.
        self::assertTrue(ThreadTranscript::isPartial($full));
    }

    /**
     * The context window asked for follows the transcript, and is bounded.
     *
     * Sized rather than fixed: a window is allocated whole whether the prompt
     * fills it or not, so asking for the maximum on every full run would make
     * a two-message thread as expensive as a hundred-message one.
     */
    public function testTheContextWindowIsSizedToTheTranscriptAndCapped(): void
    {
        $small = ThreadSummariser::contextFor(str_repeat('a', 1000));
        $large = ThreadSummariser::contextFor(str_repeat('a', 90000));

        self::assertGreaterThanOrEqual(4096, $small, 'never below the default the host would have used');
        self::assertGreaterThan($small, $large, 'a longer conversation asks for a longer window');
        self::assertLessThanOrEqual(32768, $large, 'and never more than a host can be expected to allocate');
        self::assertSame(0, $large % 1024, 'windows are sized in whole blocks');
    }

    /**
     * The patience scales with the prompt, and never shrinks below the ordinary
     * one.
     *
     * THE FULL OPTION SHIPPED WITHOUT THIS AND DID NOT WORK. The client's
     * timeout is an IDLE timeout, and a full run is by design one enormous
     * silence: nothing arrives from the host between the request and the first
     * token, because the model loads and the whole prompt is evaluated first.
     * At 8,000 characters that silence is around 42 seconds cold, which is what
     * 120 was chosen to cover; at the full ceiling it is twelve times that, and
     * every full run on a conversation big enough to need one was abandoned at
     * two minutes with kind: timeout while the host was still working on it.
     *
     * Asserted as a relationship rather than against exact seconds — the
     * numbers are measured constants that should be free to move together
     * without a test that only re-states them.
     */
    public function testAFullRunWaitsLongerForALongerConversation(): void
    {
        $short = ThreadSummariser::timeoutFor(str_repeat('a', 8000));
        $long  = ThreadSummariser::timeoutFor(str_repeat('a', ThreadSummariser::FULL_TRANSCRIPT_CEILING));

        self::assertGreaterThanOrEqual(
            OllamaClient::GENERATE_TIMEOUT,
            $short,
            'a full run is never more impatient than an ordinary one',
        );

        self::assertGreaterThan(
            $short * 2,
            $long,
            'a conversation at the ceiling is a far longer silence and has to be waited out',
        );

        // The number that actually mattered: the ceiling's silent window is
        // several minutes on the reference host, and 120 s is where this broke.
        self::assertGreaterThan(
            300.0,
            $long,
            'the ceiling must not be abandoned inside the prompt evaluation it asked for',
        );
    }

    /**
     * A turn with no text part still appears, as its sender line.
     *
     * ReplyContextReader's reason, unchanged: dropping it would silently close
     * a gap, and "somebody replied here and we cannot show you what they said"
     * is more use to a model than a turn that never appears at all.
     */
    public function testATurnWithNoBodyStillAppearsAsItsSenderLine(): void
    {
        $this->seedThread([null, 'the newest turn']);

        self::assertSame(2, substr_count($this->transcript->forThread($this->thread), 'From: '));
    }

    /** The list the pane already holds and a fresh read produce the same string. */
    public function testTheHydratedListAndTheQueryAgreeExactly(): void
    {
        $this->seedThread(['one', 'two', 'three']);

        self::assertSame(
            $this->transcript->forThread($this->thread),
            $this->transcript->forMessages($this->messages->forThreadInConversationOrder($this->thread)),
            'the pane and the endpoint would hash different strings',
        );
    }

    // ── Drafts (#1224) ────────────────────────────────────────────────────

    /**
     * A draft is not part of what the conversation said. As a turn of the
     * transcript, the model reported the reader's unsent answer as sent.
     */
    public function testADraftIsLeftOutOfTheTranscriptRatherThanReadAsSent(): void
    {
        $this->seedThread(['what time do you open', 'nine, most days']);
        $this->appendDraft('my unsent answer');

        $text = $this->transcript->forThread($this->thread);

        self::assertStringNotContainsString('my unsent answer', $text, 'the draft went to the model as a sent turn');
        self::assertSame(2, substr_count($text, 'From: '));
    }

    /** The pane's hydrated list carries the draft too, and gets the same text. */
    public function testTheHydratedListLeavesTheDraftOutToo(): void
    {
        $this->seedThread(['one', 'two']);
        $this->appendDraft('still writing');

        self::assertSame(
            $this->transcript->forThread($this->thread),
            $this->transcript->forMessages($this->messages->forThreadInConversationOrder($this->thread)),
        );
    }

    /**
     * Saving the draft again leaves the key alone: it is not in the text, so a
     * summary of the conversation stays current while the reader writes.
     */
    public function testRewritingADraftLeavesTheKeyAlone(): void
    {
        $this->seedThread(['one', 'two']);
        $draft = $this->appendDraft('first words');

        $before = ThreadTranscript::hash($this->transcript->forThread($this->thread));

        $draft->bodyText = 'first words, and more';
        $this->em->flush();
        $this->em->clear();

        self::assertSame($before, ThreadTranscript::hash($this->transcript->forThread($this->reloadThread())));
    }

    /**
     * One mail and a draft answering it is one message said, which is not a
     * conversation to summarise. messageCount says two.
     */
    public function testAMailAndADraftAreNotEnoughToSummarise(): void
    {
        $this->seedThread(['what time do you open']);
        $this->appendDraft('nine, I think');
        $this->em->clear();

        $thread = $this->reloadThread();

        self::assertSame(2, $thread->messageCount);
        self::assertFalse(ThreadSummariser::hasEnoughToSummarise($thread), 'a draft counted as a turn of the conversation');
    }

    /** And two mails are, with or without a draft beside them. */
    public function testTwoMailsAreEnoughWhateverDraftIsBesideThem(): void
    {
        $this->seedThread(['what time do you open', 'nine, most days']);
        $this->appendDraft('thanks');
        $this->em->clear();

        self::assertTrue(ThreadSummariser::hasEnoughToSummarise($this->reloadThread()));
    }

    // ── The staleness key ─────────────────────────────────────────────────

    /**
     * THE HIGHEST-VALUE ASSERTION IN THIS FILE.
     *
     * Marking a thread read does not move the key. This is the case
     * MAX(message.updated_at) would have failed: ThreadStatusUpdater writes
     * `seenAt` through the ORM, PreUpdate fires, and every message in the thread
     * gets a new updated_at — so a summary would be stale the moment somebody
     * opened the thread to read it, which is the only way anybody sees it.
     */
    public function testMarkingTheConversationReadLeavesTheKeyAlone(): void
    {
        $this->seedThread(['one', 'two']);

        $before = ThreadTranscript::hash($this->transcript->forThread($this->thread));

        foreach ($this->turns as $turn) {
            $turn->seenAt = new DateTimeImmutable();
        }

        $this->thread->unreadCount = 0;
        $this->thread->starredAt   = new DateTimeImmutable();
        $this->em->flush();
        $this->em->clear();

        self::assertSame(
            $before,
            ThreadTranscript::hash($this->transcript->forThread($this->reloadThread())),
            'reading or starring a conversation made its summary look out of date',
        );
    }

    /** A message arriving moves it. */
    public function testAMessageArrivingMovesTheKey(): void
    {
        $this->seedThread(['one', 'two']);

        $before = ThreadTranscript::hash($this->transcript->forThread($this->thread));

        $this->appendTurn('three');

        self::assertNotSame($before, ThreadTranscript::hash($this->transcript->forThread($this->thread)));
    }

    /**
     * And so does a message LEAVING, which is the one every timestamp candidate
     * misses: lastMessageAt only ever moves forward, and no deletion path moves
     * it back.
     */
    public function testDeletingTheNewestMessageMovesTheKey(): void
    {
        $this->seedThread(['one', 'two', 'three']);

        $before = ThreadTranscript::hash($this->transcript->forThread($this->thread));

        $this->em->remove($this->turns[2]);
        $this->em->flush();
        $this->em->clear();

        self::assertNotSame(
            $before,
            ThreadTranscript::hash($this->transcript->forThread($this->reloadThread())),
            'a summary survived the deletion of the message it described',
        );
    }

    /**
     * And a draft rewritten in place, which is the other one: recordActivity()
     * returns early for an unsent draft, so lastMessageAt never moves for it.
     */
    public function testEditingAMessageBodyMovesTheKey(): void
    {
        $this->seedThread(['one', 'two']);

        $before = ThreadTranscript::hash($this->transcript->forThread($this->thread));

        $this->turns[1]->bodyText = 'two, rewritten';
        $this->em->flush();
        $this->em->clear();

        self::assertNotSame($before, ThreadTranscript::hash($this->transcript->forThread($this->reloadThread())));
    }

    // ── Scaffolding ───────────────────────────────────────────────────────

    private function reloadThread(): MessageThread
    {
        $thread = $this->em->find(MessageThread::class, $this->thread->id);

        self::assertInstanceOf(MessageThread::class, $thread);

        return $thread;
    }

    /** @param list<string|null> $bodies oldest first */
    private function seedThread(array $bodies): void
    {
        $user = new User();
        $user->email     = 'transcript-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Thread';
        $user->nameLast  = 'Transcript';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $account = new Account();
        $account->usr            = $user;
        $account->email          = 'transcript-fixture@example.test';
        $account->username       = 'transcript-fixture@example.test';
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

        $thread                    = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = 'Opening hours';
        $thread->normalizedSubject = 'opening hours';
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->lastMessageAt     = new DateTimeImmutable();
        $thread->messageCount      = count($bodies);
        $this->em->persist($thread);

        $this->thread = $thread;

        foreach ($bodies as $index => $body) {
            $this->turns[] = $this->message($account, $thread, $body, $index);
        }

        $this->em->flush();
    }

    private function appendTurn(?string $body): void
    {
        $account = $this->thread->account;

        self::assertInstanceOf(Account::class, $account);

        $this->turns[] = $this->message($account, $this->thread, $body, count($this->turns));
        $this->em->flush();
    }

    /** An unsent reply, the newest message of the thread, as one written here is stored. */
    private function appendDraft(string $body): Message
    {
        $account = $this->thread->account;

        self::assertInstanceOf(Account::class, $account);

        $draft = $this->message($account, $this->thread, $body, count($this->turns));
        $draft->flags      = ['\\Draft'];
        $draft->receivedAt = null;
        $draft->sentAt     = null;

        $this->thread->messageCount = (int) $this->thread->messageCount + 1;
        $this->turns[]              = $draft;
        $this->em->flush();

        return $draft;
    }

    private function message(Account $account, MessageThread $thread, ?string $body, int $index): Message
    {
        $message = new Message();
        $message->account        = $account;
        $message->thread         = $thread;
        $message->subject        = 'Opening hours';
        $message->bodyText       = $body;
        $message->fromName       = sprintf('Sender %d', $index);
        $message->fromAddress    = sprintf('sender%d@example.test', $index);
        $message->messageId      = sprintf('transcript-%s-%d@example.test', uniqid('', true), $index);
        $message->receivedAt     = (new DateTimeImmutable('2026-03-01 09:00:00'))->modify(sprintf('+%d minutes', $index));
        $message->sentAt         = $message->receivedAt;
        $message->hasAttachments = false;
        $message->flags          = [];
        $this->em->persist($message);

        return $message;
    }
}

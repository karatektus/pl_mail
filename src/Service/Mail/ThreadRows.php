<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\DTO\Mail\AttachmentChip;
use App\Domain\DTO\Mail\ThreadRow;
use App\Domain\DTO\Mail\ThreadRowMessage;
use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Enum\Mail\SendFailure;
use App\Domain\Enum\MessageList\AttachmentDisplay;
use App\Entity\User\User;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Repository\Mail\Message\MessageListRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\MessagePart\MessagePartRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Service\Mail\SenderPicture\SenderPictures;
use DateTimeImmutable;
use Doctrine\Common\Collections\AbstractLazyCollection;
use Doctrine\Common\Collections\Collection;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Service\ResetInterface;

/**
 * What a page of conversation rows reads from their messages, fetched once.
 *
 * ── What this replaces ──────────────────────────────────────────────────────
 * The row used to walk `thread.messages`, so the list preloaded that whole
 * collection with a fetch join: every message of every thread on the page,
 * hydrated in full — body text, raw HTML, sanitised HTML, the header blob —
 * to read a sender and a date off each and a snippet off the last. On a page of
 * long newsletter threads that was megabytes per render of mail nobody could
 * see from the list.
 *
 * Now it is two statements for the page: the row fields of every message
 * (MessageRepository::findRowFieldsForThreads), and the stored preview of the
 * ONE message per row whose snippet is shown (Message::$preview). Only where
 * that is missing or stale are its two body columns fetched, the snippet
 * flattened here, once per row, and kept for the next list — two statements
 * more, on the first listing of a row and never again.
 *
 * ── The three ways a row is asked for ───────────────────────────────────────
 * A list page calls preload() with its rows first. A single row re-rendered on
 * its own — a status stream after archive or star — was never preloaded and is
 * loaded alone, which costs what the lazy collection used to. And a thread
 * whose messages are ALREADY in memory — the thread view, a sync that just
 * assembled it — is read from the entities, because those are the truth for
 * this request and may hold a message not yet flushed.
 *
 * ── One side of a partly deleted conversation ──────────────────────────────
 * A thread with some of its messages in the bin is listed in Trash and in its
 * other lists at once (#268). Each row is drawn from the messages on its side
 * only (BinView): sender, snippet, draft, count and date. A side with nothing
 * on it is a thread wholly on the other, which is drawn whole.
 *
 * ── Attachment chips ────────────────────────────────────────────────────────
 * A row that names its files (#608) needs their names, which the row fields do
 * not carry. That is a third statement, made only for somebody whose list shows
 * chips: everybody else's row needs to know there ARE files, which
 * `hasAttachments` already says. Read from the entities when the parts are in
 * memory anyway (the settings page's sample rows are built that way), because
 * that costs nothing either way.
 *
 * Resettable because FrankenPHP and the Messenger workers keep this alive
 * between requests, and a row answered from a previous one is stale.
 */
final class ThreadRows implements ResetInterface
{
    /** @var array<int, ThreadRow> thread id => its row */
    private array $rows = [];

    public function __construct(
        private readonly MessageThreadRepository $threads,
        private readonly MessageRepository $messages,
        private readonly MessageSnippet $snippet,
        private readonly BinView $bin,
        private readonly MessagePartRepository $parts,
        private readonly Security $security,
        private readonly SenderPictures $senderPictures,
        private readonly MessageListRepository $emails,
        private readonly SendsUnderWay $underWay,
    ) {
    }

    public function reset(): void
    {
        $this->rows = [];
    }

    /**
     * Everything one page of thread ROWS reads, in four queries.
     *
     * One entry point for the six list views. A list that gets one preload and
     * not another is the failure this exists to prevent — search once cost
     * fifty queries more than the inbox for the same rows because it skipped
     * the label preload — so adding a fifth thing the row needs should mean
     * editing this method, not auditing every controller.
     *
     * @param MessageThread[] $threads
     */
    public function preload(array $threads): void
    {
        if ([] === $threads) {
            return;
        }

        $this->threads->preloadForRows($threads);

        $ids = [];

        foreach ($threads as $thread) {
            if (null !== $thread->id && !$this->inMemory($thread)) {
                $ids[] = $thread->id;
            }
        }

        $this->load($ids);

        // The senders' pictures (#639), one query per source for the page
        // rather than one per row. Every sender on the row, not only the one
        // the template picks: which one it picks depends on the list (Sent
        // shows none), and over-loading a few addresses costs nothing.
        $addresses = [];

        foreach ($threads as $thread) {
            if (null === $thread->id || false === isset($this->rows[$thread->id])) {
                continue;
            }

            foreach ($this->rows[$thread->id]->messages as $message) {
                $addresses[] = $message->fromAddress;
            }
        }

        $this->senderPictures->preload($addresses);
    }

    /**
     * The same for a page of single-email rows (#615): their labels,
     * accounts and conversations in one query, and their senders' pictures.
     * A row reads the email itself, so there is no row to build.
     *
     * @param list<Message> $messages
     */
    public function preloadEmails(array $messages): void
    {
        if ([] === $messages) {
            return;
        }

        $this->emails->preloadForRows($messages);

        $drafts = [];

        foreach ($messages as $message) {
            if (true === $message->isDraft() && null !== $message->id) {
                $drafts[] = $message->id;
            }
        }

        $this->underWay->preload($drafts);

        $this->senderPictures->preload(array_map(static fn (Message $message): ?string => $message->fromAddress, $messages));
    }

    public function for(MessageThread $thread): ThreadRow
    {
        if (null === $thread->id || $this->inMemory($thread)) {
            return $this->fromEntities($thread);
        }

        if (!isset($this->rows[$thread->id])) {
            $this->load([$thread->id]);
        }

        return $this->rows[$thread->id];
    }

    /**
     * An initialised collection is Doctrine's in-memory truth, so it wins over
     * a fetched copy; an uninitialised one costs nothing to ask about.
     */
    private function inMemory(MessageThread $thread): bool
    {
        $messages = $thread->messages;

        return !$messages instanceof AbstractLazyCollection || $messages->isInitialized();
    }

    private function fromEntities(MessageThread $thread): ThreadRow
    {
        $entities = array_values($thread->messages->toArray());
        $all      = array_map(ThreadRowMessage::of(...), $entities);
        $order    = self::chronologicalKeys($all);
        $all      = array_map(static fn (int $key): ThreadRowMessage => $all[$key], $order);
        $entities = array_map(static fn (int $key): Message => $entities[$key], $order);
        $kept     = $this->side($all);

        // The entity behind the side's latest, for the body its snippet needs.
        $latest = null;

        foreach ($entities as $index => $entity) {
            if (in_array($all[$index], $kept, true)) {
                $latest = $entity;
            }
        }

        $chips = [];

        foreach ($entities as $index => $entity) {
            if (false === in_array($all[$index], $kept, true) || false === $this->readParts($entity->messageParts)) {
                continue;
            }

            foreach ($entity->messageParts as $part) {
                if (true === $part->isListed()) {
                    $chips[] = AttachmentChip::of($part);
                }
            }
        }

        return new ThreadRow(
            $kept,
            $this->snippet->of($latest),
            true === $latest?->crypto?->isEncrypted(),
            count($kept) < count($all),
            $chips,
            array_any($entities, static fn ($message): bool => $message->isPinned()),
        );
    }

    /**
     * Whether the signed-in reader's list names files under its rows. Asked
     * per call rather than kept, because this service outlives the request
     * and the setting can change between two of them.
     */
    private function wantsChips(): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && AttachmentDisplay::Chips === $user->messageList->attachments;
    }

    /**
     * Whether to walk a message's parts for its chips: when the reader wants
     * chips, or when the parts are in memory already and walking them is free.
     *
     * @param Collection<int, \App\Entity\Mail\MessagePart> $parts
     */
    private function readParts(Collection $parts): bool
    {
        return (!$parts instanceof AbstractLazyCollection || $parts->isInitialized()) || $this->wantsChips();
    }

    /**
     * Each thread's attachment chips, in one statement for the page; nothing
     * at all unless the reader's list shows chips.
     *
     * @param array<int, list<ThreadRowMessage>> $byThread
     *
     * @return array<int, list<AttachmentChip>> thread id => its chips
     */
    private function chipsFor(array $byThread): array
    {
        if (false === $this->wantsChips()) {
            return [];
        }

        $threadOf = [];

        foreach ($byThread as $threadId => $messages) {
            foreach ($messages as $message) {
                if (null !== $message->id && true === $message->hasAttachments) {
                    $threadOf[$message->id] = $threadId;
                }
            }
        }

        $chips = [];

        foreach ($this->parts->findListedForMessages(array_keys($threadOf)) as $part) {
            $chips[$threadOf[$part['messageId']]][] = new AttachmentChip(
                (int) $part['id'],
                $part['filename'],
                $part['contentType'],
                true === $part['sealed'],
            );
        }

        return $chips;
    }

    /**
     * The messages on the side being looked at: the deleted ones in Trash, the
     * others anywhere else — or all of them, when that side has none.
     *
     * @param list<ThreadRowMessage> $messages
     *
     * @return list<ThreadRowMessage>
     */
    private function side(array $messages): array
    {
        $inBin = $this->bin->isOpen();
        $kept  = array_values(array_filter(
            $messages,
            static fn (ThreadRowMessage $message): bool => $message->trashed === $inBin,
        ));

        return [] === $kept ? $messages : $kept;
    }

    /**
     * @param list<int> $threadIds
     */
    private function load(array $threadIds): void
    {
        if ([] === $threadIds) {
            return;
        }

        /** @var array<int, list<ThreadRowMessage>> $byThread */
        $byThread = array_fill_keys($threadIds, []);

        /** @var array<int, true> $emailPinned conversations holding a pinned email (#615) */
        $emailPinned = [];

        foreach ($this->messages->findRowFieldsForThreads($threadIds) as $row) {
            $flags = is_array($row['flags']) ? $row['flags'] : [];

            if ((int) ($row['pinned'] ?? 0) > 0) {
                $emailPinned[(int) $row['threadId']] = true;
            }

            /** @var DateTimeImmutable $createdAt */
            $createdAt = $row['createdAt'];

            $byThread[(int) $row['threadId']][] = new ThreadRowMessage(
                (int) $row['id'],
                self::stringOrNull($row['fromAddress']),
                self::stringOrNull($row['fromName']),
                is_array($row['toAddresses']) ? $row['toAddresses'] : null,
                in_array(MessageFlag::DRAFT->value, $flags, true),
                self::dateOrNull($row['receivedAt']),
                self::dateOrNull($row['sentAt']),
                $createdAt,
                self::dateOrNull($row['submissionSendAt']),
                (int) ($row['filedAsSent'] ?? 0) > 0,
                self::sendFailureOf($row['sendFailure'] ?? null),
                (int) ($row['trashed'] ?? 0) > 0,
                null === $row['seenAt'],
                true === $row['hasAttachments'],
                in_array(MessageFlag::ANSWERED->value, $flags, true),
                self::dateOrNull($row['updatedAt']),
                true === $row['senderVerified'],
                self::intOrNull($row['sentById'] ?? null),
                self::intOrNull($row['startedById'] ?? $row['sentById'] ?? null),
            );
        }

        /** @var array<int, bool> $narrowed thread id => whether a side was left out */
        $narrowed = [];

        foreach ($byThread as $threadId => $messages) {
            $messages            = array_map(static fn (int $key): ThreadRowMessage => $messages[$key], self::chronologicalKeys($messages));
            $kept                = $this->side($messages);
            $narrowed[$threadId] = count($kept) < count($messages);
            $byThread[$threadId] = $kept;
        }

        $drafts = [];

        foreach ($byThread as $messages) {
            foreach ($messages as $message) {
                if (true === $message->isDraft && null !== $message->id) {
                    $drafts[] = $message->id;
                }
            }
        }

        $this->underWay->preload($drafts);

        $latestIds = [];

        foreach ($byThread as $messages) {
            $latest = $messages[count($messages) - 1] ?? null;

            if (null !== $latest?->id) {
                $latestIds[] = $latest->id;
            }
        }

        // The previews as last made, and the bodies only of the rows where
        // there is none or it was made under other rules — see
        // Message::$preview for why this is not simply made every time.
        $previews = $this->messages->findPreviews($latestIds);
        $missing  = [];

        foreach ($previews as $id => $preview) {
            if (null === $preview['preview'] || MessageSnippet::keyFor($preview['category']) !== $preview['previewKey']) {
                $missing[] = $id;
            }
        }

        $made = [];

        foreach ($this->messages->findSnippetBodies($missing) as $id => $body) {
            $key  = MessageSnippet::keyFor($body['category']);
            $line = $this->snippet->fromBodies($body['bodyHtmlSafe'], $body['bodyText'], $body['category']);

            $made[$id]                    = [$line, $key];
            $previews[$id]['preview']    = $line;
            $previews[$id]['previewKey'] = $key;
        }

        $this->messages->storePreviews($made);

        $chips = $this->chipsFor($byThread);

        foreach ($byThread as $threadId => $messages) {
            $latestId = ($messages[count($messages) - 1] ?? null)?->id;
            $preview  = null !== $latestId ? ($previews[$latestId] ?? null) : null;

            $this->rows[$threadId] = new ThreadRow(
                $messages,
                (string) ($preview['preview'] ?? ''),
                // A thread with no messages has no message row at all, and the
                // nullsafe operator guards the call, not the offset.
                null !== $preview && true === $preview['crypto']?->isEncrypted(),
                $narrowed[$threadId],
                $chips[$threadId] ?? [],
                isset($emailPinned[$threadId]),
            );
        }
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /**
     * The keys of $messages oldest first by effectiveAt(), id breaking ties.
     * Not the query's ORDER BY receivedAt: a reply sent from here has no
     * receivedAt, and PostgreSQL sorts NULL last, so the reply counted as the
     * newest mail of the conversation however much arrived after it — its
     * text was the row's snippet and its sender the row's face.
     *
     * @param list<ThreadRowMessage> $messages
     *
     * @return list<int>
     */
    private static function chronologicalKeys(array $messages): array
    {
        $keys = array_keys($messages);

        usort($keys, static fn (int $a, int $b): int => [$messages[$a]->effectiveAt(), $messages[$a]->id ?? PHP_INT_MAX, $a]
            <=> [$messages[$b]->effectiveAt(), $messages[$b]->id ?? PHP_INT_MAX, $b]);

        return $keys;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function dateOrNull(mixed $value): ?DateTimeImmutable
    {
        return $value instanceof DateTimeImmutable ? $value : null;
    }

    /**
     * The column as the array result gives it: the enum when Doctrine maps it,
     * its string otherwise. Either way, an unknown value is no warning rather
     * than a broken list.
     */
    private static function sendFailureOf(mixed $value): ?SendFailure
    {
        if ($value instanceof SendFailure) {
            return $value;
        }

        return is_string($value) ? SendFailure::tryFrom($value) : null;
    }
}

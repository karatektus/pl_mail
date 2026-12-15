<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Service\Mail\ConversationPresence;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\MessageThread\MessageThreadJmapRepository;

/**
 * "Thread/get" (RFC 8621 §3.1). A Thread is just an id plus its Emails in
 * receivedAt order, which is exactly how MessageThread::$messages is mapped
 * (#[ORM\OrderBy] on receivedAt then id), so no re-sorting is needed here.
 *
 * Four plMail extensions ride along: `snoozedUntil`, `category`, `inboxTab`
 * and `isNew`. Standard clients ignore all four.
 */
final class ThreadGetMethod implements JmapMethod
{
    private const int MAX_OBJECTS = 500;

    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly MessageThreadJmapRepository $messageThreadJmapRepository,
        private readonly StateManager $stateManager,
        private readonly \App\Jmap\Mapper\InboxTabMapper $tabs,
        private readonly ?ConversationPresence $presence = null,
    ) {
    }

    public function name(): string
    {
        return 'Thread/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);
        $accountId = $account->id;

        $requestedIds = $arguments['ids'] ?? null;

        if (null === $requestedIds) {
            throw new MethodException('requestTooLarge', '"ids" is required for Thread/get.');
        }

        if (false === is_array($requestedIds)) {
            throw new MethodException('invalidArguments', '"ids" must be an array.');
        }

        if (count($requestedIds) > self::MAX_OBJECTS) {
            throw new MethodException('requestTooLarge', sprintf('At most %d ids per Thread/get.', self::MAX_OBJECTS));
        }

        $requestedIds = array_values(array_map(
            static fn (mixed $id): string => $context->resolveId((string) $id) ?? (string) $id,
            $requestedIds,
        ));

        // One clock reading for the whole response, and that is not tidiness.
        // `isNew` below is time-dependent, so two threads resolved a few
        // milliseconds apart could straddle the NEW_WINDOW boundary and come
        // back disagreeing about a boundary that is supposed to be one line.
        // NewMailMarkers holds a per-request reading for exactly this reason.
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $threads = $this->messageThreadJmapRepository->findByAccountAndIds(
            $accountId,
            array_map('intval', $requestedIds),
        );

        $list = [];
        $found = [];

        foreach ($threads as $thread) {
            $found[] = (string) $thread->id;

            $emailIds = [];

            foreach ($thread->messages as $message) {
                $emailIds[] = (string) $message->id;
            }

            $list[] = [
                'id' => (string) $thread->id,
                'emailIds' => $emailIds,
                // plMail extension. RFC 8621's Thread has only id and emailIds;
                // this is the one piece of thread state the product owns, and
                // the web UI already acts on it. A client that computed snooze
                // locally instead would disagree with the browser and lose it
                // on reinstall, which is exactly the case the client guide
                // names as ask-don't-work-around.
                //
                // Null when never snoozed *and* when the snooze has already
                // expired — a past timestamp is not a state anything should
                // render, and leaving it would have every client re-implement
                // the comparison.
                'snoozedUntil' => $this->utcOrNull(
                    $thread->isSnoozed() ? $thread->snoozedUntil : null,
                ),
                // plMail extension, and the authoritative one for the inbox
                // tabs: the resolved, most-recent-wins category of the whole
                // conversation, which is what the web's tab bar shows and what
                // Email/query's threadCategory filter agrees with.
                //
                // Published on Thread rather than only on Email because a tab
                // holds conversations, not messages. Email.category is the raw
                // signal this is derived from and is deliberately not
                // filterable — see EmailFilterCompiler::threadCategory().
                //
                // Null means "never classified", which is a real state (mail
                // that predates the classifier, a draft) and not the same as
                // Primary. A client must not fold it into Primary: the server's
                // own inbox query does not, so folding would put mail on the
                // phone's Primary tab that the browser's does not have.
                'category' => $thread->category?->value,
                // plMail extension (urn:plmail:params:jmap:inboxtabs): the tab
                // the web shows this conversation in — a tab of the reader's
                // own, the built-in category, or Primary for a category they
                // switched off. What a client that knows InboxTab draws from;
                // `category` above stays the built-in category whatever the
                // reader did, for clients that know only the five. See
                // InboxTabMapper::tabOf().
                'inboxTab' => $this->tabs->tabOf($thread, $context->user),
                // plMail extension, and the one that had no wire surface at
                // all until a client needed it. Newness is
                // MessageThread::isNewAt(): never put in front of the user AND
                // arrived inside NEW_WINDOW. It is deliberately NOT "unread" —
                // see the property's own note — and the two are allowed to
                // disagree, which is the entire feature.
                //
                // Computed here rather than exposing `listedAt` raw, because
                // the window is half the rule and a client applying it itself
                // would be a second implementation of NEW_WINDOW that drifts
                // the day somebody changes it. A client that wants the badge
                // asks this; a client that wants to retire it sends
                // `isNew: false` to Thread/set.
                'isNew' => $thread->isNewAt($now),
                // plMail extensions for a shared mailbox (#1070): who the
                // conversation was given to (a user id, as the session's
                // shared-mailbox `people` lists them), and who else has it open
                // right now. Presence is not part of the Thread state: it
                // lasts seconds, so a client re-reads it while the
                // conversation is open, at the beat it sends its own.
                'assigneeId' => null === $thread->assignee ? null : (string) $thread->assignee->id,
                'presence' => array_map(
                    static fn (array $entry): array => ['userId' => (string) $entry['user'], 'name' => $entry['name'], 'state' => $entry['state']],
                    $this->presence?->on($thread, $context->user) ?? [],
                ),
            ];
        }

        return [
            'accountId' => (string) $accountId,
            'state' => $this->stateManager->stateFor($accountId, JmapObjectType::Thread),
            'list' => $list,
            'notFound' => array_values(array_diff($requestedIds, $found)),
        ];
    }

    /**
     * The same shape EmailMapper::utcOrNull emits, and for the same reason:
     * clients parse this format exactly, and a value left in the server's
     * local zone would be read as UTC and land hours out.
     */
    private function utcOrNull(?\DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z');
    }
}

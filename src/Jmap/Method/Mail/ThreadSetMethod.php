<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Entity\Label\Label;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Domain\DTO\Mail\MailboxRights;
use App\Domain\Enum\Mail\PresenceState;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Repository\User\User\UserRepository;
use App\Service\Mail\ConversationPresence;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\MailboxActivityLog;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Label\LabelBinding\LabelBindingRepository;
use App\Repository\Mail\MessageThread\MessageThreadJmapRepository;
use App\Repository\Mail\MessageThread\MessageThreadBadgeRepository;
use App\Service\Mail\MoveToService;
use App\Service\Mail\ThreadSnoozeService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Thread/set" — a plMail extension, not RFC 8621.
 *
 * The spec's Thread is read-only: it has no /set, because a thread is derived
 * from its Emails and there is nothing on it to change. plMail's is different
 * in exactly one way — a thread can be snoozed, and that state belongs to the
 * thread rather than to any message in it.
 *
 * Snoozing is not a flag. Setting `snoozedUntil` moves the conversation out of
 * the Inbox and into Snoozed, and app:mail:wake-snoozed brings it back later —
 * see ThreadSnoozeService, which the web UI goes through as well, so a snooze
 * means the same thing whichever client set it.
 *
 * The second settable property is `isNew`, and only ever `false`. That is the
 * JMAP half of the New marker: the web retires a badge by rendering the row
 * (ThreadListRenderer) or by POSTing ids back after a Turbo prefetch, and
 * before this a JMAP client could neither read the marker nor clear it — so a
 * user who triaged on their phone opened the browser to find every conversation
 * from the last day still badged. Retiring is one-way by construction: `true`
 * is refused, because "make this new again" is not a thing the product means
 * and a settable timestamp would let a client invent a display that never
 * happened.
 *
 * The third is `moveTo`, which is not a property at all — nothing reads it
 * back — but an instruction: file this conversation under one mailbox and take
 * it out of the list the user was looking at. It is the web's "Move to", and it
 * is here for the reason snooze is: the meaning lives in a service
 * (MoveToService) that composes archive(), restore() and move() per provider,
 * and a client that rebuilt it out of `Email/set` mailboxIds patches would be a
 * second implementation of that decision. The Android app was exactly that for
 * one release — it attached and detached, which is right for a tag and wrong
 * for a folder on plain IMAP and for anything leaving the bin — and this is
 * what it asked for instead. On a thread because a conversation is the unit of
 * a move, as it is of a snooze.
 *
 * The fourth is `inboxTab`: put the conversation in a tab — a built-in one
 * or one the reader made — the way dragging it onto the tab does on the web,
 * through the same ThreadStatusUpdater::setCategory(). The value is a tab key
 * (see InboxTabMapper); one the reader does not have, a switched-off built-in
 * included, is refused rather than read as Primary.
 *
 * Deliberately narrow. `create` and `destroy` are refused outright: threads
 * come into being by mail arriving and go away when their last message does,
 * and a client that could conjure one would be describing something the rest
 * of the system has no meaning for.
 *
 * Standard clients neither know nor need this method — Thread/get still
 * answers the spec's two properties plus three they will ignore.
 */
final class ThreadSetMethod implements JmapMethod
{
    private const int MAX_OBJECTS = 500;

    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly MessageThreadBadgeRepository $messageThreadBadgeRepository,
        private readonly MessageThreadJmapRepository $messageThreadJmapRepository,
        private readonly StateManager $stateManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly ThreadSnoozeService $snoozeService,
        private readonly MoveToService $moveTo,
        private readonly LabelBindingRepository $bindingRepository,
        private readonly \App\Service\Mail\InboxTabs $inboxTabs,
        private readonly \App\Service\Mail\ThreadStatusUpdater $status,
        private readonly \App\Repository\Mail\InboxCategory\InboxCategoryRepository $inboxCategories,
        private readonly ?MailboxAccess $access = null,
        private readonly ?MailboxActivityLog $activity = null,
        private readonly ?UserRepository $users = null,
        private readonly ?ConversationPresence $presence = null,
    ) {
    }

    public function name(): string
    {
        return 'Thread/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        // Reading is enough to reach the account (#1070): each property then
        // needs its own right — see applyPatch().
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);
        $accountId = (int) $account->id;
        $rights = $this->accountResolver->rights($context->user, $account);

        $oldState = $this->stateManager->stateFor($accountId, JmapObjectType::Thread);

        foreach (['create', 'destroy'] as $unsupported) {
            $value = $arguments[$unsupported] ?? null;

            if (null !== $value && [] !== $value) {
                throw new MethodException(
                    'invalidArguments',
                    sprintf('Thread/set does not support "%s".', $unsupported),
                );
            }
        }

        $update = $arguments['update'] ?? [];

        if (false === is_array($update)) {
            throw new MethodException('invalidArguments', '"update" must be an object.');
        }

        if (count($update) > self::MAX_OBJECTS) {
            throw new MethodException(
                'requestTooLarge',
                sprintf('At most %d objects per Thread/set.', self::MAX_OBJECTS),
            );
        }

        $updated = [];
        $notUpdated = [];

        // Threads whose patch asked for the New marker to be retired,
        // collected rather than written one at a time. A list client sends
        // this for every row it draws, so a page is up to fifty of them in one
        // call -- markListed() is a single UPDATE with its own
        // `listedAt IS NULL` guard, where fifty entity writes would be fifty
        // dirty objects for a column nothing else in this request reads.
        //
        // The entities and not just their ids, because the UPDATE has to be
        // reconciled with the identity map afterwards -- see below.
        $shown = [];

        foreach ($update as $rawId => $patch) {
            $id = $context->resolveId((string) $rawId) ?? (string) $rawId;

            // Scoped by account, so another user's thread id resolves to
            // nothing rather than being reachable by guessing an integer.
            $threads = $this->messageThreadJmapRepository->findByAccountAndIds($accountId, [(int) $id]);
            $thread = $threads[0] ?? null;

            if (null === $thread) {
                $notUpdated[(string) $rawId] = [
                    'type' => 'notFound',
                    'description' => 'No such thread in this account.',
                ];

                continue;
            }

            try {
                if (true === $this->applyPatch($thread, $patch, $context->user, $accountId, $rights)) {
                    $shown[] = $thread;
                }
            } catch (MethodException $error) {
                $notUpdated[(string) $rawId] = $error->toError();

                continue;
            }

            // Null: nothing was changed beyond what was asked for, which is
            // what RFC 8620 §5.3 wants said here. The label moves are not a
            // server-side surprise — they are what snoozing means.
            $updated[(string) $id] = null;
        }

        // The only write this method makes itself. The snooze path flushes
        // inside ThreadSnoozeService, because the label moves it makes have to
        // be visible to the propagator jobs it queues; retiring a marker moves
        // nothing and queues nothing, so it is one statement here.
        //
        // Deliberately NOT recorded as a Thread state change. The web retires
        // markers the same way -- a direct UPDATE, no change log -- and a
        // phone drawing a page of mail would otherwise push fifty state
        // changes to every other device the user owns, for a column none of
        // them needs told about urgently. The next ordinary Thread/get carries
        // the new value.
        if ([] !== $shown) {
            $this->messageThreadBadgeRepository->markListed(
                array_map(static fn (MessageThread $thread): int => (int) $thread->id, $shown),
                new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            );

            // A DQL UPDATE writes past the unit of work, so every one of these
            // entities is still sitting in the identity map saying listedAt is
            // null. That is not a test artefact: a client catching up sends
            // Thread/set and Thread/get in ONE request -- retire the markers
            // for the page it drew, then read the page back -- and Thread/get
            // resolves through the same EntityManager. Without this it would
            // answer `isNew: true` for the conversations this call had just
            // retired, and the client would send the retirement again on every
            // refresh for as long as the window lasted.
            foreach ($shown as $thread) {
                $this->entityManager->refresh($thread);
            }
        }

        return [
            'accountId' => (string) $accountId,
            'oldState' => $oldState,
            'newState' => $this->stateManager->stateFor($accountId, JmapObjectType::Thread),
            'created' => null,
            'updated' => (object) $updated,
            'destroyed' => [],
            'notCreated' => (object) [],
            'notUpdated' => (object) $notUpdated,
            'notDestroyed' => (object) [],
        ];
    }

    /**
     * @param mixed $patch the JMAP patch object for one thread
     *
     * @return bool whether this thread's New marker should be retired
     *
     * @throws MethodException when the patch names an unsettable property
     */
    private function applyPatch(MessageThread $thread, mixed $patch, User $user, int $accountId, MailboxRights $rights): bool
    {
        if (false === is_array($patch)) {
            throw new MethodException('invalidPatch', 'Each update must be an object.');
        }

        foreach (array_keys($patch) as $property) {
            if (false === in_array($property, ['snoozedUntil', 'isNew', 'moveTo', 'inboxTab', 'assigneeId', 'presence'], true)) {
                throw new MethodException(
                    'invalidProperties',
                    sprintf('"%s" is not a settable Thread property.', (string) $property),
                );
            }

            // A shared mailbox's rights (#1068, #1070): retiring the New
            // marker and saying one is on the conversation need reading,
            // giving it to somebody needs a send right, as on the web, and
            // the rest is organizing.
            $allowed = match ($property) {
                'isNew', 'presence' => $rights->mayRead(),
                'assigneeId'        => $rights->maySend(),
                default             => $rights->mayOrganize(),
            };

            if (false === $allowed) {
                throw new MethodException('forbidden', 'Your access to this shared mailbox does not allow this.');
            }
        }

        if (true === array_key_exists('assigneeId', $patch)) {
            $this->assign($thread, $patch['assigneeId'], $user, $accountId);
        }

        if (true === array_key_exists('presence', $patch)) {
            $this->beat($thread, $patch['presence'], $user);
        }

        $shown = false;

        if (true === array_key_exists('isNew', $patch)) {
            $this->assertRetirable($patch['isNew']);

            // Claimed even when the marker has already been retired. The
            // UPDATE's own guard is what makes a repeat a no-op, and deciding
            // here from an entity this request loaded would be reading a value
            // another client may have changed since.
            $shown = true;
        }

        // Before the snooze, where a patch carries both: snoozing takes the
        // conversation out of the Inbox, and a move planned after it would be
        // leaving a list the thread had already left.
        if (true === array_key_exists('moveTo', $patch)) {
            $this->move($thread, $patch['moveTo'], $user, $accountId);
        }

        if (true === array_key_exists('inboxTab', $patch)) {
            $this->fileInTab($thread, $patch['inboxTab'], $user);
        }

        if (false === array_key_exists('snoozedUntil', $patch)) {
            // An empty patch is a no-op rather than an error: it changes
            // nothing, and refusing it would make a client's "apply whatever
            // changed" loop fail on the case where nothing did.
            return $shown;
        }

        $until = $this->snoozeDate($patch['snoozedUntil']);

        // Not a field assignment: snoozing moves the conversation out of the
        // Inbox and clearing brings it back, both propagated outward. Writing
        // the column directly would leave a thread marked snoozed and still
        // sitting in the inbox.
        if (null === $until) {
            $this->snoozeService->wake($thread);
        } else {
            $this->snoozeService->snooze($thread, $until);
        }

        return $shown;
    }

    /**
     * `assigneeId` — the web's "Assign to" (#1051, #1070): a user id from the
     * session's shared-mailbox `people` who may be assigned, or null for
     * nobody. Only on a shared mailbox; logged in its activity.
     */
    private function assign(MessageThread $thread, mixed $assigneeId, User $user, int $accountId): void
    {
        $account = $thread->account;

        if (null === $account || null === $this->access || false === $this->access->isSharedFor($user, $account)) {
            throw new MethodException('invalidProperties', 'Only a shared mailbox\'s conversations are assigned.');
        }

        $assignee = null;

        if (null !== $assigneeId) {
            $found    = is_string($assigneeId) && ctype_digit($assigneeId) ? $this->users?->find((int) $assigneeId) : null;
            $assignee = $found instanceof User && null === $found->deletedAt && $this->access->mayBeAssigned($found, $account) ? $found : null;

            if (null === $assignee) {
                throw new MethodException('invalidProperties', 'Only somebody who may send from the mailbox can be given it.');
            }
        }

        $previous = $thread->assignee;

        if ($previous?->id === $assignee?->id) {
            return;
        }

        $thread->assignee = $assignee;
        $this->activity?->assignment($thread, $assignee, $previous);
        $this->entityManager->flush();
        $this->stateManager->recordThreadsTouched($accountId, [(int) $thread->id]);
    }

    /**
     * `presence` — the beat of an open conversation (#1052, #1070):
     * "reading" or "replying" every ConversationPresence::BEAT seconds while
     * it is open, null when the app leaves it. Recorded only on a shared
     * mailbox; elsewhere there is nobody to tell, and it is accepted as is.
     */
    private function beat(MessageThread $thread, mixed $state, User $user): void
    {
        $presence = null === $state ? null : (is_string($state) ? PresenceState::tryFrom($state) : null);

        if (null !== $state && null === $presence) {
            throw new MethodException('invalidProperties', '"presence" must be "reading", "replying" or null.');
        }

        $account = $thread->account;

        if (null === $account || null === $this->presence || null === $this->access || false === $this->access->isSharedFor($user, $account)) {
            return;
        }

        if (null === $presence) {
            $this->presence->leave($user, $thread);
        } else {
            $this->presence->beat($user, $thread, $presence);
        }
    }

    /**
     * `inboxTab: "<key>"` — the web's drop onto a tab. Pins the conversation
     * there, as the drop does, and records the Thread change itself.
     *
     * @throws MethodException when the key names no tab this reader has
     */
    private function fileInTab(MessageThread $thread, mixed $key, User $user): void
    {
        $tab = is_string($key) ? $this->inboxTabs->resolve($user, $key) : null;

        // An organisation mailbox's conversation goes into the mailbox's tab
        // of that name, its holder's (#1096); anybody else's into the
        // reader's own, never into a shared mailbox's tab.
        $holder = true === $thread->account?->isOrganisation ? $thread->account->usr : null;

        if (null !== $tab) {
            $tab = null !== $holder ? $this->inboxTabs->counterpart($holder, $tab) : ($tab->shared ? null : $tab);
        }

        if (null === $tab) {
            throw new MethodException(
                'invalidProperties',
                sprintf('"%s" is not one of your inbox tabs. InboxTab/get lists them.', is_string($key) ? $key : get_debug_type($key)),
            );
        }

        $target = true === $tab->isCustom()
            ? $this->inboxCategories->find((int) $tab->categoryId)
            : $tab->builtIn;

        // resolve() checked ownership; a category deleted between the two
        // reads is the only way to land here.
        if (null === $target) {
            throw new MethodException('invalidProperties', 'That tab no longer exists.');
        }

        $this->status->setCategory($thread, $target);
    }

    /**
     * `moveTo: { mailboxId, fromMailboxId }` — the web's "Move to".
     *
     * `mailboxId` is where the conversation goes. `fromMailboxId` is the list
     * the user was looking at, or null or absent for a list with no mailbox of
     * its own — a search, Starred, a category tab that is not the Inbox's own
     * binding. **The client names the view; what that takes off is decided
     * here**, by MoveToService::plan(), for the reason LabelMove gives: a
     * client-supplied "remove these" would be a way of stripping any label off
     * any conversation through a property whose name says "move".
     *
     * Both are Mailbox ids, which is to say binding ids in this account, like
     * every other mailbox id on this API. A `fromMailboxId` that resolves to
     * nothing is refused rather than read as "no view": the two differ in
     * whether the Inbox comes off, and a client that sent a stale id would have
     * mail archived that it meant to swap one label on.
     *
     * Nothing is flushed or recorded here. MoveToService runs the move in a
     * transaction and ThreadStatusUpdater, underneath it, records the Email and
     * Thread state changes and queues the provider jobs — the same path the
     * browser's button takes, which is the whole point of routing through it.
     *
     * @throws MethodException when the instruction is malformed or names a
     *                         mailbox mail cannot be moved to
     */
    private function move(MessageThread $thread, mixed $instruction, User $user, int $accountId): void
    {
        if (false === is_array($instruction) || false === array_key_exists('mailboxId', $instruction)) {
            throw new MethodException(
                'invalidProperties',
                '"moveTo" must be an object with a "mailboxId", and optionally a "fromMailboxId".',
            );
        }

        foreach (array_keys($instruction) as $key) {
            if (false === in_array($key, ['mailboxId', 'fromMailboxId'], true)) {
                throw new MethodException(
                    'invalidProperties',
                    sprintf('"%s" is not part of a "moveTo".', (string) $key),
                );
            }
        }

        $target = $this->mailboxLabel($instruction['mailboxId'], $accountId, 'mailboxId');

        // Sent, Drafts and the rest say how a message came to exist. The
        // picker never offers them; this is the same list for a caller that is
        // not the picker.
        if (false === $this->moveTo->accepts($target)) {
            throw new MethodException(
                'invalidProperties',
                sprintf('Mail cannot be moved to "%s".', (string) $target->name),
            );
        }

        $from = $instruction['fromMailboxId'] ?? null;
        $view = null === $from ? null : $this->mailboxLabel($from, $accountId, 'fromMailboxId');

        // plan() takes the view the way the browser names it: `label` and an
        // id. It reads the Inbox, the bin and spam off the label's own role and
        // treats every other system label as a list with nothing of its own to
        // take off, so nothing about that rule is repeated here.
        $plan = $this->moveTo->plan(
            $user,
            $target,
            null === $view ? '' : 'label',
            null === $view ? '' : (string) $view->id,
        );

        $this->moveTo->move([$thread], $plan);
    }

    /**
     * The label behind a Mailbox id on this account.
     *
     * @throws MethodException when the id names no mailbox here
     */
    private function mailboxLabel(mixed $mailboxId, int $accountId, string $property): Label
    {
        if (false === is_string($mailboxId) || false === ctype_digit($mailboxId)) {
            throw new MethodException(
                'invalidProperties',
                sprintf('"%s" must be a Mailbox id.', $property),
            );
        }

        $bindings = $this->bindingRepository->findForAccountAndIds($accountId, [(int) $mailboxId]);
        $label = ($bindings[0] ?? null)?->label;

        if (null === $label) {
            throw new MethodException(
                'invalidProperties',
                sprintf('No such Mailbox "%s".', $mailboxId),
            );
        }

        return $label;
    }

    /**
     * `isNew: false` records that this conversation has been put in front of
     * the user.
     *
     * Only false. `true` is refused rather than ignored: the column records
     * WHEN a row was displayed, so un-retiring would mean writing null over a
     * fact, and a client that could do it would be able to keep its own badges
     * alive forever. The asymmetry is the point — the marker is evidence, not
     * a preference.
     *
     * Idempotent, and that matters more here than usual: a list client will
     * send this for every row it draws, including rows it drew a minute ago.
     * markListed()'s own `listedAt IS NULL` guard means a second call changes
     * nothing rather than moving the timestamp forward, so the record keeps
     * saying when the row was FIRST shown.
     *
     * Ownership is not re-checked at the write. Unlike the browser's endpoint —
     * which takes ids straight off a JSON body and therefore needs
     * markListedForUser() — every id here has already been through
     * AccountResolver and findByAccountAndIds, so the account gate was passed
     * before this was reached.
     */
    private function assertRetirable(mixed $value): void
    {
        if (false !== $value) {
            throw new MethodException(
                'invalidProperties',
                '"isNew" can only be set to false, which records that the conversation has been shown.',
            );
        }
    }

    /**
     * Null clears the snooze — the same convention the web UI's endpoint uses.
     *
     * A malformed date is refused rather than coerced. The web endpoint quietly
     * substitutes "in 1 day" on a parse failure, which is defensible for a form
     * post and wrong for an API: a client would be told its write succeeded and
     * find the thread reappearing at a time it never asked for.
     */
    private function snoozeDate(mixed $value): ?\DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        if (false === is_string($value) || '' === trim($value)) {
            throw new MethodException(
                'invalidProperties',
                '"snoozedUntil" must be a UTC date-time string or null.',
            );
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            throw new MethodException(
                'invalidProperties',
                sprintf('"%s" is not a parseable date-time.', $value),
            );
        }
    }
}

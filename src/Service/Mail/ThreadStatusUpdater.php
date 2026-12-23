<?php

declare(strict_types=1);

namespace App\Service\Mail;

use Symfony\Component\Messenger\Stamp\DelayStamp;
use App\Service\Mail\PostIngest\EnrichmentRouter;
use App\Infrastructure\Messaging\Message\ExtractEventsMessage;
use App\Domain\DTO\Mail\RemoteFlagState;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Mail\InboxCategory;
use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendReadReceiptMessage;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Label\LabelChangePropagator;
use App\Service\Label\LabelResolver;
use App\Service\Label\ThreadLabelSynchronizer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What starring, archiving, trashing, labelling and marking-read actually *do*
 * to a set of messages.
 *
 * Each of these is a label mutation first (the database is the source of
 * truth), then propagated to the provider asynchronously by
 * LabelChangePropagator: IMAP as flag/move operations, Gmail as
 * messages.batchModify. Archive is Archive added and Inbox removed; Trash is
 * Trash added and Inbox removed. For plain-IMAP messages the local mailbox
 * pointer is re-pointed optimistically so the sync layer stays coherent.
 *
 * Archive used to be the removal of Inbox alone, on the reasoning that this is
 * what Gmail does. Gmail can afford it because it has All Mail; plMail's
 * Archive screen is a role query, so removing Inbox without adding Archive put
 * the mail nowhere.
 *
 * Every method here ends in a flush, and every one records the change in the
 * JMAP log first. That ordering is the point of the class: a web-UI mutation
 * that skips the log is invisible to connected JMAP clients until something
 * else happens to touch the thread, and the two were previously only kept in
 * step by each controller action remembering to call both.
 *
 * Snoozing is the deliberate exception and lives in ThreadSnoozeService, which
 * has to move the Inbox label off and flush before it can queue its own
 * propagation.
 */
final readonly class ThreadStatusUpdater
{
    /** How long a restored message waits before it is read for events — see restore(). */
    private const int REREAD_DELAY_MS = 5000;

    /**
     * How long a local flag change is allowed to stay unconfirmed before the
     * provider's answer outranks it again.
     *
     * The guard has to expire, or it is the same bug in a smaller box: a job
     * lost for good — a transport wiped, a worker that never returns, an
     * account whose credentials stopped working — would freeze that row's flags
     * against the server permanently.
     *
     * An hour is generous on purpose. Messenger's retry ladder, a NAS asleep
     * until morning, a worker restarted mid-deploy: all minutes, none of them
     * an hour. A change still unconfirmed after one is not in flight, it is
     * lost, and the row should go back to agreeing with the server. The cost of
     * being wrong here is one reverted flag; the cost of no bound at all is a
     * row that never syncs its flags again.
     */
    public const int PENDING_GRACE_MINUTES = 60;

    public function __construct(
        private EntityManagerInterface  $em,
        private LabelRepository         $labels,
        private LabelResolver           $labelResolver,
        private LabelChangePropagator   $propagator,
        private ThreadLabelSynchronizer $threadLabelSynchronizer,
        private StateManager            $stateManager,
        private ReadReceiptPolicy       $readReceipts,
        private MessageBusInterface     $bus,
        private LoggerInterface         $logger,
        private ThreadPinService        $pins,
        private ?MailboxActivityLog     $activity = null,
    ) {
    }

    /**
     * Star or unstar, decided by the first message and applied to all of them.
     *
     * Only the first message's own star columns are written — the thread's star
     * is what the list renders, and a thread is starred as a whole.
     *
     * @param list<Message> $messages
     *
     * @return bool whether the set is starred now
     */
    public function star(array $messages): bool
    {
        $message = $messages[0];
        $starred = null === $message->starredAt;

        if (true === $starred) {
            $message->addFlag(MessageFlag::FLAGGED);
            $message->starredAt = new DateTimeImmutable();
            $message->thread->starredAt = new DateTimeImmutable();
        } else {
            $message->removeFlag(MessageFlag::FLAGGED);
            $message->starredAt = null;
            $message->thread->starredAt = null;
        }

        $this->propagator->star($messages, $starred);
        $this->recordJmapUpdates($messages);
        $this->em->flush();

        return $starred;
    }

    /**
     * Star these emails — on, never off: starThreads() for the email list's
     * selection (#615), a drop on Starred. Each conversation is starred as
     * its emails are, the column the Starred conversation list reads.
     *
     * @param list<Message> $messages
     */
    public function starEmails(array $messages): void
    {
        $now     = new DateTimeImmutable();
        $changed = [];

        foreach ($messages as $message) {
            if (null !== $message->starredAt) {
                continue;
            }

            $message->addFlag(MessageFlag::FLAGGED);
            $message->starredAt = $now;

            if (null !== $message->thread) {
                $message->thread->starredAt ??= $now;
            }

            $changed[] = $message;
        }

        if ([] === $changed) {
            return;
        }

        $this->propagator->star($changed, true);
        $this->recordJmapUpdates($changed);
        $this->em->flush();
    }

    /**
     * Star these conversations — on, never off.
     *
     * star() above is the row's own button, and it toggles, reading the
     * answer off the first message. A drop on Starred is not a toggle: a
     * conversation that is already starred has to stay starred, so the
     * question is asked of each thread — whose starredAt is what the Starred
     * view lists by — and one already starred is left alone.
     *
     * The write itself is star()'s: the first message carries the flag, the
     * thread the timestamp, and the whole conversation goes to the provider.
     *
     * @param list<MessageThread> $threads
     */
    public function starThreads(array $threads): void
    {
        $now      = new DateTimeImmutable();
        $messages = [];

        foreach ($threads as $thread) {
            $threadMessages = array_values($thread->messages->toArray());

            if (null !== $thread->starredAt || [] === $threadMessages) {
                continue;
            }

            $threadMessages[0]->addFlag(MessageFlag::FLAGGED);
            $threadMessages[0]->starredAt = $now;
            $thread->starredAt            = $now;

            array_push($messages, ...$threadMessages);
        }

        if ([] === $messages) {
            return;
        }

        $this->propagator->star($messages, true);
        $this->recordJmapUpdates($messages);
        $this->em->flush();
    }

    /**
     * @param list<Message> $messages
     * @param User|null     $actor    who did it, where nobody is signed in: a worker
     */
    public function archive(array $messages, ?User $actor = null): void
    {
        $account = $this->accountOf($messages[0]);

        $inboxLabel = $this->labels->findOneByRoleForUser(LabelRole::Inbox, $account->usr);

        $archiveLabel   = $this->labelResolver->systemLabel(LabelRole::Archive, $account);
        $archiveMailbox = $archiveLabel->bindingFor($account)?->mailbox;

        // Propagate BEFORE re-pointing mailboxes so the IMAP job captures
        // the correct source folders.
        $this->propagator->archive($this->notAlreadyIn($messages, $archiveMailbox));

        foreach ($messages as $message) {
            // Archiving used to be "remove Inbox" and nothing else, which read
            // as Gmail's rule and was not: Gmail keeps the mail in All Mail,
            // and plMail has no All Mail. What it has is an Archive VIEW, and
            // that view asks findForRole(Archive) — for a label nothing ever
            // attached. So archiving put mail in no list at all: gone from the
            // inbox, absent from Archive, its badge stuck at zero, reachable
            // only through search or through a custom label it happened to
            // carry. This is the line that was missing, and it is the same line
            // trash() has always had.
            $message->addLabel($archiveLabel);

            if (null !== $inboxLabel) {
                $message->removeLabel($inboxLabel);
            }

            // Plain-IMAP: the message physically moves to the Archive folder,
            // and its copy keeps the address it has until the server says
            // where it landed — ApplyImapFlagsHandler moves the location then
            // (#415). Re-pointing it here, with no UID, left a row a purge
            // could not reach and a sweep could not see (#427).
        }

        // Archiving is a move (#654): the pin goes only if its owner said so.
        $this->pins->moved($messages, discarded: false);

        // Shared mailboxes keep a log of who did this (#1010).
        $this->activity?->messages(MailboxActivityAction::Archived, $messages, actor: $actor);

        $this->finish($messages);
    }

    /**
     * Mark mail read because this person is archiving it, if they asked for that
     * (User::$archiveMarksRead), and answer with what was unread until now.
     *
     * Called by the places a person archives from, BEFORE archive(): on plain
     * IMAP the flag is set by folder and UID, and the move takes that address
     * away. Not inside archive(), because an Undo and a move out of the bin go
     * through that as well, and neither is somebody finishing with their mail.
     *
     * No read receipt goes out. A receipt says a person displayed the message,
     * and this is for mail filed without being opened.
     *
     * @param array<Message> $messages
     * @param User           $archiver whose setting counts: who archives, not who
     *                                 the account belongs to
     *
     * @return list<Message> for StatusUndoService::alsoUnread()
     */
    public function readOnArchive(array $messages, User $archiver): array
    {
        if (false === $archiver->archiveMarksRead) {
            return [];
        }

        $byAccount = [];

        foreach ($messages as $message) {
            if (null === $message->seenAt) {
                $byAccount[(int) $message->account->id][] = $message;
            }
        }

        foreach ($byAccount as $unread) {
            $this->markRead($unread, true, receipts: false);
        }

        return array_merge(...array_values($byAccount));
    }

    /**
     * @param list<Message> $messages
     */
    public function trash(array $messages): void
    {
        $account = $this->accountOf($messages[0]);

        $inboxLabel = $this->labels->findOneByRoleForUser(LabelRole::Inbox, $account->usr);
        $trashLabel = $this->labelResolver->systemLabel(LabelRole::Trash, $account);

        $trashMailbox = $trashLabel->bindingFor($account)?->mailbox;

        $this->propagator->trash($this->notAlreadyIn($messages, $trashMailbox));

        foreach ($messages as $message) {
            $message->addLabel($trashLabel);

            if (null !== $inboxLabel) {
                $message->removeLabel($inboxLabel);
            }

            // The copy moves when the server has moved it; see archive().
        }

        // The bin always takes a pin off — see ThreadPinService::moved().
        $this->pins->moved($messages, discarded: true);

        // Shared mailboxes keep a log of who did this (#1010).
        $this->activity?->messages(MailboxActivityAction::Trashed, $messages);

        $this->finish($messages);
    }

    /**
     * Out of the trash or spam and back into the inbox.
     *
     * The counterpart the bin never had. Trash and Spam could be reached and
     * not left: an over-eager delete, or a real mail the filter got wrong,
     * could only be rescued by finding it and attaching Inbox by hand through
     * the label menu — which is not something a person looking at a wrongly
     * binned mail would think to do.
     *
     * All three roles are removed rather than only the one it was found under.
     * A message that carries Trash AND Spam — a spam mail somebody then deleted
     * — would otherwise come back into the inbox still marked as spam and
     * disappear again on the next rule run; and an archived conversation that
     * kept its Archive label would sit in the inbox and the archive at once.
     *
     * @param list<Message> $messages
     */
    public function restore(array $messages): void
    {
        $account = $this->accountOf($messages[0]);

        $inboxLabel = $this->labelResolver->systemLabel(LabelRole::Inbox, $account);
        $trashLabel   = $this->labels->findOneByRoleForUser(LabelRole::Trash, $account->usr);
        $spamLabel    = $this->labels->findOneByRoleForUser(LabelRole::Spam, $account->usr);
        $archiveLabel = $this->labels->findOneByRoleForUser(LabelRole::Archive, $account->usr);

        $inboxMailbox = $inboxLabel->bindingFor($account)?->mailbox;

        // Before the mailbox is re-pointed, so the IMAP job still knows which
        // folder to move the message out of — the same ordering archive() and
        // trash() rely on, and for the same reason.
        $this->propagator->restore($this->notAlreadyIn($messages, $inboxMailbox));

        // Mail in Spam or the bin is not read for calendar events
        // (ExtractEventsHandler), so a message coming back out has never been
        // read for them — and an invitation the provider misfiled would stay
        // invisible to the calendar for good. Collected before the labels
        // move, which is the only moment "was it in there?" can be asked.
        $unread = [];

        foreach ($messages as $message) {
            if (null !== $message->id && (true === $message->labels->contains($spamLabel) || true === $message->labels->contains($trashLabel))) {
                $unread[] = (int) $message->id;
            }
        }

        if ([] !== $unread) {
            // Held back a few seconds: the caller has not flushed yet, and a
            // worker that got there first would still find the message in
            // Spam and skip it again.
            $this->bus->dispatch(
                new ExtractEventsMessage($unread),
                [...EnrichmentRouter::live(), new DelayStamp(self::REREAD_DELAY_MS)],
            );
        }

        foreach ($messages as $message) {
            $message->addLabel($inboxLabel);

            foreach ([$trashLabel, $spamLabel, $archiveLabel] as $label) {
                if (null !== $label) {
                    $message->removeLabel($label);
                }
            }

            // The copy moves when the server has moved it; see archive().
        }

        // Back to the inbox is a move too, out of the archive as much as out
        // of the bin — whose pins are already gone.
        $this->pins->moved($messages, discarded: false);

        // Shared mailboxes keep a log of who did this (#1010).
        $this->activity?->messages(MailboxActivityAction::Restored, $messages);

        $this->finish($messages);
    }

    /**
     * Put a set of messages IN a folder, taking them out of the one they are
     * in now.
     *
     * The difference between this and applyLabel(attach: true) is the whole
     * reason it exists. Labelling is additive — a conversation gains "Receipts"
     * and stays in the inbox — and that is the right answer for a menu you tick
     * boxes in. Dragging a row onto a folder is not that gesture: nobody drags
     * something onto a folder and expects to find it in both places, and a drag
     * that quietly left the mail where it was would look like a failed drag.
     *
     * Which labels count as "where it is now" is the only judgement here, and
     * it is deliberately narrow: the four system locations, plus custom labels
     * that are bound to a real folder on this account. A plain tag survives the
     * move, because a tag is not a place — moving a conversation from Inbox to
     * Archive has never stripped "Receipts" off it and this must not either.
     *
     * The three system destinations delegate rather than reimplement. Each
     * carries provider semantics this method has no way to reproduce — Gmail
     * wants a real trash operation, not a label swap, and archive/restore each
     * have a documented history of getting the local half wrong. A fourth
     * arm for Spam would be a "mark as junk" action, which the interface does
     * not otherwise have; it goes through the generic path below, where
     * attaching Spam and detaching Inbox is resolved into a physical move by
     * LabelChangePropagator::resolveDestinationMailbox(), which prefers a
     * system Trash/Spam label over anything else the mail carries.
     *
     * @param list<Message> $messages
     */
    public function move(array $messages, Label $destination, ?Mailbox $from = null): void
    {
        $this->dropSnooze($messages);

        match ($destination->role) {
            LabelRole::Inbox   => $this->restore($messages),
            LabelRole::Archive => $this->archive($messages),
            LabelRole::Trash   => $this->trash($messages),
            default            => $this->moveToFolder($messages, $destination, $from),
        };
    }

    /**
     * Put a conversation in an inbox category and record that a person chose
     * it.
     *
     * The pin is the point. Writing $thread->category alone would hold until
     * the next message in the conversation arrived and MessageThreader adopted
     * ITS derived category — most-recent-wins — at which point the tab strip
     * would quietly undo the move. See MessageThread::$categoryPinnedAt for
     * the two writers that read the flag.
     *
     * Local only, deliberately. Gmail has CATEGORY_* labels of its own and this
     * does not touch them, so a Gmail thread moved here reads as Primary in
     * plMail and stays where it was in Gmail's own web interface. Pushing it
     * would be a second, arguable feature — Gmail's categories are inbox tabs
     * for the Gmail UI, not a property of the mail — and getting it wrong would
     * write to somebody's real mailbox. What matters is that the local choice
     * cannot be overwritten by the sync, and the pin is what guarantees that.
     *
     * @return bool whether anything changed
     */
    public function setCategory(MessageThread $thread, MessageCategory|InboxCategory $category): bool
    {
        // TWO COLUMNS, AND A DROP WRITES THE RIGHT ONE. The reader's own tab is
        // MessageThread::$userCategory and a built-in one is $category, and a
        // conversation is in exactly one tab, so moving between the two kinds has
        // to clear the other: a drop onto Primary from "Shipping" that left
        // $userCategory set would leave it in Shipping, and a drop onto Shipping
        // leaves the built-in column alone because that one is what JMAP serves.
        //
        // "Already there" is therefore a statement about BOTH columns. A
        // conversation whose built-in category matches the drop but which is
        // still in one of the reader's tabs is not already there.
        if ($category instanceof InboxCategory) {
            if ($category === $thread->userCategory && null !== $thread->categoryPinnedAt) {
                return false;
            }

            $thread->userCategory = $category;
        } else {
            if ($category === $thread->category && null === $thread->userCategory && null !== $thread->categoryPinnedAt) {
                return false;
            }

            $thread->category     = $category;
            $thread->userCategory = null;
        }

        $thread->categoryPinnedAt = new DateTimeImmutable();

        // The thread's own row moved between two tabs; no message changed, so
        // there is nothing to tell the Email state about. recordThreadsTouched
        // is what JMAP clients watch for a Thread/changes — see
        // ThreadGetMethod, which already returns `category`.
        $this->stateManager->recordThreadsTouched(
            (int) $thread->account->id,
            [(int) $thread->id],
        );

        $this->em->flush();

        return true;
    }

    /**
     * Attach or detach a custom label across the set.
     *
     * $asCopy is for the user labelling mail ("Label as", a drop on a label):
     * on a plain IMAP account a folder's label then goes on as a copy into
     * that folder, and comes off by deleting that copy (#693). Moves, rules
     * and undo leave it off: they say where mail goes, and a copy beside
     * their move would put the mail in two places.
     *
     * @param list<Message> $messages
     */
    public function applyLabel(array $messages, Label $label, bool $attach, bool $asCopy = false): void
    {
        if (true === $attach) {
            foreach ($messages as $message) {
                $message->addLabel($label);
            }

            $this->propagator->attachLabel($messages, $label, copyIntoFolder: $asCopy);
        } else {
            foreach ($messages as $message) {
                $message->removeLabel($label);
            }

            // Handles the IMAP location-label replacement (physical move)
            // internally; must run before flush.
            $this->propagator->detachLabel($messages, $label, deleteCopy: $asCopy);
        }

        // Shared mailboxes keep a log of who did this (#1010).
        $this->activity?->messages(true === $attach ? MailboxActivityAction::Labelled : MailboxActivityAction::Unlabelled, $messages, $label->fullName);

        $this->finish($messages);
    }

    /**
     * Labels the server put on or took off, already changed on the rows: the
     * threads catch up and JMAP hears of it, and nothing goes back out — the
     * server is where the change came from (#221 step 2, keywords read back).
     *
     * @param list<Message> $messages
     */
    public function labelsChangedOnServer(array $messages): void
    {
        if ([] === $messages) {
            return;
        }

        $this->finish($messages);
    }

    /**
     * Make each message carry exactly the labels it is given, in the database
     * and nowhere else.
     *
     * The last step of an undo, and only that — see StatusUndoService, its one
     * caller. By the time this runs the provider has been told everything it
     * needs to hear, through restore(), archive(), move() and applyLabel()
     * above: where the mail lives, and which of the user's labels it wears.
     * What is left over is plMail's own bookkeeping. Undoing an archive goes
     * through restore(), which also takes Archive off — right for a
     * conversation coming back to the inbox, and one label short for a message
     * that carried Archive before the action being undone ever touched it.
     *
     * Deliberately not propagated. Pushing the difference would mean a second
     * move for a message the calls above have already put where it belongs,
     * and the labels this adjusts are ones no provider keeps: Archive on
     * Gmail is the absence of INBOX, and Snoozed exists only here.
     *
     * @param list<Message>           $messages
     * @param array<int, list<Label>> $labelsByMessage keyed by message id; a
     *                                message missing from it is left alone
     */
    public function resetLabels(array $messages, array $labelsByMessage): void
    {
        foreach ($messages as $message) {
            $wanted = $labelsByMessage[(int) $message->id] ?? null;

            if (null === $wanted) {
                continue;
            }

            foreach ($message->labels->toArray() as $label) {
                if (false === in_array($label, $wanted, true)) {
                    $message->removeLabel($label);
                }
            }

            foreach ($wanted as $label) {
                $message->addLabel($label);
            }
        }

        $this->finish($messages);
    }

    /**
     * @param list<Message> $messages
     * @param bool          $receipts whether a first read may send a read
     *                                receipt; see readOnArchive() for the one
     *                                caller that says no
     */
    public function markRead(array $messages, bool $read, bool $receipts = true): void
    {
        // Collected before the loop writes seenAt, because "was unread until
        // just now" is the whole condition a receipt fires on and one line
        // later it is unrecoverable.
        $firstReads = [];

        // Only the messages this call actually changes. Opening a conversation
        // marks it read every time, and most conversations a person opens are
        // ones they have read before — so most calls here change nothing. They
        // used to be written anyway: seenAt was replaced with the time of the
        // latest look, the provider was told to mark read what it already had
        // as read, and a JMAP change was recorded for every message, which
        // woke every phone and every open tab to re-read numbers that could
        // not have moved.
        $changed = [];

        foreach ($messages as $message) {
            if (true === $read) {
                if (null !== $message->seenAt && true === $message->hasFlag(MessageFlag::SEEN)) {
                    continue;
                }

                if (null === $message->seenAt) {
                    $firstReads[] = $message;
                }

                $message->addFlag(MessageFlag::SEEN);
                // The first time it was seen, kept: a message read on Monday
                // and looked at again on Friday was read on Monday.
                $message->seenAt ??= new DateTimeImmutable();
                $changed[]         = $message;

                continue;
            }

            if (null === $message->seenAt && false === $message->hasFlag(MessageFlag::SEEN)) {
                continue;
            }

            $message->removeFlag(MessageFlag::SEEN);
            $message->seenAt = null;
            $changed[]       = $message;
        }

        // Per thread, counted from that thread's own messages.
        //
        // `$messages[0]->thread->unreadCount = $unread` was right while every
        // caller named one conversation: the total of the set WAS the total of
        // the thread. A bulk action passes several threads at once, and that
        // line then wrote the whole selection's count onto the first thread and
        // left the others untouched — so four conversations were marked read in
        // the database and three rows went on rendering as unread, because
        // `data-unread` reads the thread's counter rather than its messages.
        //
        // Counted over ALL of the thread's messages, not only the ones passed
        // in. Counting the set was the same mistake one level down: a single
        // message marked unread from the thread view, or over JMAP by a phone,
        // set its conversation's counter to 1 or 0 whatever the other messages
        // in it said.
        $threads = [];

        foreach ($messages as $message) {
            $thread = $message->thread;

            if (null !== $thread) {
                $threads[spl_object_id($thread)] = $thread;
            }
        }

        // A counter that disagrees with its messages is put right even when no
        // message changed, and that counts as a change: the list and the
        // badges are drawn from the counter.
        $counterMoved = false;

        foreach ($threads as $thread) {
            $threadUnread = MessageThread::unreadAmong($thread->messages);

            if ($thread->unreadCount !== $threadUnread) {
                $thread->unreadCount = $threadUnread;
                $counterMoved        = true;
            }
        }

        if ([] === $changed && false === $counterMoved) {
            return;
        }

        if ([] !== $changed) {
            $this->propagator->markRead($changed, $read);
        }

        $this->recordJmapUpdates([] !== $changed ? $changed : $messages);
        $this->em->flush();

        // After the flush: the handler re-reads these rows from the database,
        // and with an in-memory or same-process transport it can run before
        // this method returns.
        if (true === $receipts) {
            $this->queueReadReceipts($firstReads);
        }
    }

    /**
     * Queue an automatic read receipt for each message that just became read
     * for the first time.
     *
     * THIS METHOD IS THE ONE THAT MUST NOT BE MOVED. It hangs off markRead(),
     * which is the user-initiated path and nothing else: the thread view's
     * auto-mark on open, the row's mark-read button, the toolbar's bulk
     * action, and a JMAP client setting $seen, which is the app on a phone
     * doing the same three things. Its inbound twin — applyRemoteFlags(),
     * thirty lines down — takes the provider's word for a flag and
     * deliberately does not call this, so a sync that discovers a message was
     * already \Seen on another device sends nothing. That distinction is the
     * entire correctness question in read receipts: a receipt claims a
     * person displayed the message, and a sync pass learning about a read
     * that happened elsewhere, possibly weeks ago, cannot make that claim.
     * Two other writers of seenAt exist and are likewise silent — the rule
     * engine's markRead action, which is software filing mail rather than a
     * person reading it, and ThreadSnoozeService, which only ever un-reads.
     *
     * Only genuine transitions, so re-marking an already-read message read —
     * which the bulk toolbar does routinely over a mixed selection — cannot
     * re-fire a receipt that has already gone.
     *
     * Never blocking and never fatal. The queue takes ids and the policy is
     * re-run in the handler, so an unreachable relay costs a receipt and not
     * the read; dispatch itself is guarded for the same reason, because a
     * transport that is down must not turn opening a message into an error.
     *
     * @param list<Message> $messages
     */
    private function queueReadReceipts(array $messages): void
    {
        foreach ($messages as $message) {
            if (false === $message->wantsReadReceipt()) {
                continue;
            }

            // Cheap pre-check so the common case — a mailbox on the default
            // "never" — does not queue a job per message read just to have the
            // handler decide against it. The handler re-runs the full policy
            // regardless; this is an optimisation, not the guard.
            if (false === $this->readReceipts->decide($message)->isAutomatic()) {
                continue;
            }

            $id = $message->id;

            if (null === $id) {
                continue;
            }

            try {
                $this->bus->dispatch(new SendReadReceiptMessage((int) $id));
            } catch (\Throwable $e) {
                $this->logger->error('ThreadStatusUpdater: could not queue read receipt', [
                    'messageId' => $id,
                    'error'     => $e->getMessage(),
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Take the provider's word for a set of messages' flags.
     *
     * The inbound twin of markRead() and star(), and deliberately in the same
     * class: what \Seen and \Flagged *mean* locally — a seenAt, a starredAt, a
     * thread star, a thread unread count, a row in the JMAP change log — is one
     * answer, and having the inbound direction reimplement it somewhere else is
     * how the two drift until a message is read in one client and unread in the
     * other's badge.
     *
     * The one thing it does not do is call the propagator, and that is the
     * whole difference. These changes came *from* the server, so sending them
     * back is at best a wasted round trip and at worst the echo that makes the
     * two directions argue.
     *
     * ## The echo guard lives here
     *
     * The user marks a message read. The row changes first, because the
     * database is the source of truth, and an outbound job is queued. Until
     * that job lands, the provider's honest answer is still the *old* one — and
     * believing it would revert the user, which the propagator would see as a
     * fresh local change and queue a job for, which the next pass would revert
     * again. A flap, from two directions each correctly reporting what it sees.
     *
     * Note what does not fix it: comparing timestamps. The local write happens
     * *before* the read — that is the shape of the race — so it is the older of
     * the two, and last-write-wins picks the server every time. What the local
     * change actually is, is unconfirmed, so that is what Message::$flagsTouchedAt
     * records: set where the outbound job is queued, cleared where the provider
     * accepts it. A row carrying one is left alone entirely, rather than merged,
     * because a message whose \Seen is in flight may have had its \Flagged
     * changed remotely meanwhile and a flag list cannot tell the two apart.
     *
     * The guard is checked here rather than in each provider's reconciler on
     * purpose: it is one rule, it applies to IMAP, Gmail and Graph alike, and a
     * guard that every caller has to remember is one a future caller will
     * forget.
     *
     * Counters are recounted from the thread's own messages rather than
     * adjusted, because a flag pass can change several messages of one thread
     * at once and in both directions. markRead() counts the same way, for the
     * same reason: a single message of a longer conversation is a selection
     * too.
     *
     * @param list<RemoteFlagState> $states
     * @param DateTimeImmutable|null $readAt  when the provider was asked. The
     *        echo guard is measured from here rather than from now, because a
     *        pass that took a minute to walk a large folder should judge its
     *        rows against the moment it asked, not the moment it got here.
     *
     * @return int how many rows actually changed
     */
    public function applyRemoteFlags(array $states, ?DateTimeImmutable $readAt = null): int
    {
        $readAt  = $readAt ?? new DateTimeImmutable();
        $cutoff  = $readAt->modify('-' . self::PENDING_GRACE_MINUTES . ' minutes');
        $changed = [];
        $threads = [];
        $expired = false;

        foreach ($states as $state) {
            $message = $state->message;

            $pending = $message->flagsTouchedAt;

            if (null !== $pending && $pending > $cutoff) {
                // A local flag change the provider has not confirmed. Its
                // answer is stale by construction — it predates the change —
                // and applying it would revert the user and start a flap. See
                // the method docblock.
                continue;
            }

            if (null !== $pending) {
                // The guard expired. Whatever was carrying that change is not
                // coming back, and leaving the mark would make this row skip
                // inbound flag sync for the rest of its life.
                $message->flagsTouchedAt = null;
                $expired                 = true;
            }

            $wasSeen    = null !== $message->seenAt;
            $wasFlagged = null !== $message->starredAt;

            $storedFlags = $state->storedFlags();

            // Stored lists are already in MessageFlag::canonicalList() form,
            // and storedFlags() puts the server's in it.
            if (
                $wasSeen === $state->seen
                && $wasFlagged === $state->flagged
                && $message->flags === $storedFlags
            ) {
                continue;
            }

            // The mirror first, so \Answered and \Draft — which the model
            // carries here and nowhere else — survive the refresh alongside the
            // two that have columns.
            $message->flags = $storedFlags;

            if ($wasSeen !== $state->seen) {
                // Now, not the server's idea of when: IMAP does not record when
                // a flag was set, so the only honest timestamp is the one at
                // which plMail learned of it. Null when unread, which is what
                // every unread query in the codebase asks about.
                $message->seenAt = true === $state->seen ? new DateTimeImmutable() : null;
            }

            if ($wasFlagged !== $state->flagged) {
                $message->starredAt = true === $state->flagged ? new DateTimeImmutable() : null;

                $thread = $message->thread;

                if (null !== $thread) {
                    // A thread is starred as a whole — the same rule star()
                    // works to, from the other direction.
                    $thread->starredAt = $message->starredAt;
                }
            }

            $changed[] = $message;

            $thread = $message->thread;

            if (null !== $thread) {
                $threads[(int) $thread->id] = $thread;
            }
        }

        if ([] === $changed) {
            if (true === $expired) {
                // Nothing to apply — the server agreed with the row all along —
                // but an expired guard mark was dropped and that has to reach
                // the database, or the next pass expires it again forever.
                $this->em->flush();
            }

            return 0;
        }

        foreach ($threads as $thread) {
            $thread->unreadCount = MessageThread::unreadAmong($thread->messages);
        }

        $this->recordJmapUpdates($changed);
        $this->em->flush();

        return count($changed);
    }

    /**
     * Which account a message belongs to.
     *
     * Gmail-API messages have no mailbox — the thread carries the account.
     */
    public function accountOf(Message $message): Account
    {
        $mailbox = $message->mailbox;

        if (null !== $mailbox) {
            return $mailbox->account;
        }

        return $message->thread->account;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * The generic half of move(): into a folder that is not one of the three
     * system destinations with methods of their own.
     *
     * ORDERING IS THE WHOLE OF THIS METHOD
     * ────────────────────────────────────
     * The destination is attached, and its arrival propagated, BEFORE anything
     * is detached. LabelChangePropagator::detachLabel() decides where a plain
     * IMAP message physically goes by looking at the labels the message still
     * carries after the detach — so detaching first would ask it to choose a
     * destination from a set the destination is not in yet, and the mail would
     * be moved to whatever else happened to be attached, or archived as a
     * fallback when nothing was. Attach first and the answer is the folder the
     * person dropped it on.
     *
     * The detaches then run one label at a time rather than as a set, because
     * that is the only granularity the propagator offers and each one has to be
     * followed by its own provider dispatch. In the overwhelmingly common case
     * there is exactly one: mail lives in one place.
     *
     * @param list<Message> $messages
     */
    private function moveToFolder(array $messages, Label $destination, ?Mailbox $from = null): void
    {
        $sources = [];

        foreach ($messages as $message) {
            // From a folder the message has a copy in, only that folder's
            // label comes off: the copy there is the one that moves (#221
            // step 3), and a copy in Archive or All Mail stays where it is.
            $viewedHere = null !== $from && true === self::hasCopyIn($message, $from);

            foreach ($this->locationLabelsOf($message) as $label) {
                if ($label === $destination) {
                    // Already here. Detaching and re-attaching the same label
                    // would be a physical move to the folder the mail is in,
                    // which some servers answer by giving it a new UID and
                    // others by refusing outright.
                    continue;
                }

                if (true === $viewedHere && $label !== $from->label) {
                    continue;
                }

                $sources[spl_object_id($label)] ??= ['label' => $label, 'messages' => []];
                $sources[spl_object_id($label)]['messages'][] = $message;
            }

            $message->addLabel($destination);
        }

        $this->propagator->attachLabel($messages, $destination);

        // The move itself, said as one. The detach below takes the old
        // folder's label off on every provider and moves nothing more.
        $this->propagator->moveCopies($messages, $destination, $from);

        foreach ($sources as $source) {
            foreach ($source['messages'] as $message) {
                $message->removeLabel($source['label']);
            }

            $this->propagator->detachLabel($source['messages'], $source['label'], moveOnImap: false);
        }

        // Spam is the one discarding destination that comes through here;
        // Trash has its own arm in move(). Anywhere else is a plain move.
        $this->pins->moved(
            $messages,
            discarded: LabelRole::Spam === $destination->role || LabelRole::Trash === $destination->role,
        );

        // Shared mailboxes keep a log of who did this (#1010).
        $this->activity?->messages(MailboxActivityAction::Moved, $messages, $destination->fullName);

        $this->finish($messages);
    }

    private static function hasCopyIn(Message $message, Mailbox $folder): bool
    {
        foreach ($message->locations as $location) {
            if ($location->mailbox === $folder) {
                return true;
            }
        }

        return false;
    }

    /**
     * The labels on a message that say WHERE IT IS, as opposed to what it is
     * about.
     *
     * A system label with a folder behind it is a location by definition —
     * those are the app's own folders, and LabelRole::hasProviderFolder() is
     * the existing spelling of "the server has one of these too". A custom
     * label is one only when it is bound to a real folder on this account,
     * which is what LabelBinding::$mailbox and $graphFolderId record: a label
     * that exists as a folder is somewhere mail can be, and a label that is only
     * a row in our database is a tag the mail wears wherever it lives.
     *
     * Getting this wrong in the generous direction — treating every label as a
     * location — would make a move strip every tag off the conversation, and
     * the tags are the part nobody could get back.
     *
     * Snoozed falls out of this for free, and must: it is the one role with no
     * folder anywhere, so detaching it as though it were a source location
     * would ask the propagator to move mail out of a place that does not exist.
     * The snooze itself is dropped in move(), where the column can be cleared
     * alongside it.
     *
     * @return list<Label>
     */
    private function locationLabelsOf(Message $message): array
    {
        $account   = $this->accountOf($message);
        $locations = [];

        foreach ($message->labels as $label) {
            $role = $label->role;

            if (null !== $role) {
                if (true === $role->hasProviderFolder()) {
                    $locations[] = $label;
                }

                continue;
            }

            $binding = $label->bindingFor($account);

            if (null !== $binding?->mailbox || null !== $binding?->graphFolderId) {
                $locations[] = $label;
            }
        }

        return $locations;
    }

    /**
     * The messages a move into $mailbox has to send to the server: all of them
     * but the ones already in it.
     *
     * A conversation spans folders — a reply arrives in the Inbox while the
     * rest of the thread sits in the bin — so trashing, archiving or restoring
     * the whole thread reaches messages that are already where it is going.
     * Queueing those as well asked the server to move a message into its own
     * folder, which IMAP refuses (#269, see ApplyImapFlagsHandler::processMailbox()).
     * Their labels change all the same; only the move is left out.
     *
     * @param list<Message> $messages
     *
     * @return list<Message>
     */
    private function notAlreadyIn(array $messages, ?Mailbox $mailbox): array
    {
        if (null === $mailbox) {
            return $messages;
        }

        return array_values(array_filter(
            $messages,
            static fn (Message $message): bool => null === $message->imapUid || $message->mailbox !== $mailbox,
        ));
    }

    /**
     * Filing a conversation ends the wait it was put on.
     *
     * A snoozed thread is out of the inbox with a time on it, and the sweep
     * puts it back when that time comes. Moving one somewhere without saying
     * anything about the snooze produces the worst kind of failure this feature
     * could have: the drag works, the row lands in the folder, and then hours
     * later the sweep pulls the whole conversation back into the inbox and
     * marks it unread — an action with no visible cause, arriving long after
     * the one that provoked it.
     *
     * So the move supersedes the snooze. Not through ThreadSnoozeService::wake(),
     * which is a different statement: waking means "the wait is over, here it is
     * again", and it says so by putting the thread back in the inbox and marking
     * every message unread. Neither is wanted by somebody who has just decided
     * where this conversation goes.
     *
     * Only move() calls this. archive()/trash()/restore() have the same latent
     * problem when reached from their own buttons, and that is a separate
     * report with its own history; fixing it here would change what three
     * long-standing actions do on the way past.
     *
     * @param list<Message> $messages
     */
    private function dropSnooze(array $messages): void
    {
        // Which threads were snoozed is read BEFORE anything is cleared, and
        // that ordering is load-bearing: a thread's messages arrive here one
        // after another, so clearing snoozedUntil on the first one would make
        // the second look un-snoozed and leave it holding the Snoozed label
        // the first one shed. Half a thread in a place that no longer exists.
        $snoozed = [];
        $alone   = [];

        foreach ($messages as $message) {
            $thread = $message->thread;

            if (null !== $thread && null !== $thread->snoozedUntil) {
                $snoozed[spl_object_id($thread)] = $thread;
            }

            // An email snoozed on its own (#615) is moved out of its snooze
            // the same way, and only that email.
            if (null !== $message->snoozedUntil) {
                $alone[spl_object_id($message)] = $message;
            }
        }

        if ([] === $snoozed && [] === $alone) {
            return;
        }

        $snoozedLabel = $this->labels->findOneByRoleForUser(
            LabelRole::Snoozed,
            $this->accountOf($messages[0])->usr,
        );

        foreach ($snoozed as $thread) {
            $thread->snoozedUntil = null;
        }

        foreach ($alone as $message) {
            $message->snoozedUntil = null;
        }

        if (null === $snoozedLabel) {
            return;
        }

        foreach ($messages as $message) {
            $thread = $message->thread;

            if ((null !== $thread && true === isset($snoozed[spl_object_id($thread)])) || true === isset($alone[spl_object_id($message)])) {
                $message->removeLabel($snoozedLabel);
            }
        }
    }

    /**
     * The tail every label mutation shares: re-derive the thread's labels from
     * its messages, log the change, commit.
     *
     * @param list<Message> $messages
     */
    private function finish(array $messages): void
    {
        // Every distinct thread, not just the first one's.
        //
        // Each of these methods used to be reached from a route naming ONE
        // conversation, so `$messages[0]->thread` was the whole set and saying
        // so was honest. A bulk action passes messages from many threads at
        // once, and a thread whose labels are not resynced keeps the Inbox
        // label its messages no longer have — so the list goes on showing a
        // conversation that has been archived. It answers 200, reports the
        // right count, and changes nothing on screen, which is the most
        // expensive kind of correct.
        $threads = [];

        foreach ($messages as $message) {
            $thread = $message->thread;

            if (null !== $thread) {
                $threads[spl_object_id($thread)] = $thread;
            }
        }

        foreach ($threads as $thread) {
            $this->threadLabelSynchronizer->sync($thread);
        }

        $this->recordJmapUpdates($messages);
        $this->em->flush();
    }

    /**
     * Record a web-UI mutation in the JMAP change log so connected JMAP
     * clients see it on their next Email/changes. record() only persists, so
     * these rows commit on the caller's existing flush().
     *
     * @param list<Message> $messages
     */
    private function recordJmapUpdates(array $messages): void
    {
        $threadIdsByAccount = [];

        foreach ($messages as $message) {
            $accountId = (int) $message->account->id;

            $this->stateManager->recordUpdated(
                $accountId,
                JmapObjectType::Email,
                (string) $message->id,
            );

            $thread = $message->thread;

            if (null !== $thread) {
                $threadIdsByAccount[$accountId][] = (int) $thread->id;
            }
        }

        foreach ($threadIdsByAccount as $accountId => $threadIds) {
            $this->stateManager->recordThreadsTouched($accountId, $threadIds);
        }
    }
}

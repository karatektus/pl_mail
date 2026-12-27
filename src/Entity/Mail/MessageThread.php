<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Entity\Label\Label;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SortDirection;

// One thread per provider conversation per account: Gmail's threadId and Graph's
// conversationId already express the grouping those backends show their own users,
// so the key is what we match on first and the constraint is what stops a
// concurrent batch from creating a second thread for the same conversation.
#[ORM\UniqueConstraint(name: 'uniq_message_thread_provider_key_account', columns: ['provider_thread_key', 'account_id'])]
// Serves the subject fallback lookup, which is always account-scoped.
#[ORM\Index(name: 'idx_message_thread_account_normalized_subject', columns: ['account_id', 'normalized_subject'])]
// Partial for the reason Message's idx_message_rule_category is, and declared so
// the mapping and the migration agree.
#[ORM\Index(name: 'idx_message_thread_user_category', columns: ['user_category_id'], options: ['where' => '(user_category_id IS NOT NULL)'])]
#[ORM\Index(name: 'idx_message_thread_account_starred', columns: ['account_id'], options: ['where' => "(starred_at IS NOT NULL)"])]
#[ORM\Index(name: 'idx_message_thread_account_unread', columns: ['account_id'], options: ['where' => "(unread_count > 0)"])]
// Partial, like the snooze index beside it: the pin count asks only for the
// few pinned rows of one account, and the expiry sweep only for those with an
// end. A full index would be one entry per conversation to answer about twenty.
#[ORM\Index(name: 'idx_message_thread_account_pinned', columns: ['account_id'], options: ['where' => "(pinned_at IS NOT NULL)"])]
#[ORM\Index(name: 'idx_message_thread_snoozed_until', columns: ['snoozed_until'], options: ['where' => "(snoozed_until IS NOT NULL)"])]
// Descending in the migration; the comparator doesn't see column order direction.
#[ORM\Index(name: 'idx_message_thread_account_last_message', columns: ['account_id', 'last_message_at', 'id'])]
#[ORM\Index(name: 'idx_message_thread_assignee', columns: ['assignee_id'], options: ['where' => '(assignee_id IS NOT NULL)'])]
#[ORM\Entity(repositoryClass: MessageThreadRepository::class)]
class MessageThread
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'messageThreads')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public ?Account $account = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $subject = null;

    /**
     * When the conversation last saw activity — see lastActivityAmong().
     *
     * This, $messageCount, $unreadCount, $attachmentCount and the labels are
     * the database's: triggers recompute them from the messages whenever one
     * arrives, leaves, moves or changes what it adds, with the conversation
     * locked so two writers take turns (Version20261227120000, #1309). PHP
     * still sets them, so a request shows the change it just made, but a value
     * it writes is recomputed: written from the messages it had loaded, two
     * requests at once used to leave whichever committed last, such as a
     * conversation marked read while a reply arrived.
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $lastMessageAt = null;

    /** Kept by the database; see $lastMessageAt. */
    #[ORM\Column]
    public ?int $messageCount = 0;

    /**
     * Unread messages, as the conversation is shown — see unreadAmong() for
     * which of them count. Kept by the database; see $lastMessageAt.
     */
    #[ORM\Column]
    public ?int $unreadCount = 0;

    /**
     * Whether the conversation is in the bin: it carries Trash and none of its
     * messages is outside Trash (#268). Lists, badges and search leave it out.
     *
     * Postgres writes it and PHP never does, so it is neither inserted nor
     * updated from here: triggers recompute it whenever a Trash label goes on
     * or off a message or the thread, or a message arrives, leaves or moves
     * (Version20261022160000), as part of the conversation's one recompute
     * since Version20261227120000. In memory it can lag behind a change that has
     * not been flushed; the queries that use it read the column (#223).
     */
    #[ORM\Column(insertable: false, updatable: false, options: ['default' => false])]
    public private(set) bool $binned = false;

    #[ORM\Column(nullable: true, enumType: MessageCategory::class)]
    public ?MessageCategory $category = null;

    /**
     * The conversation's tab when it is one the reader made themselves.
     *
     * Beside $category rather than instead of it: that column stays one of the
     * five built-ins, so its enum mapping, every recompute that writes it and
     * the JMAP vocabulary built on it are untouched. The tab a thread is SHOWN
     * in is this when set, else $category.
     *
     * Resolved like $category — most-recent-wins over the thread's messages'
     * Message::$ruleCategory — and pinned by the same $categoryPinnedAt, so a
     * conversation dragged onto one of the reader's own tabs stays there.
     *
     * ON DELETE SET NULL: the thread falls back to its built-in tab when the
     * category is removed. A pin cannot be cleared by a foreign key, nor a
     * built-in category re-resolved; see InboxCategoryManager::remove().
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'user_category_id', nullable: true, onDelete: 'SET NULL')]
    public ?InboxCategory $userCategory = null;

    /**
     * When somebody put this conversation in its category by hand.
     *
     * Null — every row, until a person drags one onto a tab — means the
     * category beside it is derived, and every writer of a category is free to
     * recompute it. Set means the opposite, and the two writers that exist both
     * check: MessageThreader::adoptCategory() leaves a pinned thread where it
     * is when the next message arrives, and the `category` backfill excludes
     * pinned rows from its UPDATE.
     *
     * Without it the choice does not survive the conversation: most-recent-wins
     * would put the next issue of a newsletter back in Promotions and take the
     * whole thread with it, minutes or days after the person moved it, with
     * nothing on screen connecting the two events.
     *
     * A timestamp rather than a boolean, matching listedAt and starredAt above:
     * the code only asks whether it is null, and the value answers "when" for
     * free.
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $categoryPinnedAt = null;

    /**
     * Who is on this conversation in a shared mailbox (#1051): one member who
     * may send from it, chosen by anybody who may. Kept when that person
     * loses access, so the conversation can say it needs somebody else;
     * cleared when they are deleted.
     */
    #[ORM\ManyToOne(targetEntity: \App\Entity\User\User::class)]
    #[ORM\JoinColumn(name: 'assignee_id', nullable: true, onDelete: 'SET NULL')]
    public ?\App\Entity\User\User $assignee = null;

    /**
     * When the received message that placed this conversation in its tab
     * happened — the message $category and $userCategory were taken from.
     *
     * Null while nothing received has placed it: a conversation of your own
     * sent mail and drafts, one held for the assistant, or one too new to have
     * been resolved.
     *
     * A conversation follows its newest RECEIVED message, not its newest
     * message (#405). Your own reply is categorised like anything else, and
     * when it decided, answering the recruiter took the conversation out of the
     * "Bewerbung" tab the recruiter's mail had been filed in — a tab follows
     * what other people send you, not what you send back. lastMessageAt cannot
     * answer "newer than what placed it" once sent mail moves it too, and
     * asking the database instead misses messages of the same batch not yet
     * flushed, so the instant is kept here. See MessageThreader::adoptCategory()
     * and the recompute statements in MessageThreadRepository, which write it
     * by the same rule.
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $categoryDecidedAt = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $starredAt = null;

    /** Kept by the database; see $lastMessageAt. */
    #[ORM\Column]
    public int $attachmentCount = 0;

    /**
     * @var Collection<int, Message>
     */
    #[ORM\OneToMany(targetEntity: Message::class, mappedBy: 'thread')]
    #[ORM\OrderBy(['receivedAt' => SortDirection::Ascending, 'id' => SortDirection::Ascending])]
    public private(set) Collection $messages;

    /**
     * The union of the messages' labels, which the database keeps: a message
     * label going on or off makes the triggers add or remove it here, and a
     * label deleted here that a message still wears is put back. See
     * ThreadLabelSynchronizer for why PHP still writes it.
     *
     * @var Collection<int, Label>
     */
    #[ORM\ManyToMany(targetEntity: Label::class)]
    #[ORM\JoinTable(
        name: 'thread_label',
        joinColumns: [new ORM\JoinColumn(name: 'message_thread_id', referencedColumnName: 'id', onDelete: 'CASCADE')],
        inverseJoinColumns: [new ORM\JoinColumn(name: 'label_id', referencedColumnName: 'id', onDelete: 'CASCADE')],
    )]
    public private(set) Collection $labels;

    #[ORM\Column(enumType: ThreadingMethod::class)]
    public ?ThreadingMethod $threadingMethod = null;

    // TEXT, not VARCHAR: this is derived from `subject`, which is itself TEXT, so
    // any length cap here is a length cap that can reject a legitimate message.
    #[ORM\Column(type: Types::TEXT)]
    public ?string $normalizedSubject = null;

    /**
     * Gmail threadId / Graph conversationId. Null for IMAP, which has no such concept.
     */
    #[ORM\Column(length: 255, nullable: true)]
    public ?string $providerThreadKey = null;

    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $snoozedUntil = null;

    /**
     * When somebody pinned this conversation to the top of its lists (#654).
     *
     * Not to be confused with $categoryPinnedAt above, which records a tab
     * chosen by hand and puts nothing anywhere on screen. This one is the
     * thumbtack: a pinned conversation is listed before every other in each
     * folder or label list it appears in, whatever the sort.
     *
     * plMail's own state, never written to the mail server. IMAP has no
     * standard keyword for it, and Gmail and Outlook have nothing at all, so a
     * pin made here is one the provider never hears of. A timestamp rather
     * than a boolean for the reason starredAt is one.
     *
     * Write it through ThreadPinService, never directly: the service is where
     * the end time, the reminder and the rules about moving live.
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $pinnedAt = null;

    /**
     * When the pin runs out on its own; null for a pin that lasts until it is
     * taken off.
     *
     * Fixed when the pin is made, from the owner's "Pins last" setting at that
     * moment, rather than computed from the setting at read time. Otherwise
     * shortening the setting would unpin conversations somebody pinned under
     * the old one, all at once and without a click. The lists read it too
     * (ListSortOrder::pinnedFirst()), so a pin is gone from the top the
     * moment it ends rather than when the sweep next runs.
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $pinnedUntil = null;

    /**
     * When this thread's row was first PUT IN FRONT OF the user in a list.
     *
     * The "new mail" marker, and deliberately not the same question as unread.
     * Unread asks whether the mail has been opened; this asks whether it has
     * been SHOWN. A conversation you scrolled past in the inbox and never
     * clicked is no longer new — you know it arrived — but it is still unread,
     * and both statements have to be sayable at once. Overloading seenAt or
     * unreadCount would collapse them into one.
     *
     * Null means new. A plain column rather than a per-user join table because
     * a thread hangs off an Account and an Account hangs off exactly one User,
     * so "was it shown" already has one answer per row; a join table would be a
     * second key for a relation that is one-to-one in practice.
     *
     * Written by MailController after the page has rendered — never before, or
     * the badge would retire in the same frame it was meant to appear in. Set
     * eagerly for locally-composed drafts (see MessageThreader::createThread):
     * mail you just wrote yourself has not "arrived".
     */
    #[ORM\Column(nullable: true)]
    public ?\DateTimeImmutable $listedAt = null;

    /**
     * How long mail stays "new" on age alone.
     *
     * A marker you can only clear by looking at every row is not a marker, it
     * is a debt — and mail that arrived yesterday is not news whether or not
     * anyone scrolled past it. So newness has a second, unconditional exit:
     * the window closes on its own.
     *
     * Spelled once, here, beside the column it qualifies. Every place that
     * decides newness — the row badge, the category tabs, the sidebar dots,
     * the counts endpoint and every repository query — goes through
     * newSince()/isNewAt() rather than repeating "24 hours" in SQL.
     */
    public const string NEW_WINDOW = 'PT24H';

    /**
     * The arrival time a thread has to beat to still count as new.
     *
     * A static so the repository can put the same boundary in a WHERE clause
     * that this entity applies in PHP; if the two ever disagreed, a sidebar dot
     * would promise new mail that the list below it declined to badge.
     */
    public static function newSince(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->sub(new \DateInterval(self::NEW_WINDOW));
    }

    /**
     * Is this conversation new AS OF $now — never shown, and recent enough to
     * still be worth announcing?
     *
     * All three parts are required. `listedAt IS NULL` alone was the original
     * rule and is what made the badge a chore; the window alone would re-badge
     * mail the user has already been shown for the rest of the day.
     *
     * And a conversation that has been READ is not new. That was the missing
     * third.
     *
     * Not because `listedAt` is per client — it is not, and that is worth being
     * precise about: it is a column on the conversation, so whichever surface
     * draws the row first speaks for all of them. The app reports a display
     * with `Thread/set { isNew: false }`, the browser POSTs to
     * /mail/threads/listed, and both write here. plMail on a phone and plMail
     * in a browser already agree.
     *
     * The gap is mail read somewhere that is NOT plMail. Gmail's own web
     * interface, a phone's built-in mail app, Thunderbird — any of them can set
     * \Seen, and the next sync brings the message in already read while no
     * plMail surface has ever drawn its row. It then arrives new AND read,
     * which is a row that is at once not-bold and badged "New" and tells the
     * reader nothing they can act on. Reported as "I often see new mail that's
     * already marked as read", and for anyone whose provider has a web client
     * it is the common case rather than an edge one.
     *
     * Reading it IS having seen it, which is the whole thing the marker is
     * trying to say. A conversation where one message was read and another has
     * since arrived still counts, because its unread count is above zero again.
     *
     * A thread with no lastMessageAt cannot be shown to have arrived inside the
     * window, so it is not new. That errs towards silence, which is the right
     * direction for a marker whose whole job is to be believed.
     */
    /**
     * New mail that answers something you sent.
     *
     * An escalation of newness rather than a second kind of it: everything
     * isNewAt() requires still applies — never shown, still unread, inside the
     * window — and this adds one thing on top. A stranger's first mail is news;
     * a reply to a mail you wrote is news you are waiting for, and the two
     * deserve to look different in a list of fifty.
     *
     * "Answers something you sent" is read off the conversation rather than off
     * headers, and that needs no new column: thread labels are the union of
     * their messages' labels, so a conversation carrying the Sent role is one
     * you have sent into. Combined with an unread message having arrived since
     * — which is what makes it new again — that IS a reply.
     *
     * The In-Reply-To chain would be the more literal reading and is worse
     * here. It is absent or wrong often enough that mail clients thread on
     * subject as a fallback (see ThreadingMethod), so a badge keyed to it would
     * be missing precisely on the mail from correspondents whose client is
     * careless — and the thread has already done that reconciliation once.
     */
    public function isAnswerAt(\DateTimeImmutable $now): bool
    {
        if (false === $this->isNewAt($now)) {
            return false;
        }

        foreach ($this->labels as $label) {
            if (LabelRole::Sent === $label->role) {
                return true;
            }
        }

        return false;
    }

    public function isNewAt(\DateTimeImmutable $now): bool
    {
        return null === $this->listedAt
            && $this->unreadCount > 0
            && null !== $this->lastMessageAt
            && $this->lastMessageAt >= self::newSince($now);
    }

    public function __construct()
    {
        $this->messages = new ArrayCollection();
        $this->labels = new ArrayCollection();
    }

    public function addMessage(Message $message): static
    {
        if (false === $this->messages->contains($message)) {
            $this->messages->add($message);
            $message->thread = $this;
        }

        return $this;
    }

    public function removeMessage(Message $message): static
    {
        if ($this->messages->removeElement($message)) {
            // set the owning side to null (unless already changed)
            if ($message->thread === $this) {
                $message->thread = null;
            }
        }

        return $this;
    }

    /**
     * Stays a method rather than becoming a property: this reads a timestamp
     * and answers a question about it — and about the clock as well, so the
     * same stored value gives a different answer as the snooze expires. A
     * predicate over non-boolean state is an interpretation, not a plain read,
     * and only a plain read is a property.
     */
    public function isSnoozed(): bool
    {
        return null !== $this->snoozedUntil && $this->snoozedUntil > new \DateTimeImmutable();
    }

    /**
     * A method for isSnoozed()'s reason: the answer changes with the clock.
     * A pin whose end has passed is no pin, whether or not the sweep has
     * cleared the columns yet.
     */
    public function isPinned(?\DateTimeImmutable $now = null): bool
    {
        if (null === $this->pinnedAt) {
            return false;
        }

        return null === $this->pinnedUntil || $this->pinnedUntil > ($now ?? new \DateTimeImmutable());
    }

    public function addLabel(Label $label): static
    {
        if (false === $this->labels->contains($label)) {
            $this->labels->add($label);
        }

        return $this;
    }

    public function removeLabel(Label $label): static
    {
        $this->labels->removeElement($label);

        return $this;
    }

    /**
     * Stays a method: it takes an argument and asks the collection about it, so
     * there is no single piece of state here to expose as a property.
     */
    public function hasLabel(Label $label): bool
    {
        return $this->labels->contains($label);
    }

    /**
     * Whether some message of the conversation is in Spam or the bin. Read off
     * the thread's labels, which are the union of its messages'.
     */
    public function holdsSetAsideMail(): bool
    {
        foreach ($this->labels as $label) {
            if (LabelRole::Spam === $label->role || LabelRole::Trash === $label->role) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value of $unreadCount for a conversation of these messages.
     *
     * Mail in Spam or the bin does not count while the conversation has mail
     * outside them. A spam reply was counted, so the conversation it joined
     * sat bold in the Inbox and raised the Inbox badge for a message the Inbox
     * does not show (#470). A conversation of set-aside mail only counts all
     * of it, which is what Spam and Trash draw their own rows and badges from.
     *
     * One definition for every recount, so that marking one message read
     * cannot bring back a count the arrival had left out.
     *
     * @param iterable<Message> $messages
     */
    public static function unreadAmong(iterable $messages): int
    {
        $unread      = 0;
        $unreadAside = 0;
        $outside     = false;

        foreach ($messages as $message) {
            $aside = $message->isSetAside();

            if (false === $aside) {
                $outside = true;
            }

            if (null !== $message->seenAt) {
                continue;
            }

            if (true === $aside) {
                ++$unreadAside;
            } else {
                ++$unread;
            }
        }

        return true === $outside ? $unread : $unreadAside;
    }

    /**
     * The value of $lastMessageAt for a conversation of these messages: when
     * the newest one happened, or null when there is none.
     *
     * MessageThreader::recordActivity() only ever moves the sort key forward,
     * which is right for mail that arrives and wrong once mail leaves. Delete
     * the newest reply and the conversation stayed where that reply had put it,
     * above mail newer than anything left in it (#1141).
     *
     * The same two rules, asked of the whole conversation. Mail in Spam or the
     * bin does not count while there is mail outside them, as in unreadAmong().
     * An unsent draft does not count while there is anything else, so writing
     * one moves nothing.
     *
     * @param iterable<Message> $messages
     */
    public static function lastActivityAmong(iterable $messages): ?\DateTimeImmutable
    {
        // Per kind, best first: kept mail, kept drafts, then what is set aside.
        $latest = [null, null, null, null];

        foreach ($messages as $message) {
            $rank = (true === $message->isSetAside() ? 2 : 0) + (true === $message->isUnsentDraft() ? 1 : 0);
            $at   = $message->occurredAt();

            if (null === $latest[$rank] || $at > $latest[$rank]) {
                $latest[$rank] = $at;
            }
        }

        return $latest[0] ?? $latest[1] ?? $latest[2] ?? $latest[3];
    }
}

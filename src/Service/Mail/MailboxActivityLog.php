<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Entity\Mail\Account;
use App\Entity\Mail\MailboxActivity;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Writes a shared mailbox's activity log (#1010, step 4 of #597).
 *
 * Only shared mailboxes keep one — at least one access row, team features on
 * — so somebody's own mailbox records nothing. And only what a person did: a
 * change with nobody signed in behind it (a mail rule, the sync applying what
 * the server says) has no actor to name, and is left out rather than logged
 * as "nobody".
 *
 * Every method only persists. The line rides out on the caller's own flush,
 * in the same unit of work as the change it describes, so a change that fails
 * leaves no line behind.
 */
final readonly class MailboxActivityLog
{
    /** How long a line is kept; app:mailbox:prune-activity takes older ones. */
    public const int RETENTION_DAYS = 365;

    private const int TEXT_MAX = 255;

    public function __construct(
        private EntityManagerInterface  $em,
        private AccountAccessRepository $access,
        private Security                $security,
    ) {
    }

    /**
     * Something done to these messages: one line per mailbox they are in,
     * naming the subject when they are one conversation and the count when
     * they are several.
     *
     * @param list<Message> $messages
     * @param string|null   $detail   the folder or label, where there is one
     */
    public function messages(MailboxActivityAction $action, array $messages, ?string $detail = null, ?User $actor = null): void
    {
        $actor ??= $this->currentUser();

        if (null === $actor || [] === $messages) {
            return;
        }

        /** @var array<int, list<Message>> $byAccount */
        $byAccount = [];

        foreach ($messages as $message) {
            $id = $message->account->id;

            if (null !== $id) {
                $byAccount[$id][] = $message;
            }
        }

        $shared = $this->access->findSharedAmong(array_keys($byAccount));

        foreach ($shared as $accountId) {
            $group   = $byAccount[$accountId];
            $threads = [];

            foreach ($group as $message) {
                $threads[null !== $message->thread ? spl_object_id($message->thread) : spl_object_id($message)] = true;
            }

            $this->em->persist(new MailboxActivity(
                $group[0]->account,
                $action,
                $actor,
                self::text($actor->getName()) ?? '',
                1 === count($threads) ? self::text($group[0]->subject) : null,
                null,
                self::text($detail),
                count($group),
            ));
        }
    }

    /** A send that went out or was refused when it ran, under the person who wrote it. */
    public function send(MailboxActivityAction $action, Message $message, User $actor): void
    {
        $account = $message->account;

        if (null === $account->id || [] === $this->access->findSharedAmong([$account->id])) {
            return;
        }

        $this->em->persist(new MailboxActivity(
            $account,
            $action,
            $actor,
            self::text($actor->getName()) ?? '',
            self::text($message->subject),
            self::text($message->fromAddress),
        ));
    }

    /**
     * Access given, changed or taken away in Admin → Mailboxes; `$who` is the
     * person or group, `$rights` what the row allows now.
     */
    public function access(MailboxActivityAction $action, Account $account, string $who, ?string $rights = null): void
    {
        $actor = $this->currentUser();

        if (null === $actor) {
            return;
        }

        $this->em->persist(new MailboxActivity(
            $account,
            $action,
            $actor,
            self::text($actor->getName()) ?? '',
            self::text($who),
            null,
            self::text($rights),
        ));
    }

    /**
     * A conversation given to somebody, or to nobody (#1051); the detail is
     * whom it went to, or whom it was taken from.
     */
    public function assignment(MessageThread $thread, ?User $assignee, ?User $previous): void
    {
        $actor   = $this->currentUser();
        $account = $thread->account;

        if (null === $actor || null === $account) {
            return;
        }

        $this->em->persist(new MailboxActivity(
            $account,
            null === $assignee ? MailboxActivityAction::Unassigned : MailboxActivityAction::Assigned,
            $actor,
            self::text($actor->getName()) ?? '',
            self::text($thread->subject),
            null,
            self::text(($assignee ?? $previous)?->getName()),
        ));
    }

    private function currentUser(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }

    private static function text(?string $value): ?string
    {
        $value = null === $value ? null : trim($value);

        return null === $value || '' === $value ? null : mb_substr($value, 0, self::TEXT_MAX);
    }
}

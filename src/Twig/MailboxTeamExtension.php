<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\Account;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use App\Domain\DTO\Health\HealthIssue;
use App\Domain\Enum\Policy\PolicyKey;
use App\Service\Health\AccountHealthInspector;
use App\Service\Mail\ConversationPresence;
use App\Service\Policy\PolicyResolver;
use App\Service\Mail\MailboxAccess;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * What a shared mailbox's members see of each other (#980): whether the
 * mailbox is shared at all — a mailbox of one person's shows none of it — and
 * the member a row's id names.
 *
 * `mailbox_shared(account)` costs nothing on a page with a sidebar — the
 * access rows it reads are already there (MailboxAccess) — and `team_member(id)`
 * one read per person: the identity map answers every row after the first.
 */
final class MailboxTeamExtension extends AbstractExtension
{
    public function __construct(
        private readonly MailboxAccess  $access,
        private readonly UserRepository $users,
        private readonly Security       $security,
        private readonly ConversationPresence $presence,
        private readonly AccountHealthInspector $health,
        private readonly PolicyResolver $policies,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('mailbox_shared', $this->shared(...)),
            new TwigFunction('team_member', $this->member(...)),
            new TwigFunction('thread_assignables', $this->assignables(...)),
            new TwigFunction('assignee_has_access', $this->assigneeHasAccess(...)),
            new TwigFunction('thread_presence', $this->presence(...)),
            new TwigFunction('mailbox_connection_issue', $this->connectionIssue(...)),
            new TwigFunction('may_share_own_mailbox', $this->mayShareOwn(...)),
            new TwigFunction('may_report_spam', $this->mayReportSpam(...)),
        ];
    }

    /**
     * What is wrong with an organisation mailbox's connection (#1093), for
     * the members who see it under Shared with you: nobody's health page
     * covers it. Null for any other mailbox, whose owner's page does.
     */
    public function connectionIssue(Account $account): ?HealthIssue
    {
        if (false === $account->isOrganisation) {
            return null;
        }

        return $this->health->inspectMailboxes([$account])[(int) $account->id] ?? null;
    }

    /**
     * Whether the signed-in person may share this mailbox themselves (#1094):
     * it is theirs, they added it, and the policy lets them. A managed one
     * is an administrator's to share.
     */
    public function mayShareOwn(Account $account): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User
            && $account->usr === $user
            && false === $account->managed
            && $this->policies->allows($user, PolicyKey::ShareOwnMailboxes);
    }

    /** Whether the spam button is drawn for this mailbox's mail (#1096). Drawing only: SpamController checks again. */
    public function mayReportSpam(?Account $account): bool
    {
        $user = $this->security->getUser();

        return null !== $account && $user instanceof User && $this->access->mayReportSpam($user, $account);
    }

    public function shared(?Account $account): bool
    {
        return null !== $account && $this->access->isSharedFor($this->security->getUser(), $account);
    }

    /**
     * Whom a conversation of this mailbox can be given to (#1051): its owner
     * and every member who may send from it, by name.
     *
     * @return list<User>
     */
    public function assignables(Account $account): array
    {
        $ids = [];

        foreach ($this->access->membersOf($account) as $id => $rights) {
            if ($rights->maySend()) {
                $ids[] = $id;
            }
        }

        $people = [] === $ids ? [] : $this->users->findBy(['id' => $ids]);

        if (null !== $account->usr) {
            $people[] = $account->usr;
        }

        // Not an organisation mailbox's holder (#1092), who is nobody.
        $people = array_values(array_filter($people, static fn (User $user): bool => null === $user->deletedAt && false === $user->mailboxHolder));
        usort($people, static fn (User $a, User $b): int => strcasecmp($a->getName(), $b->getName()));

        return $people;
    }

    /** Whether a conversation's assignee still reaches its mailbox (#1051). */
    public function assigneeHasAccess(MessageThread $thread): bool
    {
        return null === $thread->assignee
            || null === $thread->account
            || $this->access->mayBeAssigned($thread->assignee, $thread->account);
    }

    /**
     * Who else is reading or replying to this conversation now (#1052).
     *
     * @return list<array{user: int, state: string, name: string, until: int}>
     */
    public function presence(MessageThread $thread): array
    {
        return $this->presence->on($thread, $this->security->getUser());
    }

    public function member(User|int|null $user): ?User
    {
        if (null === $user || $user instanceof User) {
            return $user;
        }

        return $this->users->find($user);
    }
}

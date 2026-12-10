<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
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
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('mailbox_shared', $this->shared(...)),
            new TwigFunction('team_member', $this->member(...)),
        ];
    }

    public function shared(?Account $account): bool
    {
        return null !== $account && $this->access->isSharedFor($this->security->getUser(), $account);
    }

    public function member(User|int|null $user): ?User
    {
        if (null === $user || $user instanceof User) {
            return $user;
        }

        return $this->users->find($user);
    }
}

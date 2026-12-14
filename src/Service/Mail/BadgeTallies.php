<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Repository\Mail\MessageThread\MessageThreadBadgeRepository;
use App\Service\Layout\WorkspaceScope;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The sidebar's unread badges and new-mail dots, read together once per
 * request (#1142).
 *
 * SidebarCounts asks how many conversations are unread under each role, each
 * label and Starred; NewMailMarkers asks how many of those arrived and were
 * never shown. They were six grouped reads, two per row family, each a scan of
 * the reader's conversations that differed from its partner by one clause, and
 * they run on every page and on every /mail/sidebar/counts request: the one
 * every change sets off, in every open tab. The repository now answers each
 * pair in one read (countUnreadAndNew…()), and this is where the two services
 * meet so that the read is made once and not once per asker.
 *
 * ── What it also owns: the clock ────────────────────────────────────────────
 * "New" is a window back from now, so the dots and the badges have to be read
 * at one instant. NewMailMarkers held that instant for the request; it reads
 * it from here now, because the reads that use it are made here.
 *
 * ── The scope ───────────────────────────────────────────────────────────────
 * Both counted within the workspace's accounts (#783) already, except the
 * labels' dots, which counted every account. Read together they share the
 * scope, so a label's dot in a workspace no longer lights for mail the label's
 * badge beside it does not count.
 *
 * Only for conversation view. With it off (#615) the badges count emails
 * (MessageListBadgeRepository) and SidebarCounts asks that repository itself;
 * the dots stay conversations either way, as they always were.
 */
final class BadgeTallies implements ResetInterface
{
    private ?\DateTimeImmutable $now = null;

    /** @var array{unread: array<string,int>, new: array<string,int>}|null */
    private ?array $roles = null;

    /** @var array{unread: array<int,int>, new: array<int,int>}|null */
    private ?array $labels = null;

    /** @var array{unread: int, new: int}|null */
    private ?array $starred = null;

    public function __construct(
        private readonly MessageThreadBadgeRepository $badges,
        private readonly WorkspaceScope               $workspaceScope,
    ) {
    }

    /**
     * Worker-mode hygiene, and the clock most of all: a worker that kept the
     * first request's instant would go on calling mail "new" hours after it
     * aged out. See NewMailMarkers::reset().
     */
    public function reset(): void
    {
        $this->now     = null;
        $this->roles   = null;
        $this->labels  = null;
        $this->starred = null;
    }

    /** The instant this request calls "now". */
    public function now(): \DateTimeImmutable
    {
        return $this->now ??= new \DateTimeImmutable();
    }

    /** @return array{unread: array<string,int>, new: array<string,int>} by role value */
    public function roles(UserInterface $user): array
    {
        return $this->roles ??= $this->badges->countUnreadAndNewPerRole($user, $this->now(), $this->workspaceScope->narrow($user, null));
    }

    /** @return array{unread: array<int,int>, new: array<int,int>} by label id */
    public function labels(UserInterface $user): array
    {
        return $this->labels ??= $this->badges->countUnreadAndNewPerUserLabel($user, $this->now(), null, $this->workspaceScope->narrow($user, null));
    }

    /** @return array{unread: int, new: int} */
    public function starred(UserInterface $user): array
    {
        return $this->starred ??= $this->badges->countUnreadAndNewForStarred($user, $this->now(), $this->workspaceScope->narrow($user, null));
    }
}

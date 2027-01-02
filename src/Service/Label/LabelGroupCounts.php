<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Domain\DTO\Label\LabelGroup;
use App\Domain\Enum\Mail\ListLevel;
use App\Entity\User\User;
use App\Repository\Mail\MailCount\MailCountRepository;
use App\Service\Layout\WorkspaceScope;
use App\Service\Mail\SidebarCounts;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The numbers and the LABELS rule for the rows of the merged label list
 * (#1347), for the sidebar and for the counts endpoint that patches it, so
 * the two cannot disagree.
 *
 * A row's number is its members' unread added up, read for every member of
 * every row at once. That is the sum MailCountRepository::labels() takes for
 * the list the row opens, so the badge and the list agree; it counts no
 * conversation twice because each member is another owner's label.
 *
 * A collapsed parent counts its tree, each conversation once: a conversation
 * can wear a parent and a child label of the same mailbox, so that number is
 * SidebarCounts::forLabels() over the ids, not a sum.
 */
class LabelGroupCounts implements ResetInterface
{
    /** @var array<int, array<int, int>> user id => (label id => unread) */
    private array $unread = [];

    /** @var array<int, array<string, bool>> user id => (row key => listed in LABELS) */
    private array $listed = [];

    public function __construct(
        private readonly LabelGroups         $groups,
        private readonly MailCountRepository $counts,
        private readonly WorkspaceScope      $workspaceScope,
        private readonly SidebarCounts       $sidebar,
        private readonly LabelKinds          $kinds,
    ) {
    }

    public function reset(): void
    {
        $this->unread = [];
        $this->listed = [];
    }

    public function unread(User $user, LabelGroup $group): int
    {
        $unread = $this->unreadPerLabel($user);
        $total  = 0;

        foreach ($group->ids as $id) {
            $total += $unread[$id] ?? 0;
        }

        return $total;
    }

    /**
     * A parent row's number while it is collapsed: its own unread mail and
     * that of every row under it listed in LABELS, each conversation once.
     */
    public function treeUnread(User $user, LabelGroup $group): int
    {
        return $this->sidebar->forLabels($this->treeIds($user, $group));
    }

    /** The LABELS heading's number while the section is shut: every listed row's mail, each once. */
    public function allUnread(User $user): int
    {
        $ids = [];

        foreach ($this->listedRoots($user) as $root) {
            array_push($ids, ...$this->treeIds($user, $root));
        }

        return [] === $ids ? 0 : $this->sidebar->forLabels($ids);
    }

    /**
     * Whether LABELS lists the row: when one of its members is listed there
     * by the rule a single label always was (LabelKinds::inLabels() — a tag
     * somewhere, not a folder only), or a row under it is.
     */
    public function listed(User $user, LabelGroup $group): bool
    {
        $userId = (int) $user->id;

        if (true === isset($this->listed[$userId][$group->key])) {
            return $this->listed[$userId][$group->key];
        }

        // Hidden by the reader (User::labelRow()), with what is under it, as
        // a hidden label always took its children out of the list.
        if (true === $group->readerHidden) {
            return $this->listed[$userId][$group->key] = false;
        }

        $listed = false;

        foreach ($group->members as $member) {
            if (true === $this->kinds->inLabels($member, $user)) {
                $listed = true;

                break;
            }
        }

        if (false === $listed) {
            foreach ($group->children as $child) {
                if (true === $this->listed($user, $child)) {
                    $listed = true;

                    break;
                }
            }
        }

        return $this->listed[$userId][$group->key] = $listed;
    }

    /**
     * The rows LABELS lists, at the top level.
     *
     * @return list<LabelGroup>
     */
    public function listedRoots(User $user): array
    {
        return array_values(array_filter(
            $this->groups->roots($user),
            fn (LabelGroup $group): bool => $this->listed($user, $group),
        ));
    }

    /**
     * The rows under this one that LABELS lists.
     *
     * @return list<LabelGroup>
     */
    public function listedChildren(User $user, LabelGroup $group): array
    {
        return array_values(array_filter(
            $group->children,
            fn (LabelGroup $child): bool => $this->listed($user, $child),
        ));
    }

    // ── Private ───────────────────────────────────────────────────────────

    /** @return array<int, int> */
    private function unreadPerLabel(User $user): array
    {
        $userId = (int) $user->id;

        if (false === isset($this->unread[$userId])) {
            $ids = [];

            foreach ($this->groups->flattened($user) as $row) {
                array_push($ids, ...$row->ids);
            }

            $this->unread[$userId] = [] === $ids
                ? []
                : $this->counts->unreadPerLabel(ListLevel::of($user), $ids, $this->workspaceScope->accountIds($user));
        }

        return $this->unread[$userId];
    }

    /** @return non-empty-list<int> */
    private function treeIds(User $user, LabelGroup $group): array
    {
        $ids = $group->ids;

        foreach ($this->listedChildren($user, $group) as $child) {
            array_push($ids, ...$this->treeIds($user, $child));
        }

        return $ids;
    }
}

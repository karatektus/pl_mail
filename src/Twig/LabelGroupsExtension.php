<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Label\LabelGroup;
use App\Domain\Helper\LabelPathKey;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Service\Label\LabelFit;
use App\Entity\User\User;
use App\Service\Label\LabelGroupCounts;
use App\Service\Label\LabelGroups;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The merged label list for templates (#1347).
 *
 * `label_groups()`              the rows LABELS lists, top level
 * `label_group_children(row)`   the rows under one that LABELS lists
 * `label_group_of(label)`       the row a label is shown in, or null
 * `label_group_unread(row)`     the row's unread number
 * `label_group_tree_unread(row)` a collapsed parent's number, its tree's
 * `label_groups_unread()`       the LABELS heading's number while it is shut
 * `label_picker(account?)`      what "Label as" offers, see picker()
 *
 * Functions rather than a global, because the label tree is drawn by a Twig
 * macro, and a macro sees functions and globals only. The numbers and the
 * LABELS rule are LabelGroupCounts', which the counts endpoint asks too.
 */
class LabelGroupsExtension extends AbstractExtension
{
    public function __construct(
        private readonly LabelGroups      $groups,
        private readonly LabelGroupCounts $counts,
        private readonly Security         $security,
        private readonly LabelKindsExtension $kinds,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('label_groups', $this->roots(...)),
            new TwigFunction('label_group_children', $this->children(...)),
            new TwigFunction('label_group_of', $this->of(...)),
            new TwigFunction('label_group_unread', $this->unread(...)),
            new TwigFunction('label_group_tree_unread', $this->treeUnread(...)),
            new TwigFunction('label_groups_unread', $this->allUnread(...)),
            new TwigFunction('label_picker', $this->picker(...)),
        ];
    }

    /** @return list<LabelGroup> */
    public function roots(): array
    {
        $user = $this->user();

        return null === $user ? [] : $this->counts->listedRoots($user);
    }

    /** @return list<LabelGroup> */
    public function children(LabelGroup $group): array
    {
        $user = $this->user();

        return null === $user ? [] : $this->counts->listedChildren($user, $group);
    }

    public function of(Label $label): ?LabelGroup
    {
        $user = $this->user();

        return null === $user ? null : $this->groups->of($user, $label);
    }

    public function unread(LabelGroup $group): int
    {
        $user = $this->user();

        return null === $user ? 0 : $this->counts->unread($user, $group);
    }

    public function treeUnread(LabelGroup $group): int
    {
        $user = $this->user();

        return null === $user ? 0 : $this->counts->treeUnread($user, $group);
    }

    public function allUnread(): int
    {
        $user = $this->user();

        return null === $user ? 0 : $this->counts->allUnread($user);
    }

    /**
     * What "Label as" offers (#1347): one label per row of the merged label
     * list, in its order, hidden rows left out. On one mailbox's mail, the
     * mailbox's own label where the row has one, so what is on the mail is
     * ticked, and its labels the rows do not hold (a shared mailbox outside
     * the inbox) as well; where the row has none, its first label, which
     * LabelForMailbox makes a copy of in the mailbox when it is picked.
     *
     * @return list<Label>
     */
    public function picker(?Account $account = null): array
    {
        $user = $this->user();

        if (null === $user) {
            return [];
        }

        $picked = [];
        $paths  = [];

        foreach ($this->groups->flattened($user, merged: true) as $group) {
            if (true === $group->readerHidden) {
                continue;
            }

            $own = null;

            if (null !== $account) {
                foreach ($group->members as $member) {
                    if (true === LabelFit::fits($member, $account)) {
                        $own = $member;

                        break;
                    }
                }
            }

            $picked[]                = $own ?? $group->members[0];
            $paths[$group->pathKey] = true;
        }

        if (null !== $account) {
            foreach ($this->kinds->pickerLabels($account) as $label) {
                if (false === isset($paths[LabelPathKey::of($label->fullName)])) {
                    $picked[] = $label;
                }
            }

            usort($picked, static fn (Label $a, Label $b): int => LabelPathKey::of($a->fullName) <=> LabelPathKey::of($b->fullName));
        }

        return $picked;
    }

    private function user(): ?User
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Domain\DTO\Label\LabelGroup;
use App\Domain\Helper\LabelPathKey;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use Symfony\Contracts\Service\ResetInterface;

/**
 * A person's merged label list (#1347): the labels of the mailboxes in their
 * inbox and their own, one row per path.
 *
 * Every mailbox owns its labels, so two mailboxes with an "Invoices" have two
 * labels. Where a person sees them is their own question, and the answer is
 * here: the mailboxes whose mail is in their inbox (own accounts and shared
 * ones put in an inbox, MessageThreadListCriteria::inboxReaders()) show their
 * labels, grouped by LabelPathKey. The tabs of a shared mailbox merge with the
 * reader's by name the same way (#1109).
 *
 * **Same name** is the whole path, case and Unicode form aside — see
 * LabelPathKey. Except where one owner has two labels that differ only in
 * case: plMail could not say which of the two the other mailboxes' label is,
 * so each of the two keeps a row, and a label elsewhere joins the one spelled
 * exactly like it, or the first.
 *
 * **Nesting** follows the members: a row sits under the row of its first
 * member's parent. A label whose parent is not in the list — hidden, say — is
 * left out with everything under it, as the sidebar always did.
 *
 * Built once per request and kept; reset() drops it between requests in a
 * worker.
 */
class LabelGroups implements ResetInterface
{
    /** @var array<string, list<LabelGroup>> user id and mode => root rows */
    private array $roots = [];

    /** @var array<string, array<string, LabelGroup>> user id and mode => (key => row), every row of the tree */
    private array $byKey = [];

    /** @var array<string, array<int, LabelGroup>> user id and mode => (label id => its row) */
    private array $byLabel = [];

    /** @var array<int, list<Label>> user id => the labels the rows are made of */
    private array $labelRows = [];

    public function __construct(
        private readonly LabelRepository $labels,
    ) {
    }

    public function reset(): void
    {
        $this->roots     = [];
        $this->byKey     = [];
        $this->byLabel   = [];
        $this->labelRows = [];
    }

    /**
     * The top-level rows, alphabetically; children hang off LabelGroup::$children.
     *
     * Merged, or one row per mailbox's label when the reader keeps them apart
     * (User::$labelsApart).
     *
     * @return list<LabelGroup>
     */
    public function roots(User $user): array
    {
        return $this->roots[$this->build($user, false === $user->labelsApart)];
    }

    /**
     * The merged rows, whatever the reader's sidebar does: what a path names,
     * and what the apps are sent (LabelGroupMapper).
     *
     * @return list<LabelGroup>
     */
    public function mergedRoots(User $user): array
    {
        return $this->roots[$this->build($user, true)];
    }

    /**
     * Every row, depth first, for a picker that lists them indented.
     *
     * @param bool $merged the merged rows even when the reader keeps them apart
     *
     * @return list<LabelGroup>
     */
    public function flattened(User $user, bool $merged = false): array
    {
        $flat = [];

        foreach ($merged ? $this->mergedRoots($user) : $this->roots($user) as $root) {
            $this->flattenInto($flat, $root);
        }

        return $flat;
    }

    /**
     * One label per merged row the reader has not hidden, depth first: what
     * names a row where one label id is asked for — a filter's actions, whose
     * copies take each mailbox's own label with the path (#1347).
     *
     * @return list<Label>
     */
    public function firstLabels(User $user): array
    {
        return array_values(array_map(
            static fn (LabelGroup $group): Label => $group->members[0],
            array_filter($this->flattened($user, merged: true), static fn (LabelGroup $group): bool => false === $group->readerHidden),
        ));
    }

    /**
     * The row a path opens, by LabelPathKey; null when there is none.
     *
     * Always merged: a path names every mailbox's label with it, kept apart in
     * the sidebar or not — the sidebar links a row kept apart to its label.
     */
    public function byPath(User $user, string $path): ?LabelGroup
    {
        $key  = LabelPathKey::of($path);
        $rows = $this->byKey[$this->build($user, true)];

        if (true === isset($rows[$key])) {
            return $rows[$key];
        }

        // A path one owner has in two spellings: the one spelled as asked.
        foreach ($rows as $row) {
            if ($row->path === $path) {
                return $row;
            }
        }

        return null;
    }

    /** The row a label is shown in, or null when it is not in the reader's list. */
    public function of(User $user, Label $label): ?LabelGroup
    {
        return $this->byLabel[$this->build($user, true)][(int) $label->id] ?? null;
    }

    // ── Private ───────────────────────────────────────────────────────────

    /** @return string the cache key the built rows are kept under */
    private function build(User $user, bool $merged): string
    {
        $cacheKey = sprintf('%d:%s', (int) $user->id, $merged ? 'merged' : 'apart');

        if (true === isset($this->roots[$cacheKey])) {
            return $cacheKey;
        }

        $labels = $this->labelsOf($user);

        usort($labels, fn (Label $a, Label $b): int => $this->rank($a, $user) <=> $this->rank($b, $user));

        $groups = $merged ? $this->group($labels) : $this->apart($labels);

        foreach ($groups as $group) {
            $look                = $user->labelRow($group->pathKey);
            $group->readerColor  = $look['color'];
            $group->readerHidden = $look['hidden'];
        }

        // Alphabetical before the tree is put together, so every row's
        // children are in order as they are attached. Kept apart, the same
        // name's rows follow the member order: the reader's own first.
        $position = array_flip(array_keys($groups));
        uksort($groups, static fn (string $a, string $b): int => [mb_strtolower($groups[$a]->name), $position[$a]] <=> [mb_strtolower($groups[$b]->name), $position[$b]]);

        $byLabel = [];

        foreach ($groups as $group) {
            foreach ($group->members as $member) {
                $byLabel[(int) $member->id] = $group;
            }
        }

        $roots = [];
        $kept  = [];

        foreach ($groups as $key => $group) {
            $parent = $group->members[0]->parent;

            if (null === $parent) {
                $roots[]    = $group;
                $kept[$key] = $group;

                continue;
            }

            $parentGroup = $byLabel[(int) $parent->id] ?? null;

            if (null !== $parentGroup) {
                $parentGroup->addChild($group);
                $kept[$key] = $group;
            }
        }

        // A row under a parent that is not shown is not shown either, however
        // deep: keep only what hangs off a root.
        $reachable = [];

        foreach ($roots as $root) {
            $this->collect($reachable, $root);
        }

        $this->roots[$cacheKey]   = $roots;
        $this->byKey[$cacheKey]   = array_filter($kept, static fn (LabelGroup $group): bool => isset($reachable[spl_object_id($group)]));
        $this->byLabel[$cacheKey] = array_filter($byLabel, static fn (LabelGroup $group): bool => isset($reachable[spl_object_id($group)]));

        return $cacheKey;
    }

    /**
     * The labels, read once per request however many ways they are put in rows.
     *
     * @return list<Label>
     */
    private function labelsOf(User $user): array
    {
        return $this->labelRows[(int) $user->id] ??= $this->labels->findCustomForLabelList($user);
    }

    /**
     * Kept apart: a row per label, so each mailbox's labels nest under its own.
     *
     * @param list<Label> $labels
     *
     * @return array<string, LabelGroup> key => row
     */
    private function apart(array $labels): array
    {
        $groups = [];

        foreach ($labels as $label) {
            $key          = sprintf('%s@%s', LabelPathKey::of($label->fullName), self::ownerKey($label));
            $groups[$key] = new LabelGroup($key, [$label]);
        }

        return $groups;
    }

    /**
     * The labels, already in member order, put into rows.
     *
     * @param list<Label> $labels
     *
     * @return array<string, LabelGroup> key => row
     */
    private function group(array $labels): array
    {
        /** @var array<string, list<Label>> $byKey */
        $byKey = [];

        foreach ($labels as $label) {
            $byKey[LabelPathKey::of($label->fullName)][] = $label;
        }

        $groups = [];

        foreach ($byKey as $key => $members) {
            foreach ($this->split($members) as $index => $part) {
                $partKey          = 0 === $index ? $key : sprintf('%s#%d', $key, $index);
                $groups[$partKey] = new LabelGroup($partKey, $part);
            }
        }

        return $groups;
    }

    /**
     * One row, or one per spelling when an owner has the same path twice in
     * different case.
     *
     * @param non-empty-list<Label> $members
     *
     * @return non-empty-list<non-empty-list<Label>>
     */
    private function split(array $members): array
    {
        $perOwner = [];

        foreach ($members as $member) {
            $perOwner[self::ownerKey($member)][] = $member;
        }

        $crowded = array_filter($perOwner, static fn (array $owned): bool => count($owned) > 1);

        if ([] === $crowded) {
            return [$members];
        }

        // The spellings of the first owner with two: each is a row.
        /** @var non-empty-list<Label> $spellings */
        $spellings = array_values(reset($crowded));
        $parts     = array_map(static fn (Label $label): array => [$label], $spellings);

        foreach ($members as $member) {
            if (true === in_array($member, $spellings, true)) {
                continue;
            }

            $at = 0;

            foreach ($spellings as $index => $spelling) {
                if ($spelling->fullName === $member->fullName) {
                    $at = $index;

                    break;
                }
            }

            $parts[$at][] = $member;
        }

        return array_values($parts);
    }

    /**
     * Member order: the reader's own label first, then the mailboxes' in the
     * order of the reader's account list, then any other by id.
     *
     * @return array{int, int, int}
     */
    private function rank(Label $label, User $user): array
    {
        if ($label->usr === $user) {
            return [0, 0, (int) $label->id];
        }

        $account = $label->account;

        if ($account instanceof Account && $account->usr === $user) {
            return [1, $account->sortOrder, (int) $label->id];
        }

        return [2, (int) $account?->id, (int) $label->id];
    }

    private static function ownerKey(Label $label): string
    {
        return null !== $label->account ? 'a' . $label->account->id : 'u' . $label->usr?->id;
    }

    /** @param array<int, true> $reachable */
    private function collect(array &$reachable, LabelGroup $group): void
    {
        $reachable[spl_object_id($group)] = true;

        foreach ($group->children as $child) {
            $this->collect($reachable, $child);
        }
    }

    /** @param list<LabelGroup> $flat */
    private function flattenInto(array &$flat, LabelGroup $group): void
    {
        $flat[] = $group;

        foreach ($group->children as $child) {
            $this->flattenInto($flat, $child);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Domain\DTO\Label\LabelGroup;
use App\Entity\User\User;
use App\Service\Label\LabelGroups;

/**
 * The reader's merged label list as JMAP LabelGroup objects (#1347),
 * `urn:plmail:params:jmap:labelgroups`.
 *
 * JMAP has Mailboxes, one per label binding, so an app sees each mailbox's
 * "Invoices" and no row that is all of them. This is that row, built by
 * LabelGroups as the web's sidebar is:
 *
 *   id          the row's key: its path, case and Unicode form aside, with a
 *               suffix where one mailbox has the path twice in different case
 *   name, path  the first member's spelling
 *   parentId    the row it is nested under, or null
 *   sortOrder   0, 1, 2 … depth first, in the web's order
 *   color       the reader's colour for the row, else the first member's
 *   isHidden    the reader hid it from their list (settable)
 *   myColor     the reader's own colour, or null (settable)
 *   mailboxes   the Mailboxes it is made of: accountId and mailboxId each
 *
 * Always merged: whether the reader keeps mailboxes apart, or lists labels by
 * account, is a preference (labelsApart, labelsByAccount) the app draws from.
 *
 * Derived, so its state is a hash of the list: a client whose state differs
 * fetches the list again (LabelGroup/changes cannot say what changed).
 */
final class LabelGroupMapper
{
    public function __construct(
        private readonly LabelGroups $groups,
    ) {
    }

    /** @return array<string, array<string, mixed>> id => object, in order */
    public function all(User $user): array
    {
        $all = [];

        foreach ($this->groups->mergedRoots($user) as $root) {
            $this->collect($all, $user, $root);
        }

        return $all;
    }

    /** @param array<string, array<string, mixed>> $all */
    public function state(array $all): string
    {
        return substr(sha1((string) json_encode(array_values($all))), 0, 16);
    }

    public function row(User $user, string $id): ?LabelGroup
    {
        foreach ($this->groups->flattened($user, merged: true) as $group) {
            if ($group->key === $id) {
                return $group;
            }
        }

        return null;
    }

    /** @param array<string, array<string, mixed>> $all */
    private function collect(array &$all, User $user, LabelGroup $group): void
    {
        $mailboxes = [];

        foreach ($group->members as $member) {
            foreach ($member->bindings as $binding) {
                $mailboxes[] = ['accountId' => (string) $binding->account->id, 'mailboxId' => (string) $binding->id];
            }
        }

        $look = $user->labelRow($group->pathKey);

        $all[$group->key] = [
            'id'        => $group->key,
            'name'      => $group->name,
            'path'      => $group->path,
            'parentId'  => $group->parent?->key,
            'sortOrder' => count($all),
            'color'     => $group->color,
            'myColor'   => $look['color'],
            'isHidden'  => $look['hidden'],
            'mailboxes' => $mailboxes,
        ];

        foreach ($group->children as $child) {
            $this->collect($all, $user, $child);
        }
    }
}

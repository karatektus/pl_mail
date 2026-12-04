<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Entity\Task\TaskList;

/**
 * Maps a plMail TaskList onto the draft's TaskList (#870).
 *
 * `isDefault` is where a task lands when nothing else was picked — the list the
 * user chose for that, or the default list — which is what the draft means by
 * it, rather than TaskList::$isDefault, the list that can never be deleted.
 *
 * `isSubscribed` and `isVisible` are always true: a plMail list has neither
 * switch, and every list of the user's is in every view. Sharing is not a thing
 * a task list has, so `shareWith` is null and `mayShare` false.
 *
 * `plmail.org:isSynced` says a remote stands behind the list — Microsoft To Do
 * or a CalDAV collection — whose name the remote owns, so a client can say why
 * a rename is refused before it tries.
 */
final class TaskListMapper
{
    /**
     * @param list<string>|null $properties
     *
     * @return array<string, mixed>
     */
    public function toJmap(TaskList $list, ?TaskList $landing, ?array $properties = null): array
    {
        $writable = false === $list->isReadOnly;

        $full = [
            'id'                       => (string) $list->id,
            'name'                     => $list->name,
            'description'              => null,
            'color'                    => $list->color,
            'sortOrder'                => $list->sortOrder,
            'isSubscribed'             => true,
            'isVisible'                => true,
            'isDefault'                => null !== $landing && $landing->id === $list->id,
            'timeZone'                 => null,
            'defaultAlertsWithTime'    => null,
            'defaultAlertsWithoutTime' => null,
            'shareWith'                => null,
            'myRights'                 => [
                'mayReadItems'     => true,
                'mayWrite'         => $writable,
                'mayUpdatePrivate' => $writable,
                'mayShare'         => false,
                'mayDelete'        => false === $list->isDefault && true === $list->isManagedLocally(),
            ],
            'plmail.org:isSynced'      => $list->isSynced(),
        ];

        if (null === $properties) {
            return $full;
        }

        $filtered = ['id' => $full['id']];

        foreach ($properties as $property) {
            if (true === array_key_exists($property, $full)) {
                $filtered[$property] = $full[$property];
            }
        }

        return $filtered;
    }
}

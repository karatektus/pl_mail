<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\User\Group\GroupRepository;
use App\Service\System\InstanceSwitches;

/**
 * Which groups count for a person right now (#979).
 *
 * The one reader for anything a group grants — access to a shared mailbox
 * (#597), a policy setting (#596). While team features are off it answers
 * "none", so turning the switch off pauses every group at once and nothing
 * that grants has to remember to ask the switch itself. The groups and their
 * members stay in the database; GroupRepository::findForUser() is the answer
 * that ignores the switch, for the admin pages that show them.
 */
final readonly class UserGroups
{
    public function __construct(
        private GroupRepository  $groups,
        private InstanceSwitches $switches,
    ) {
    }

    /**
     * @return list<Group>
     */
    public function effectiveFor(User $user): array
    {
        if (false === $this->switches->teamFeatures() || null === $user->id) {
            return [];
        }

        return $this->groups->findForUser($user);
    }

    /**
     * Set which hand-picked groups a person is in, from their edit form.
     *
     * Only the groups offered are looked at: one that follows single sign-on
     * is the provider's to change, so it is neither added to nor taken from
     * here, whatever the form sent.
     *
     * @param list<Group> $offered the groups the form offered
     * @param list<Group> $chosen  the ones ticked
     */
    public function setManual(User $user, array $offered, array $chosen): void
    {
        foreach ($offered as $group) {
            if (true === $group->followsSso()) {
                continue;
            }

            true === in_array($group, $chosen, true)
                ? $group->addMember($user)
                : $group->removeMember($user);
        }
    }
}

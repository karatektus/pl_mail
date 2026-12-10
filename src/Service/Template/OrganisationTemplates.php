<?php

declare(strict_types=1);

namespace App\Service\Template;

use App\Domain\DTO\Template\OrganisationTemplateGroup;
use App\Entity\Template\MailTemplate;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Template\MailTemplate\MailTemplateRepository;
use App\Repository\User\Group\GroupRepository;
use App\Service\System\InstanceSwitches;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Templates an administrator wrote for a group or for everyone (#1059), and
 * who may use them.
 *
 * A person may use one for everyone and one for any group they are in —
 * while team features are on. Switched off, they are not offered and not
 * rendered, and nothing is deleted: the switch pauses team features, as it
 * pauses policies.
 *
 * They sit beside a person's own templates and are not among them: the own
 * ones are the person's to change (the "Own templates" policy and
 * OwnershipVoter are about those), these are only to use. So they are offered
 * whatever that policy says.
 */
final class OrganisationTemplates implements ResetInterface
{
    public const string PLACE_EVERYONE = 'everyone';

    /** @var array<int, list<Group>> */
    private array $groupsOf = [];

    public function __construct(
        private readonly MailTemplateRepository $templates,
        private readonly GroupRepository        $groups,
        private readonly InstanceSwitches       $switches,
    ) {
    }

    /**
     * What this person is offered: for everyone first, then each of their
     * groups by name, leaving out any with nothing in it.
     *
     * @return list<OrganisationTemplateGroup>
     */
    public function for(User $user): array
    {
        if (false === $this->switches->teamFeatures()) {
            return [];
        }

        $groups = $this->groupsOf($user);

        return $this->grouped($this->templates->findOrganisationFor($groups), $groups, false);
    }

    /**
     * Every audience for the admin page: everyone, then every group, each
     * with what it has — empty ones too, so there is somewhere to add the first.
     *
     * @return list<OrganisationTemplateGroup>
     */
    public function all(): array
    {
        return $this->grouped($this->templates->findOrganisation(), $this->groups->findAllOrdered(), true);
    }

    /** May this person insert this template: their own, or one written for them. */
    public function mayUse(User $user, MailTemplate $template): bool
    {
        if (false === $template->isOrganisation) {
            return $template->usr === $user;
        }

        if (false === $this->switches->teamFeatures()) {
            return false;
        }

        if (true === $template->everyone) {
            return true;
        }

        foreach ($this->groupsOf($user) as $group) {
            if ($group === $template->group) {
                return true;
            }
        }

        return false;
    }

    /**
     * The place a key from the admin editor names: [null, true] for everyone,
     * [group, false] for a group, null for neither.
     *
     * @return array{0: Group|null, 1: bool}|null
     */
    public function place(string $key): ?array
    {
        if (self::PLACE_EVERYONE === $key) {
            return [null, true];
        }

        if (1 === preg_match('/^group:(\d+)$/', $key, $match)) {
            $group = $this->groups->find((int) $match[1]);

            return null === $group ? null : [$group, false];
        }

        return null;
    }

    /** Puts a template in the place a key names; false when it names none. */
    public function file(MailTemplate $template, string $key): bool
    {
        $place = $this->place($key);

        if (null === $place) {
            return false;
        }

        [$template->group, $template->everyone] = $place;
        $template->usr     = null;
        $template->account = null;
        $template->folder  = null;

        return true;
    }

    public function reset(): void
    {
        $this->groupsOf = [];
    }

    /**
     * @param list<MailTemplate> $templates
     * @param list<Group>        $groups
     *
     * @return list<OrganisationTemplateGroup>
     */
    private function grouped(array $templates, array $groups, bool $keepEmpty): array
    {
        $everyone = [];
        $byGroup  = [];

        foreach ($templates as $template) {
            if (true === $template->everyone) {
                $everyone[] = $template;
            } elseif (null !== $template->group) {
                $byGroup[(int) $template->group->id][] = $template;
            }
        }

        $result = [new OrganisationTemplateGroup(null, $everyone)];

        foreach ($groups as $group) {
            $result[] = new OrganisationTemplateGroup($group, $byGroup[(int) $group->id] ?? []);
        }

        if (true === $keepEmpty) {
            return $result;
        }

        return array_values(array_filter($result, static fn (OrganisationTemplateGroup $g): bool => [] !== $g->templates));
    }

    /** @return list<Group> */
    private function groupsOf(User $user): array
    {
        return $this->groupsOf[(int) $user->id] ??= $this->groups->findForUser($user);
    }
}

<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Admin\AdminGroup;
use App\Domain\DTO\Admin\AdminSection;
use App\Service\Admin\AdminNavigation;
use App\Service\System\InstanceSwitches;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `admin_section_listed(section)` — whether the Administration tree offers it.
 * `admin_switch_on(group)`        — whether a group's heading switch is on.
 * `team_features_on()`            — whether this install works as a team.
 *
 * Functions rather than controller variables because the questions are asked
 * outside the dashboard's own render too: the Users frame offers to turn team
 * features on, and it is loaded by its own request. All three answer through
 * AdminNavigation and InstanceSwitches, so the tree, the frames and ⌘K cannot
 * disagree about what is on.
 */
final class AdminNavigationExtension extends AbstractExtension
{
    public function __construct(
        private readonly AdminNavigation  $navigation,
        private readonly InstanceSwitches $switches,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('admin_section_listed', fn (AdminSection $section): bool => $this->navigation->listed($section)),
            new TwigFunction('admin_switch_on', fn (AdminGroup $group): bool => $this->navigation->switchedOn($group)),
            new TwigFunction('team_features_on', fn (): bool => $this->switches->teamFeatures()),
        ];
    }
}

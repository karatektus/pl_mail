<?php

declare(strict_types=1);

namespace App\Domain\DTO\Admin;

/**
 * One heading of the Administration tree — Admin, Team, Developer tools — and
 * its sections, in the order the tree lists them.
 */
final readonly class AdminGroup
{
    /**
     * @param list<AdminSection> $sections
     */
    public function __construct(
        public string $key,
        /** Translation key of the heading, e.g. 'admin.nav.group.team'. */
        public string $labelKey,
        /** The switch in the heading, or null for a group that is always there. */
        public ?AdminSwitch $switch,
        public array $sections,
    ) {
    }
}

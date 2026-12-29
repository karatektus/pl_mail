<?php

declare(strict_types=1);

namespace App\Domain\DTO\Admin;

/**
 * One page of Administration: what /admin?section={slug} opens.
 */
final readonly class AdminSection
{
    public function __construct(
        public string  $slug,
        public string  $groupKey,
        /** Translation key of its name in the tree, e.g. 'admin.nav.sender_pictures'. */
        public string  $labelKey,
        /** Icon classes, e.g. 'sym sym-key'. */
        public string  $icon,
        /** Translation key of the other words ⌘K finds it by, or null for its name alone. */
        public ?string $keywordsKey,
    ) {
    }
}

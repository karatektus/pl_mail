<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

/**
 * One choice of a choice setting: its value, and what the page calls it —
 * a translation key, or a literal for names that are the same in every
 * language (a time zone, a language's own name).
 */
final readonly class SettingOption
{
    /**
     * @param array<string, string|int> $parameters
     */
    public function __construct(
        public string|int|bool|null $value,
        public ?string $labelKey = null,
        public ?string $literal = null,
        public array $parameters = [],
        public ?string $hintKey = null,
        /** A name that depends on the reader's language but is not in the catalogue. */
        public ?\Closure $localized = null,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

/**
 * One row of the settings catalogue (#1030): where it sits on the web, how an
 * app draws it, and where its value lives.
 *
 * `source` is "<backend>:<path>", e.g. "pref:markReadAfter" or
 * "pref:messageList.preview". The backend owns reading, checking and writing,
 * so no rule about a value is written twice: the web's own code decides.
 * A link has no source; `screen` names the editor an app may have for it.
 */
final readonly class Setting
{
    /**
     * @param list<SettingOption> $options
     */
    public function __construct(
        public string $id,
        public string $card,
        public SettingType $type,
        public string $labelKey,
        public ?string $hintKey = null,
        public ?string $source = null,
        public array $options = [],
        public int|float|null $min = null,
        public int|float|null $max = null,
        public int|float|null $step = null,
        public ?string $unitKey = null,
        public ?int $maxLength = null,
        /** Whether null is a value of its own, and what the page calls it. */
        public ?string $nullLabelKey = null,
        public bool $multiline = false,
        public ?string $screen = null,
    ) {
    }

    public function isNullable(): bool
    {
        return null !== $this->nullLabelKey;
    }
}

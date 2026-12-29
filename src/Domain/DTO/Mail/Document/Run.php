<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * A stretch of text in one look — the unit every document reader produces,
 * whatever the format calls it (a Word run, an ODF span, an RTF group).
 *
 * The values a template puts into a `style` attribute are checked here, at
 * construction, rather than trusted to the readers: a colour is `#rrggbb` or
 * nothing, a link is http(s) or mailto or nothing. Those two are the only
 * ways a document's own bytes could otherwise reach markup as anything but
 * escaped text, and doing it once here means no reader can forget.
 *
 * An image run carries no text; `image` names the picture inside the
 * package, which the controller serves under its own checks
 * (DocumentImages).
 */
final readonly class Run
{
    public ?string $color;
    public ?string $highlight;
    public ?string $href;

    public function __construct(
        public string  $text,
        public bool    $bold = false,
        public bool    $italic = false,
        public bool    $underline = false,
        public bool    $strike = false,
        /** 'sub', 'super' or null. */
        public ?string $position = null,
        ?string        $color = null,
        ?string        $highlight = null,
        ?string        $href = null,
        public ?string $image = null,
    ) {
        $this->color     = self::colour($color);
        $this->highlight = self::colour($highlight);
        $this->href      = self::link($href);
    }

    /**
     * `#rrggbb`, lowercased, from the spellings the formats use: Word's bare
     * `RRGGBB`, ODF's `#rrggbb`, Excel's `AARRGGBB`. Anything else, `auto`
     * included, is no colour at all — the page's own ink.
     */
    public static function colour(?string $value): ?string
    {
        $value = ltrim(trim((string) $value), '#');

        if (8 === strlen($value)) {
            $value = substr($value, 2);
        }

        return 1 === preg_match('/^[0-9a-fA-F]{6}$/', $value) ? '#' . strtolower($value) : null;
    }

    /**
     * Only links a click may safely follow out of plMail. `javascript:` is
     * the reason this exists; `file:` and the rest are dropped with it
     * because a link in a document that points at the sender's own disk is
     * no use to the reader.
     */
    public static function link(?string $value): ?string
    {
        $value = trim((string) $value);

        return 1 === preg_match('#^(https?://|mailto:)#i', $value) ? $value : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\Run;

/**
 * Turning a list level's counter into the marker an author saw: "3.", "c)",
 * "iv.", "•". Shared by the Word and OpenDocument readers, which describe
 * their lists differently but number them by the same few formats.
 */
final class ListNumbering
{
    /** Word's private-use bullet glyphs (Symbol, Wingdings) and what they draw as. */
    private const array BULLETS = [
        "\u{F0B7}" => '•',
        "\u{F0A7}" => '▪',
        "\u{F0D8}" => '➢',
        "\u{F0FC}" => '✓',
        "\u{F076}" => '❖',
        'o'        => '◦',
    ];

    /**
     * A counter in one of the number formats both families use.
     *
     * Word spells them `decimal`, `lowerLetter`, `upperRoman`; ODF writes the
     * first symbol instead — `1`, `a`, `I`. Both are accepted.
     */
    public static function format(int $value, string $format): string
    {
        return match ($format) {
            'lowerLetter', 'a'  => self::letters($value, false),
            'upperLetter', 'A'  => self::letters($value, true),
            'lowerRoman', 'i'   => strtolower(self::roman($value)),
            'upperRoman', 'I'   => self::roman($value),
            'decimalZero'       => sprintf('%02d', $value),
            'none', ''          => '',
            default             => (string) $value,
        };
    }

    /** A bullet character as a browser can draw it. */
    public static function bullet(string $glyph): string
    {
        $glyph = trim($glyph);

        if ('' === $glyph) {
            return '•';
        }

        if (true === array_key_exists($glyph, self::BULLETS)) {
            return self::BULLETS[$glyph];
        }

        // Any other private-use character comes from a symbol font the
        // browser does not have, and would draw as an empty box.
        $code = mb_ord($glyph);

        return false !== $code && $code >= 0xE000 && $code <= 0xF8FF ? '•' : $glyph;
    }

    /**
     * A list marker typed out as text at the start of a paragraph, taken off
     * the front.
     *
     * Writers that cannot express their lists in the format's own terms —
     * Word's `\listtext` for old RTF readers, Apple's TextEdit and Pages in
     * both RTF and .docx — write the number or bullet as text and a tab. Left
     * there it reads, but the tab pushes the text to wherever the next tab
     * stop falls; taken off and used as the marker, the item lines up as a
     * list item. A bare number counts only with a tab before it as well as
     * after, so a paragraph "12<tab>apples" from a tabbed table is not
     * taken for item 12.
     *
     * @param list<Run> $runs
     *
     * @return array{?string, list<Run>}
     */
    public static function split(array $runs): array
    {
        if ([] === $runs || null !== $runs[0]->image) {
            return [null, $runs];
        }

        $pattern = '/^(?:\t([0-9]{1,3})|[ \t]*([•·▪◦o\-–]|\(?[0-9]{1,3}[.)]|\(?[a-zA-Z]{1,2}[.)]))\t+/u';

        if (1 !== preg_match($pattern, $runs[0]->text, $match)) {
            return [null, $runs];
        }

        $marker = '' !== $match[1] ? $match[1] . '.' : $match[2];
        $first  = $runs[0];
        $runs[0] = new Run(
            substr($first->text, strlen($match[0])),
            $first->bold, $first->italic, $first->underline, $first->strike,
            $first->position, $first->color, $first->highlight, $first->href,
        );

        return [
            self::bullet($marker),
            array_values(array_filter($runs, static fn (Run $run): bool => '' !== $run->text || null !== $run->image)),
        ];
    }

    /**
     * A heading level from type size, for a paragraph no style calls a
     * heading: 24 pt and up is a title, 18 pt a section, 14 pt a subsection.
     *
     * TextEdit, Pages and many a hand-formatted Word file make headings this
     * way, and the viewer does not carry type sizes — so without this a
     * title set in 24 pt reads as a body line in bold. Only for a short
     * paragraph set wholly at that size: one big word in a sentence is
     * emphasis, not a heading.
     *
     * @param ?float $points the smallest size of the paragraph's text
     */
    public static function headingBySize(?float $points, int $length): int
    {
        return match (true) {
            null === $points || $length > 200 || 0 === $length => 0,
            $points >= 24 => 1,
            $points >= 18 => 2,
            $points >= 14 => 3,
            default       => 0,
        };
    }

    private static function letters(int $value, bool $upper): string
    {
        $letters = '';

        for ($n = max(1, $value); $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(97 + (($n - 1) % 26)) . $letters;
        }

        return true === $upper ? strtoupper($letters) : $letters;
    }

    private static function roman(int $value): string
    {
        $numerals = ['M' => 1000, 'CM' => 900, 'D' => 500, 'CD' => 400, 'C' => 100, 'XC' => 90,
            'L' => 50, 'XL' => 40, 'X' => 10, 'IX' => 9, 'V' => 5, 'IV' => 4, 'I' => 1];
        $roman    = '';
        $value    = max(1, min($value, 3999));

        foreach ($numerals as $numeral => $worth) {
            for (; $value >= $worth; $value -= $worth) {
                $roman .= $numeral;
            }
        }

        return $roman;
    }
}

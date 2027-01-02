<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use NumberFormatter;

/**
 * An Excel number shown the way Excel shows it: a format code applied to the
 * stored value.
 *
 * An .xlsx stores numbers only. A date is a count of days since 1900, 15 %
 * is 0.15, and €1,234.50 is 1234.5 with a format code beside it — so without
 * this a spreadsheet of dates and money reads as a wall of 46021 and
 * 0.15. (OpenDocument stores the displayed text next to the value, which is
 * why OdsReader needs none of this.)
 *
 * WHAT IS COVERED
 * ───────────────
 * The format sections (positive; negative; zero; text), conditions and
 * colours stripped; dates and times in every token Excel has, elapsed hours
 * (`[h]:mm`), month and day names in the reader's language; percentages;
 * decimals, optional digits and thousands separators; currency symbols from
 * `[$€-407]`; quoted and escaped literals; scientific notation. Fractions
 * (`# ?/?`) fall back to General — they are rare in mail and get it wrong in
 * a way that is easy to see.
 *
 * Decimal and grouping marks are the reader's, not the file's. Excel does the
 * same: a format code says "a decimal point here" and the machine's locale
 * decides what it looks like, so a German reader sees 1.234,50 from the same
 * file an English one sees as 1,234.50.
 *
 * Built-in format 14 is "the short date of the machine" and is drawn in the
 * reader's short date, with a four-digit year.
 */
final class ExcelNumberFormat
{
    /** Excel's built-in format ids that have a fixed code. */
    private const array BUILT_IN = [
        0 => 'General', 1 => '0', 2 => '0.00', 3 => '#,##0', 4 => '#,##0.00', 9 => '0%', 10 => '0.00%',
        11 => '0.00E+00', 12 => '# ?/?', 13 => '# ??/??', 15 => 'd-mmm-yy', 16 => 'd-mmm', 17 => 'mmm-yy',
        18 => 'h:mm AM/PM', 19 => 'h:mm:ss AM/PM', 20 => 'h:mm', 21 => 'h:mm:ss', 37 => '#,##0 ;(#,##0)',
        38 => '#,##0 ;[Red](#,##0)', 39 => '#,##0.00;(#,##0.00)', 40 => '#,##0.00;[Red](#,##0.00)',
        45 => 'mm:ss', 46 => '[h]:mm:ss', 47 => 'mm:ss.0', 48 => '##0.0E+0', 49 => '@',
    ];

    private string $decimal;
    private string $grouping;
    private string $shortDate;

    public function __construct(
        private readonly string $locale,
        private readonly bool   $date1904 = false,
    ) {
        $numbers         = new NumberFormatter($locale, NumberFormatter::DECIMAL);
        $this->decimal   = $numbers->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        $this->grouping  = $numbers->getSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL);
        $short           = (new IntlDateFormatter($locale, IntlDateFormatter::SHORT, IntlDateFormatter::NONE, 'UTC'))->getPattern();
        // A two-digit year is the one thing about the short date nobody
        // reading a spreadsheet wants.
        $this->shortDate = (string) preg_replace('/(?<!y)yy(?!y)/', 'yyyy', $short);
    }

    /** The code for a built-in id, or null for one that is the locale's (14, 22) or unknown. */
    public static function builtIn(int $id): ?string
    {
        return self::BUILT_IN[$id] ?? null;
    }

    /**
     * The value as displayed. $id is the numFmtId when the code is a
     * built-in one the file did not spell out, for 14 and 22.
     */
    public function format(float $value, ?string $code, ?int $id = null): string
    {
        if (14 === $id || 22 === $id) {
            $date = $this->toDate($value);

            if (null === $date) {
                return $this->general($value);
            }

            $pattern = 14 === $id ? $this->shortDate : $this->shortDate . ' HH:mm';

            return (string) IntlDateFormatter::formatObject($date, $pattern, $this->locale);
        }

        $code = trim((string) $code);

        if ('' === $code || 0 === strcasecmp($code, 'General')) {
            return $this->general($value);
        }

        [$section, $value, $signed] = $this->section($code, $value);
        $plain = $this->strip($section);

        if ('' === trim($plain) || 0 === strcasecmp(trim($plain), 'General')) {
            return (true === $signed && $value < 0 ? '-' : '') . $this->general(abs($value));
        }

        // Fractional seconds (`ss.0`) are the one place a date has a 0 in it.
        $probe = (string) preg_replace('/[sS]+\.0+/', 's', self::withoutLiterals($plain));

        if (1 === preg_match('/[yYdDhHsSmM]/', $probe) && 0 === preg_match('/[0#?]/', $probe)) {
            return $this->date($value, $plain) ?? $this->general($value);
        }

        if (1 === preg_match('/[eE][+-]/', $plain)) {
            return $this->scientific($value, $plain);
        }

        if (true === str_contains(self::withoutLiterals($plain), '/')) {
            return $this->general($value);
        }

        return $this->number($value, $plain, $signed);
    }

    // ── Sections ────────────────────────────────────────────────────────────

    /**
     * The section of the code that applies, and the value to draw with it.
     * With a negative section the value is drawn unsigned, and the section
     * carries whatever sign or brackets it wants.
     *
     * @return array{string, float, bool} section, value, whether the sign is still the number's
     */
    private function section(string $code, float $value): array
    {
        $sections = self::split($code);

        return match (true) {
            1 === count($sections)            => [$sections[0], $value, true],
            $value > 0                        => [$sections[0], $value, false],
            $value < 0                        => [$sections[1], abs($value), false],
            count($sections) >= 3             => [$sections[2], $value, false],
            default                           => [$sections[0], $value, false],
        };
    }

    /** @return list<string> the code cut at every `;` outside quotes, brackets and escapes */
    private static function split(string $code): array
    {
        $sections = [];
        $current  = '';
        $length   = strlen($code);

        for ($i = 0; $i < $length; ++$i) {
            $char = $code[$i];

            if ('\\' === $char && $i + 1 < $length) {
                $current .= $char . $code[++$i];
            } elseif ('"' === $char) {
                $end      = strpos($code, '"', $i + 1);
                $end      = false === $end ? $length - 1 : $end;
                $current .= substr($code, $i, $end - $i + 1);
                $i        = $end;
            } elseif ('[' === $char) {
                $end      = strpos($code, ']', $i + 1);
                $end      = false === $end ? $length - 1 : $end;
                $current .= substr($code, $i, $end - $i + 1);
                $i        = $end;
            } elseif (';' === $char) {
                $sections[] = $current;
                $current    = '';
            } else {
                $current .= $char;
            }
        }

        $sections[] = $current;

        return $sections;
    }

    /**
     * The section without what only Excel acts on: colours, conditions,
     * locale tags. A currency tag `[$€-407]` leaves its symbol behind as a
     * quoted literal; an elapsed-time bracket (`[h]`) is kept.
     */
    private function strip(string $section): string
    {
        return (string) preg_replace_callback('/\[([^\]]*)\]/', static function (array $match): string {
            $inside = $match[1];

            if (1 === preg_match('/^(h+|m+|s+)$/i', $inside)) {
                return $match[0];
            }

            if (true === str_starts_with($inside, '$')) {
                $symbol = explode('-', substr($inside, 1), 2)[0];

                return '' === $symbol ? '' : '"' . $symbol . '"';
            }

            return '';
        }, $section);
    }

    /** The section with quoted and escaped literals removed, for asking what kind it is. */
    private static function withoutLiterals(string $section): string
    {
        return (string) preg_replace(['/"[^"]*"/', '/\\\\./', '/[_*]./'], '', $section);
    }

    // ── Numbers ─────────────────────────────────────────────────────────────

    private function number(float $value, string $section, bool $signed): string
    {
        $bare = self::withoutLiterals($section);

        if (true === str_contains($bare, '%')) {
            $value *= 100;
        }

        // The digit pattern is the stretch from the first placeholder to the
        // last; everything around it is literal text.
        if (1 !== preg_match('/[0#?][0#?,.]*[0#?]|[0#?]/', $bare, $match)) {
            return $this->literals($section, '');
        }

        $pattern  = $match[0];
        $trailing = strlen($pattern) - strlen(rtrim($pattern, ','));
        $pattern  = rtrim($pattern, ',');
        $value   /= 1000 ** $trailing;

        [$integerPart, $decimalPart] = array_pad(explode('.', $pattern, 2), 2, '');
        $decimals    = strlen((string) preg_replace('/[^0#?]/', '', $decimalPart));
        $minDecimals = strlen(rtrim((string) preg_replace('/[^0#?]/', '', $decimalPart), '#'));
        $minInteger  = substr_count($integerPart, '0');
        $grouped     = true === str_contains($integerPart, ',');

        $rounded = round(abs($value), $decimals);
        $text    = number_format($rounded, $decimals, '.', '');
        [$whole, $fraction] = array_pad(explode('.', $text, 2), 2, '');

        // Optional decimals (#) drop their trailing zeros; required ones (0) stay.
        while (strlen($fraction) > $minDecimals && str_ends_with($fraction, '0')) {
            $fraction = substr($fraction, 0, -1);
        }

        if ('0' === $whole && 0 === $minInteger) {
            $whole = '';
        } else {
            $whole = str_pad($whole, $minInteger, '0', STR_PAD_LEFT);
        }

        if (true === $grouped && '' !== $whole) {
            $whole = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', "\x01", $whole);
        }

        $number = str_replace("\x01", $this->grouping, $whole) . ('' === $fraction ? '' : $this->decimal . $fraction);

        if (true === $signed && $value < 0 && 0.0 !== $rounded) {
            $number = '-' . $number;
        }

        return $this->literals($section, $number, $pattern);
    }

    private function scientific(float $value, string $section): string
    {
        $bare     = self::withoutLiterals($section);
        $mantissa = (string) strstr($bare, 'E', true) ?: (string) strstr($bare, 'e', true);
        $decimals = true === str_contains($mantissa, '.') ? strlen((string) preg_replace('/[^0#?]/', '', explode('.', $mantissa, 2)[1])) : 0;
        $text     = sprintf('%.' . $decimals . 'E', $value);
        [$m, $e]  = explode('E', $text);
        $exponent = (int) $e;

        return str_replace('.', $this->decimal, $m) . 'E' . ($exponent < 0 ? '-' : '+') . sprintf('%02d', abs($exponent));
    }

    /**
     * Excel's General: an integer as one, anything else to at most ten
     * significant digits, and very large or very small numbers in
     * scientific notation.
     */
    public function general(float $value): string
    {
        if (0.0 === $value) {
            return '0';
        }

        $abs = abs($value);

        if ($abs >= 1e11 || $abs < 1e-9) {
            [$m, $e] = explode('E', sprintf('%.5E', $value));

            return str_replace('.', $this->decimal, rtrim(rtrim($m, '0'), '.')) . 'E' . ((int) $e < 0 ? '-' : '+') . sprintf('%02d', abs((int) $e));
        }

        $digits   = $abs >= 1 ? (int) floor(log10($abs)) + 1 : 0;
        $decimals = max(0, 10 - $digits);
        $text     = number_format($value, $decimals, '.', '');
        $text     = true === str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;

        return '-0' === $text ? '0' : str_replace('.', $this->decimal, $text);
    }

    /**
     * The section with its digit pattern replaced by the number, literals
     * written out: quoted text as is, `\x` as x, `_x` as a space (Excel's
     * "leave room for an x"), `*x` as nothing (a fill to the cell's width).
     */
    private function literals(string $section, string $number, ?string $pattern = null): string
    {
        $out    = '';
        $placed = false;
        $length = strlen($section);

        for ($i = 0; $i < $length; ++$i) {
            $char = $section[$i];

            if ('"' === $char) {
                $end  = strpos($section, '"', $i + 1);
                $end  = false === $end ? $length : $end;
                $out .= substr($section, $i + 1, $end - $i - 1);
                $i    = $end;
            } elseif ('\\' === $char) {
                $out .= $section[++$i] ?? '';
            } elseif ('_' === $char) {
                $out .= ' ';
                ++$i;
            } elseif ('*' === $char) {
                ++$i;
            } elseif (null !== $pattern && false === $placed && str_starts_with(substr($section, $i), $pattern)) {
                $out   .= $number;
                $placed = true;
                $i     += strlen($pattern) - 1;
            } elseif ('%' === $char || false === str_contains('0#?,.', $char) || null === $pattern) {
                $out .= '@' === $char ? '' : $char;
            }
        }

        return trim(false === $placed ? $out . $number : $out);
    }

    // ── Dates ───────────────────────────────────────────────────────────────

    /** The serial as a date and time, or null for one Excel would not draw. */
    public function toDate(float $serial): ?DateTimeImmutable
    {
        if ($serial < 0 || $serial > 2958465) {
            return null;
        }

        $days    = (int) floor($serial);
        $seconds = (int) round(($serial - $days) * 86400);

        if (86400 === $seconds) {
            ++$days;
            $seconds = 0;
        }

        if (true === $this->date1904) {
            $base = new DateTimeImmutable('1904-01-01', new DateTimeZone('UTC'));
        } else {
            // Excel counts a 29 February 1900 that never was (Lotus 1-2-3's
            // bug, kept for compatibility), so from day 61 on everything is
            // one day later than the calendar says; day 60 itself has no
            // real date and is shown as the 28th.
            $base = new DateTimeImmutable('1899-12-31', new DateTimeZone('UTC'));
            $days = $days >= 61 ? $days - 1 : ($days > 59 ? 59 : $days);
        }

        return $base->add(new DateInterval(sprintf('P%dDT%dS', $days, $seconds)));
    }

    private function date(float $serial, string $section): ?string
    {
        $date = $this->toDate($serial);

        if (null === $date) {
            return null;
        }

        $tokens = $this->dateTokens($section);
        $ampm   = false;

        foreach ($tokens as [$kind]) {
            $ampm = $ampm || 'ampm' === $kind;
        }

        $out = '';

        foreach ($tokens as $index => [$kind, $text]) {
            $out .= match ($kind) {
                'literal' => $text,
                'ampm'    => $this->meridiem($date, $text),
                'elapsed' => $this->elapsed($serial, $text),
                default   => $this->datePart($date, $text, $ampm, $this->isMinute($tokens, $index)),
            };
        }

        return $out;
    }

    /**
     * The section as date tokens and literal text.
     *
     * @return list<array{string, string}>
     */
    private function dateTokens(string $section): array
    {
        $tokens = [];
        $length = strlen($section);

        for ($i = 0; $i < $length;) {
            $rest = substr($section, $i);

            if (1 === preg_match('/^"([^"]*)"?/', $rest, $m) || 1 === preg_match('/^\\\\(.)/s', $rest, $m)) {
                $tokens[] = ['literal', $m[1]];
                $i       += strlen($m[0]);
            } elseif (1 === preg_match('/^\[(h+|m+|s+)\]/i', $rest, $m)) {
                $tokens[] = ['elapsed', strtolower($m[1])];
                $i       += strlen($m[0]);
            } elseif (1 === preg_match('#^(AM/PM|A/P)#i', $rest, $m)) {
                $tokens[] = ['ampm', $m[1]];
                $i       += strlen($m[0]);
            } elseif (1 === preg_match('/^(y+|m+|d+|h+|s+(\.0+)?)/i', $rest, $m)) {
                $tokens[] = ['part', $m[0]];
                $i       += strlen($m[0]);
            } elseif (1 === preg_match('/^[_*]./', $rest, $m)) {
                $tokens[] = ['literal', '_' === $m[0][0] ? ' ' : ''];
                $i       += 2;
            } else {
                $tokens[] = ['literal', $section[$i]];
                ++$i;
            }
        }

        return $tokens;
    }

    /**
     * Whether an `m`/`mm` token means minutes: it does right after an hour
     * or right before a second, with only literals between.
     *
     * @param list<array{string, string}> $tokens
     */
    private function isMinute(array $tokens, int $index): bool
    {
        $text = strtolower($tokens[$index][1]);

        if ('m' !== $text && 'mm' !== $text) {
            return false;
        }

        for ($i = $index - 1; $i >= 0; --$i) {
            if ('literal' !== $tokens[$i][0]) {
                $previous = strtolower($tokens[$i][1]);

                if (str_starts_with($previous, 'h')) {
                    return true;
                }

                break;
            }
        }

        for ($i = $index + 1, $n = count($tokens); $i < $n; ++$i) {
            if ('literal' !== $tokens[$i][0]) {
                return str_starts_with(strtolower($tokens[$i][1]), 's');
            }
        }

        return false;
    }

    private function datePart(DateTimeImmutable $date, string $token, bool $ampm, bool $minute): string
    {
        $lower = strtolower($token);

        if (true === $minute) {
            return 'mm' === $lower ? $date->format('i') : (string) (int) $date->format('i');
        }

        if (str_starts_with($lower, 's')) {
            $seconds = 'ss' === substr($lower, 0, 2) ? $date->format('s') : (string) (int) $date->format('s');
            $digits  = strlen($lower) - strlen(rtrim($lower, '0'));

            return $seconds . (str_contains($lower, '.') ? $this->decimal . str_repeat('0', $digits) : '');
        }

        return match (true) {
            str_starts_with($lower, 'yyy') => $date->format('Y'),
            str_starts_with($lower, 'y')   => $date->format('y'),
            'mmmmm' === $lower             => mb_substr($this->intl($date, 'LLLL'), 0, 1),
            'mmmm' === $lower              => $this->intl($date, 'LLLL'),
            'mmm' === $lower               => rtrim($this->intl($date, 'LLL'), '.'),
            'mm' === $lower                => $date->format('m'),
            'm' === $lower                 => $date->format('n'),
            'dddd' === $lower, strlen($lower) > 4 && str_starts_with($lower, 'd') => $this->intl($date, 'EEEE'),
            'ddd' === $lower               => rtrim($this->intl($date, 'EEE'), '.'),
            'dd' === $lower                => $date->format('d'),
            'd' === $lower                 => $date->format('j'),
            'hh' === $lower                => true === $ampm ? $date->format('h') : $date->format('H'),
            str_starts_with($lower, 'h')   => true === $ampm ? $date->format('g') : $date->format('G'),
            default                        => $token,
        };
    }

    private function meridiem(DateTimeImmutable $date, string $token): string
    {
        $pm = (int) $date->format('G') >= 12;

        if (5 === strlen($token)) {
            return true === $pm ? 'PM' : 'AM';
        }

        $letter = true === $pm ? 'P' : 'A';

        return ctype_lower($token[0]) ? strtolower($letter) : $letter;
    }

    /** `[h]`, `[mm]`, `[ss]`: the whole duration in that unit, not the clock's. */
    private function elapsed(float $serial, string $unit): string
    {
        $seconds = (int) round($serial * 86400);
        $value   = match ($unit[0]) {
            'h'     => intdiv($seconds, 3600),
            'm'     => intdiv($seconds, 60),
            default => $seconds,
        };

        return str_pad((string) $value, strlen($unit), '0', STR_PAD_LEFT);
    }

    private function intl(DateTimeImmutable $date, string $pattern): string
    {
        return (string) IntlDateFormatter::formatObject($date, $pattern, $this->locale);
    }
}

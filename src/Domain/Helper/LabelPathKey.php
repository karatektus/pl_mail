<?php

declare(strict_types=1);

namespace App\Domain\Helper;

use Normalizer;

/**
 * When two labels' paths count as the same one (#1347): the whole path, each
 * segment in Unicode NFC and case-folded.
 *
 * The whole path, so Work/Invoices and Home/Invoices stay two. NFC, because an
 * IMAP server may send a name decomposed (NFD) that another sends composed,
 * and the two look alike on screen. Case folding rather than lower-casing,
 * because folding is what Unicode defines for comparing without case: "ß" and
 * "SS", or the Greek final sigma, compare equal folded and not lowered.
 *
 * In PHP and nowhere else. A Postgres lower() beside it would disagree with
 * this on exactly the characters above, and the sidebar would then count a
 * row one way and open it another — so nothing is grouped in SQL; the rows
 * are grouped here, and the counts are asked for by label id.
 */
final class LabelPathKey
{
    public static function of(string $path): string
    {
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            $normal     = Normalizer::normalize($segment, Normalizer::FORM_C);
            $segments[] = mb_convert_case(false === $normal ? $segment : $normal, MB_CASE_FOLD, 'UTF-8');
        }

        return implode('/', $segments);
    }
}

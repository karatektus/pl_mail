<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\Helper\CharsetHelper;

/**
 * A text attachment's bytes as UTF-8, for the text and CSV readers.
 *
 * A byte-order mark decides first, because it is the one thing in a text
 * file that cannot be a coincidence; Excel's "Unicode text" export is UTF-16
 * with one, and reading it as anything else shows every other character as a
 * gap. Without a mark the part's declared charset decides through
 * CharsetHelper::toUtf8(), which already knows how mail lies about charsets
 * (UTF-8 under a latin-1 label, cp1252 under us-ascii). With neither, UTF-16
 * is still recognised by its zero bytes, which no 8-bit text has.
 *
 * Only the head of a long file is read: past MAX_BYTES the viewer says it is
 * showing the beginning, and the download has the rest. The cut is moved back
 * to a line end so the last line shown is a whole one.
 */
final class TextFile
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    /**
     * @return array{text: string, truncated: bool}
     *
     * @throws UnreadableDocument
     */
    public static function read(string $path, ?string $contentType, int $max = self::MAX_BYTES): array
    {
        $size  = @filesize($path);
        $bytes = @file_get_contents($path, false, null, 0, $max);

        if (false === $bytes || false === $size) {
            throw new UnreadableDocument('Text file did not read.');
        }

        $truncated = $size > $max;

        if (true === $truncated) {
            $cut   = strrpos($bytes, "\n");
            $bytes = false !== $cut && $cut > $max / 2 ? substr($bytes, 0, $cut) : $bytes;
        }

        return ['text' => self::decode($bytes, CharsetHelper::charsetFromContentType($contentType)), 'truncated' => $truncated];
    }

    public static function decode(string $bytes, ?string $charset): string
    {
        $utf16 = match (true) {
            str_starts_with($bytes, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($bytes, "\xFE\xFF") => 'UTF-16BE',
            default => null,
        };

        if (null !== $utf16) {
            return CharsetHelper::ensureUtf8((string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', $utf16));
        }

        if (true === str_starts_with($bytes, "\xEF\xBB\xBF")) {
            return CharsetHelper::ensureUtf8(substr($bytes, 3));
        }

        $guess = self::utf16ByZeros($bytes);

        if (null !== $guess) {
            return CharsetHelper::ensureUtf8((string) mb_convert_encoding($bytes, 'UTF-8', $guess));
        }

        return CharsetHelper::toUtf8($bytes, $charset);
    }

    /**
     * UTF-16 without a mark: in Latin text every other byte is zero, on the
     * even offsets for big-endian and the odd ones for little-endian. Asked
     * of the first kilobyte, and only when a third of its pairs agree — 8-bit
     * text has no zero bytes at all.
     */
    private static function utf16ByZeros(string $bytes): ?string
    {
        $head  = substr($bytes, 0, 1024);
        $pairs = intdiv(strlen($head), 2);

        if (0 === $pairs || false === str_contains($head, "\0")) {
            return null;
        }

        $even = 0;
        $odd  = 0;

        for ($i = 0; $i + 1 < strlen($head); $i += 2) {
            $even += "\0" === $head[$i] ? 1 : 0;
            $odd  += "\0" === $head[$i + 1] ? 1 : 0;
        }

        return match (true) {
            $odd > $pairs / 3 && $even < $pairs / 10 => 'UTF-16LE',
            $even > $pairs / 3 && $odd < $pairs / 10 => 'UTF-16BE',
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\ArchiveListing;
use DateTimeImmutable;

/**
 * A tar archive's listing, plain (.tar) or gzip-compressed (.tar.gz, .tgz).
 *
 * NO TABLE OF CONTENTS
 * ────────────────────
 * Unlike zip, tar has no index: it is a run of 512-byte headers, each
 * followed by its file's bytes, and the only way to find the next header is
 * to step past the bytes before it. In a plain tar that is a seek — free,
 * however large the archive. In a .tar.gz it is not: gzip cannot seek, so
 * stepping past a file means decompressing it and throwing the result away.
 *
 * That is what the budget is for. Before a step would pass MAX_UNPACKED
 * bytes of tar stream, or past MAX_HEADERS entries, the reader stops and the listing says it is
 * incomplete; a "tar bomb" — a small .tar.gz that unpacks to terabytes —
 * costs a few seconds and nothing else. Nothing is written anywhere: the
 * decompressed bytes go nowhere.
 *
 * WHICH TAR
 * ─────────
 * Every tar a person is likely to mail: the old V7 layout, POSIX ustar (with
 * its 155-byte name prefix), GNU's long-name and long-link records (`L`,
 * `K`), sizes past 8 GB in GNU's base-256 form, and PAX extended headers
 * (`x`), whose `path`, `size` and `mtime` override the header after them —
 * which is how macOS's and modern GNU tar write long or non-ASCII names.
 * Global PAX headers (`g`) are skipped. Symbolic and hard links are listed
 * as the files they look like, with no size.
 *
 * .tar.bz2 and .tar.xz are not read: PHP needs an extension for each,
 * and the image has neither.
 */
final class TarReader
{
    /** How much tar stream a .tar.gz may decompress before the reader stops. */
    public const int MAX_UNPACKED = 512 * 1024 * 1024;

    /** How many headers it reads before it stops, small files or not. */
    private const int MAX_HEADERS = 100_000;

    private const int BLOCK = 512;

    public function __construct(
        private readonly int $maxEntries,
        private readonly int $maxUnpacked = self::MAX_UNPACKED,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path): ArchiveListing
    {
        $stream = TarStream::open($path, $this->maxUnpacked);
        $tree   = new ArchiveTree($this->maxEntries);

        try {
            $complete = $this->walk($stream, $tree);
        } finally {
            $stream->close();
        }

        return $tree->listing($complete);
    }

    /** @return bool whether the walk reached the archive's end */
    private function walk(TarStream $stream, ArchiveTree $tree): bool
    {
        /** @var array<string, string> $pax overrides for the next entry */
        $pax      = [];
        $longName = null;
        $headers  = 0;
        $first    = true;

        while (true) {
            if (++$headers > self::MAX_HEADERS) {
                return false;
            }

            $header = $stream->read(self::BLOCK);

            // The end: two zero blocks, though plenty of writers stop after
            // one, or simply stop.
            if (self::BLOCK !== strlen($header) || '' === trim($header, "\0")) {
                if (true === $first) {
                    throw new UnreadableDocument('Not a tar archive.');
                }

                return true;
            }

            if (false === self::checksumMatches($header)) {
                if (true === $first) {
                    throw new UnreadableDocument('Not a tar archive.');
                }

                // A damaged header mid-way: list what came before it.
                return false;
            }

            $first = false;
            $type  = $header[156];
            $size  = self::number(substr($header, 124, 12));

            if (true === isset($pax['size']) && true === ctype_digit($pax['size'])) {
                $size = (int) $pax['size'];
            }

            $padded = (int) (ceil($size / self::BLOCK) * self::BLOCK);

            // Records that describe the entry after them.
            if ('L' === $type || 'x' === $type || 'X' === $type) {
                $data = $stream->read(min($size, 64 * 1024));

                if (false === $stream->skip($padded - strlen($data))) {
                    return false;
                }

                if ('L' === $type) {
                    $longName = rtrim($data, "\0");
                } else {
                    $pax = self::pax($data);
                }

                continue;
            }

            if ('K' === $type || 'g' === $type || 'V' === $type) {
                if (false === $stream->skip($padded)) {
                    return false;
                }

                continue;
            }

            $name = $pax['path'] ?? $longName ?? self::name($header);
            $time = isset($pax['mtime']) ? (int) (float) $pax['mtime'] : self::number(substr($header, 136, 12));

            $modified = 0 < $time ? (new DateTimeImmutable())->setTimestamp($time) : null;

            if ('5' === $type || (true === str_ends_with($name, '/') && 0 === $size)) {
                $tree->addFolder($name);
            } elseif (true === in_array($type, ['0', "\0", '7', '1', '2', 'S'], true)) {
                // A link has no bytes of its own (`1`, `2`): listed, size 0.
                // `S` is GNU's sparse file, whose stored bytes are fewer than
                // its real size; the header's size is what is stored.
                $tree->addFile($name, true === in_array($type, ['1', '2'], true) ? 0 : $size, $modified);
            }

            // Devices, FIFOs and anything unknown are skipped, their bytes
            // with them.
            if ('1' !== $type && '2' !== $type && '5' !== $type && false === $stream->skip($padded)) {
                return false;
            }

            $pax      = [];
            $longName = null;
        }
    }

    /** The name, joined to the ustar prefix when the header has one. */
    private static function name(string $header): string
    {
        $name = self::field(substr($header, 0, 100));

        if (true === str_starts_with(substr($header, 257, 5), 'ustar')) {
            $prefix = self::field(substr($header, 345, 155));

            if ('' !== $prefix) {
                $name = $prefix . '/' . $name;
            }
        }

        return $name;
    }

    private static function field(string $raw): string
    {
        $end = strpos($raw, "\0");

        return false === $end ? $raw : substr($raw, 0, $end);
    }

    /**
     * A numeric field: octal digits, or GNU's base-256 form (the top bit of
     * the first byte set) for values octal cannot hold.
     */
    private static function number(string $raw): int
    {
        if ('' !== $raw && 0 !== (ord($raw[0]) & 0x80)) {
            $value = ord($raw[0]) & 0x7F;

            for ($i = 1, $n = strlen($raw); $i < $n && $value < PHP_INT_MAX >> 8; ++$i) {
                $value = ($value << 8) | ord($raw[$i]);
            }

            return $value;
        }

        $digits = trim(self::field($raw), " \0");

        return 1 === preg_match('/^[0-7]+$/', $digits) ? (int) octdec($digits) : 0;
    }

    /**
     * The header's checksum: the byte sum of the header with the checksum
     * field read as spaces. Some old writers summed signed bytes; both are
     * accepted.
     */
    private static function checksumMatches(string $header): bool
    {
        $stored = self::number(substr($header, 148, 8));
        $blank  = substr($header, 0, 148) . '        ' . substr($header, 156);

        $unsigned = array_sum(unpack('C*', $blank) ?: []);
        $signed   = array_sum(unpack('c*', $blank) ?: []);

        return $stored === $unsigned || $stored === $signed;
    }

    /**
     * A PAX record set: "<length> <key>=<value>\n", repeated.
     *
     * @return array<string, string>
     */
    private static function pax(string $data): array
    {
        $records = [];
        $offset  = 0;
        $length  = strlen($data);

        while ($offset < $length) {
            $space = strpos($data, ' ', $offset);

            if (false === $space) {
                break;
            }

            $size = (int) substr($data, $offset, $space - $offset);

            if ($size <= 0 || $offset + $size > $length) {
                break;
            }

            $record = substr($data, $space + 1, $size - ($space - $offset) - 2);
            $equals = strpos($record, '=');

            if (false !== $equals) {
                $records[substr($record, 0, $equals)] = substr($record, $equals + 1);
            }

            $offset += $size;
        }

        return $records;
    }
}

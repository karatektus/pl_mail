<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\ArchiveListing;
use DateTimeImmutable;

/**
 * A RAR archive's listing, RAR 5 or the older RAR 4 (1.5–4.x) layout.
 *
 * NOTHING IS DECOMPRESSED
 * ───────────────────────
 * RAR keeps a header in front of every file, uncompressed, with the file's
 * name, size and date; the reader hops from header to header, seeking past
 * the packed data between them. No decompressor is involved — RAR's is not
 * free to reimplement, and listing does not need one. The format of the
 * headers is published by RARLAB (the RAR 5 "technote", and the RAR 4
 * layout in unrar's documentation).
 *
 * An archive made with "encrypt file names" encrypts the headers too, and
 * then there is nothing to read without the password: the listing is empty
 * and marked password-protected. Files encrypted without that option list
 * as usual, each marked.
 *
 * MULTI-PART ARCHIVES
 * ───────────────────
 * Each part (.part1.rar, .part2.rar) is read on its own, so a part lists
 * the files that start or continue in it. A file split across parts is
 * listed in each part it touches, with the size of the whole file.
 *
 * A self-extracting archive (an .exe with the archive after a program)
 * is not looked for; the signature must open the file.
 */
final class RarReader
{
    private const string RAR5 = "Rar!\x1A\x07\x01\x00";
    private const string RAR4 = "Rar!\x1A\x07\x00";

    /** How many headers it reads before it stops. */
    private const int MAX_HEADERS = 100_000;

    /** @var resource */
    private $handle;

    private int $size = 0;

    public function __construct(
        private readonly int $maxEntries,
    ) {
    }

    /** @throws UnreadableDocument */
    public function read(string $path): ArchiveListing
    {
        $handle = @fopen($path, 'rb');

        if (false === $handle) {
            throw new UnreadableDocument('Cannot open file.');
        }

        $this->handle = $handle;
        $this->size   = (int) (fstat($handle)['size'] ?? 0);

        try {
            $signature = (string) fread($handle, 8);
            $tree      = new ArchiveTree($this->maxEntries);

            if (self::RAR5 === $signature) {
                return $this->rar5($tree);
            }

            if (true === str_starts_with($signature, self::RAR4)) {
                fseek($handle, 7);

                return $this->rar4($tree);
            }

            throw new UnreadableDocument('Not a RAR archive.');
        } finally {
            fclose($handle);
        }
    }

    // ── RAR 5 ───────────────────────────────────────────────────────────────
    //
    // A block: CRC32 (4 bytes), header size (vint), then that many bytes of
    // header — type, flags, optional extra-area and data sizes, the type's
    // fields, the extra area — then the data area.

    private function rar5(ArchiveTree $tree): ArchiveListing
    {
        $offset = 8;

        for ($n = 0; $n < self::MAX_HEADERS; ++$n) {
            if ($offset + 5 > $this->size) {
                return $tree->listing();
            }

            fseek($this->handle, $offset + 4);
            $prefix = (string) fread($this->handle, 3);
            $pos    = 0;
            $length = self::vint($prefix, $pos);

            if (null === $length || $length <= 0 || $length > 2 * 1024 * 1024) {
                return $tree->listing(false);
            }

            fseek($this->handle, $offset + 4 + $pos);
            $header = (string) fread($this->handle, $length);

            if (strlen($header) !== $length) {
                return $tree->listing(false);
            }

            $p     = 0;
            $type  = self::vint($header, $p);
            $flags = self::vint($header, $p) ?? 0;
            $extra = 0 !== ($flags & 0x01) ? (self::vint($header, $p) ?? 0) : 0;
            $data  = 0 !== ($flags & 0x02) ? (self::vint($header, $p) ?? 0) : 0;

            switch ($type) {
                case 4: // archive encryption header: the rest is unreadable
                    return $tree->listing(true, true);

                case 5: // end of archive
                    return $tree->listing();

                case 2: // file
                    $this->rar5File($tree, $header, $p, $length - $extra);

                    break;
            }

            $offset += 4 + $pos + $length + $data;
        }

        return $tree->listing(false);
    }

    private function rar5File(ArchiveTree $tree, string $header, int $p, int $extraStart): void
    {
        $fileFlags = self::vint($header, $p) ?? 0;
        $unpacked  = self::vint($header, $p) ?? 0;
        self::vint($header, $p); // attributes
        $mtime = null;

        if (0 !== ($fileFlags & 0x02)) {
            $mtime = self::u32($header, $p);
            $p += 4;
        }

        if (0 !== ($fileFlags & 0x04)) {
            $p += 4; // CRC32
        }

        self::vint($header, $p); // compression
        self::vint($header, $p); // host OS
        $nameLength = self::vint($header, $p) ?? 0;
        $name       = substr($header, $p, $nameLength);
        $encrypted  = false;

        // Extra records: size (vint, from the type on), type (vint), data.
        // 1 is file encryption; 3 a time record, when the date is not in
        // the fixed field.
        $e = $extraStart;

        while ($e < strlen($header)) {
            $start = $e;
            $size  = self::vint($header, $e);

            if (null === $size || $size <= 0) {
                break;
            }

            $next   = $e + $size;
            $record = self::vint($header, $e);

            if (1 === $record) {
                $encrypted = true;
            } elseif (3 === $record && null === $mtime) {
                $timeFlags = self::vint($header, $e) ?? 0;

                if (0 !== ($timeFlags & 0x02)) {
                    $mtime = 0 !== ($timeFlags & 0x01)
                        ? self::u32($header, $e)
                        : self::fileTime(substr($header, $e, 8));
                }
            }

            $e = $next > $start ? $next : strlen($header);
        }

        $modified = null !== $mtime && $mtime > 0 ? (new DateTimeImmutable())->setTimestamp($mtime) : null;

        if (0 !== ($fileFlags & 0x01)) {
            $tree->addFolder($name);
        } else {
            $tree->addFile($name, 0 !== ($fileFlags & 0x08) ? 0 : $unpacked, $modified, $encrypted);
        }
    }

    // ── RAR 4 ───────────────────────────────────────────────────────────────
    //
    // A block: CRC16, type (1 byte), flags (2), header size (2), and with
    // flag 0x8000 a 4-byte data size. A file block always has data: its
    // packed size, in the file header.

    private function rar4(ArchiveTree $tree): ArchiveListing
    {
        $offset = 7;

        for ($n = 0; $n < self::MAX_HEADERS; ++$n) {
            if ($offset + 7 > $this->size) {
                return $tree->listing();
            }

            fseek($this->handle, $offset);
            $base = (string) fread($this->handle, 7);

            if (7 !== strlen($base)) {
                return $tree->listing();
            }

            $type   = ord($base[2]);
            $flags  = self::u16($base, 3);
            $length = self::u16($base, 5);

            if ($length < 7) {
                return $tree->listing(false);
            }

            $header = $length > 7 ? $base . (string) fread($this->handle, $length - 7) : $base;
            $data   = 0 !== ($flags & 0x8000) && strlen($header) >= 11 ? self::u32($header, 7) : 0;

            if (0x73 === $type && 0 !== ($flags & 0x0080)) {
                // Main header with "block headers are encrypted".
                return $tree->listing(true, true);
            }

            if (0x7B === $type) {
                return $tree->listing();
            }

            if (0x74 === $type && strlen($header) >= 32) {
                $data = $this->rar4File($tree, $header, $flags);
            }

            $offset += $length + $data;
        }

        return $tree->listing(false);
    }

    /** Reads one file header and returns its packed size, to skip. */
    private function rar4File(ArchiveTree $tree, string $header, int $flags): int
    {
        $packed   = self::u32($header, 7);
        $unpacked = self::u32($header, 11);
        $dosTime  = self::u32($header, 20);
        $nameSize = self::u16($header, 26);
        $p        = 32;

        if (0 !== ($flags & 0x0100) && strlen($header) >= 40) {
            $packed   += self::u32($header, 32) << 32;
            $unpacked += self::u32($header, 36) << 32;
            $p         = 40;
        }

        $raw  = substr($header, $p, $nameSize);
        $name = self::rar4Name($raw, 0 !== ($flags & 0x0200));

        // The dictionary bits all set mean "directory".
        if (0x00E0 === ($flags & 0x00E0)) {
            $tree->addFolder($name);
        } else {
            $tree->addFile($name, $unpacked, self::dosTime($dosTime), 0 !== ($flags & 0x0004));
        }

        return $packed;
    }

    /**
     * A RAR 4 name. With the Unicode flag it is either plain UTF-8 or an
     * OEM name, a zero byte, and the Unicode name packed against it
     * (unpackUnicode()); without, an OEM name.
     */
    private static function rar4Name(string $raw, bool $unicode): string
    {
        if (false === $unicode) {
            return ArchiveTree::decodeName($raw);
        }

        $zero = strpos($raw, "\0");

        if (false === $zero) {
            return mb_scrub($raw, 'UTF-8');
        }

        $decoded = self::unpackUnicode(substr($raw, 0, $zero), substr($raw, $zero + 1));

        return '' !== $decoded ? $decoded : ArchiveTree::decodeName(substr($raw, 0, $zero));
    }

    /**
     * RAR 4's packed Unicode name: two flag bits per character say whether
     * it is one byte under a shared high byte, a full 16-bit unit, or a run
     * copied from the OEM name (optionally shifted). Ported from unrar's
     * EncodeFileName::Decode.
     */
    private static function unpackUnicode(string $oem, string $packed): string
    {
        $out      = [];
        $in       = 0;
        $length   = strlen($packed);
        $oemSize  = strlen($oem);

        if (0 === $length) {
            return '';
        }

        $high     = ord($packed[$in++]);
        $flags    = 0;
        $flagBits = 0;

        while ($in < $length && count($out) < 1024) {
            if (0 === $flagBits) {
                $flags    = ord($packed[$in++]);
                $flagBits = 8;

                if ($in >= $length) {
                    break;
                }
            }

            switch ($flags >> 6) {
                case 0:
                    $out[] = ord($packed[$in++]);

                    break;

                case 1:
                    $out[] = ord($packed[$in++]) + ($high << 8);

                    break;

                case 2:
                    if ($in + 1 >= $length) {
                        break 2;
                    }

                    $out[] = ord($packed[$in]) + (ord($packed[$in + 1]) << 8);
                    $in   += 2;

                    break;

                default:
                    $run = ord($packed[$in++]);

                    if (0 !== ($run & 0x80)) {
                        if ($in >= $length) {
                            break 2;
                        }

                        $correction = ord($packed[$in++]);

                        for ($run = ($run & 0x7F) + 2; $run > 0 && count($out) < $oemSize; --$run) {
                            $out[] = ((ord($oem[count($out)]) + $correction) & 0xFF) + ($high << 8);
                        }
                    } else {
                        for ($run += 2; $run > 0 && count($out) < $oemSize; --$run) {
                            $out[] = ord($oem[count($out)]);
                        }
                    }
            }

            $flags     = ($flags << 2) & 0xFF;
            $flagBits -= 2;
        }

        if ([] === $out) {
            return '';
        }

        $utf16 = pack('v*', ...$out);

        return mb_scrub((string) mb_convert_encoding($utf16, 'UTF-8', 'UTF-16LE'), 'UTF-8');
    }

    // ── Numbers ─────────────────────────────────────────────────────────────

    /** RAR 5's variable-length integer: 7 bits a byte, low first. */
    private static function vint(string $bytes, int &$pos): ?int
    {
        $value = 0;

        for ($shift = 0; $shift < 63 && $pos < strlen($bytes); $shift += 7) {
            $byte   = ord($bytes[$pos++]);
            $value |= ($byte & 0x7F) << $shift;

            if (0 === ($byte & 0x80)) {
                return $value;
            }
        }

        return null;
    }

    private static function u16(string $bytes, int $pos): int
    {
        return (int) (unpack('v', substr($bytes, $pos, 2) . "\0\0")[1] ?? 0);
    }

    private static function u32(string $bytes, int $pos): int
    {
        return (int) (unpack('V', substr($bytes, $pos, 4) . "\0\0\0\0")[1] ?? 0);
    }

    /** A Windows FILETIME (100 ns since 1601) as a Unix timestamp. */
    private static function fileTime(string $bytes): ?int
    {
        if (8 !== strlen($bytes)) {
            return null;
        }

        $value = (int) (unpack('P', $bytes)[1] ?? 0);

        return intdiv($value, 10_000_000) - 11_644_473_600;
    }

    /**
     * An MS-DOS date and time, as RAR 4 stores it: the packer's local time,
     * with no zone, read in the server's — as libzip does for zip.
     */
    private static function dosTime(int $value): ?DateTimeImmutable
    {
        if (0 === $value) {
            return null;
        }

        $date = sprintf(
            '%04d-%02d-%02d %02d:%02d:%02d',
            (($value >> 25) & 0x7F) + 1980,
            ($value >> 21) & 0x0F,
            ($value >> 16) & 0x1F,
            ($value >> 11) & 0x1F,
            ($value >> 5) & 0x3F,
            ($value & 0x1F) * 2,
        );

        $parsed = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $date);

        return false === $parsed ? null : $parsed;
    }
}

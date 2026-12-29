<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

/**
 * A tar file read forwards, plain or through gzip — whichever the first two
 * bytes say, not the name. `position()` counts tar bytes (decompressed),
 * which is what TarReader's budget is measured in.
 *
 * Skipping in a plain file is a seek. Through gzip it is gzseek(), which
 * decompresses up to the target and discards the output — no faster, but
 * nothing held in memory. So through gzip a skip past `limit` is refused
 * before it starts: one 50 GB file inside a small .tar.gz would otherwise
 * spend the whole budget's worth of time a hundred times over in a single
 * call.
 */
final class TarStream
{
    /** @param resource $handle */
    private function __construct(
        private $handle,
        private readonly bool $compressed,
        private readonly int $limit,
        private int $position = 0,
    ) {
    }

    /** @throws UnreadableDocument */
    public static function open(string $path, int $limit = PHP_INT_MAX): self
    {
        $magic = (string) @file_get_contents($path, false, null, 0, 2);

        if ("\x1F\x8B" === $magic) {
            $handle = @gzopen($path, 'rb');

            if (false === $handle) {
                throw new UnreadableDocument('Cannot open gzip stream.');
            }

            return new self($handle, true, $limit);
        }

        $handle = @fopen($path, 'rb');

        if (false === $handle) {
            throw new UnreadableDocument('Cannot open file.');
        }

        return new self($handle, false, $limit);
    }

    public function position(): int
    {
        return $this->position;
    }

    /** Up to $length bytes; fewer at the end, or when the gzip data is broken. */
    public function read(int $length): string
    {
        if ($length <= 0) {
            return '';
        }

        $data = '';

        // A gzip read can return less than asked before the end; keep going
        // until it gives nothing.
        while (strlen($data) < $length) {
            $chunk = true === $this->compressed
                ? @gzread($this->handle, $length - strlen($data))
                : @fread($this->handle, $length - strlen($data));

            if (false === $chunk || '' === $chunk) {
                break;
            }

            $data .= $chunk;
        }

        $this->position += strlen($data);

        return $data;
    }

    /**
     * Steps $length bytes forward. False, and no step, when through gzip
     * it would pass the limit.
     */
    public function skip(int $length): bool
    {
        if ($length <= 0) {
            return true;
        }

        if (true === $this->compressed && $this->position + $length > $this->limit) {
            return false;
        }

        $this->position += $length;

        if (true === $this->compressed) {
            @gzseek($this->handle, $this->position);
        } else {
            fseek($this->handle, $this->position);
        }

        return true;
    }

    public function close(): void
    {
        true === $this->compressed ? @gzclose($this->handle) : @fclose($this->handle);
    }
}

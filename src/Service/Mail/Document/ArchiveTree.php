<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\ArchiveEntry;
use App\Domain\DTO\Mail\Document\ArchiveListing;
use DateTimeImmutable;

/**
 * Collects the files and folders an archive reader finds and turns them
 * into the listing the viewer draws. Shared by ZipReader, TarReader and
 * RarReader, which differ only in how they find the entries.
 *
 * WHAT IS LEFT OUT OF THE LIST
 * ────────────────────────────
 * The `__MACOSX/` folder and `._` files that macOS adds beside every file —
 * resource forks nobody on the receiving end asked for — and `.DS_Store`.
 * Folders are shown even where the archive has no entry for them (most
 * tools only store files), because a tree reads better than a list of long
 * paths.
 *
 * PATHS
 * ─────
 * Every path is cleaned to plain segments: backslashes (Windows tools, RAR
 * 4) as slashes, no leading slash or `./`, no `.` or `..`, valid UTF-8. An
 * entry named `../../etc/passwd` is listed under that harmless shape rather
 * than as what it claims — nothing is extracted either way.
 *
 * The same path twice (a tar appended to, a file stored again) is listed
 * once, as its last version, which is the one extracting would leave.
 */
final class ArchiveTree
{
    /** @var array<string, array{size: int, modified: ?DateTimeImmutable, encrypted: bool}> */
    private array $files = [];

    /** @var array<string, true> */
    private array $folders = [];

    private int $count = 0;

    private int $size = 0;

    private bool $encrypted = false;

    public function __construct(
        private readonly int $maxEntries,
    ) {
    }

    public function addFolder(string $path): void
    {
        $path = self::clean($path);

        if ('' !== $path && false === self::isJunk($path)) {
            $this->folders[$path] = true;
        }
    }

    public function addFile(string $path, int $size, ?DateTimeImmutable $modified = null, bool $encrypted = false): void
    {
        $path = self::clean($path);

        if ('' === $path || true === self::isJunk($path)) {
            return;
        }

        $this->encrypted = $this->encrypted || $encrypted;

        if (true === isset($this->files[$path])) {
            $this->size               += $size - $this->files[$path]['size'];
            $this->files[$path]['size'] = $size;
            $this->files[$path]['modified']  = $modified;
            $this->files[$path]['encrypted'] = $encrypted;

            return;
        }

        ++$this->count;
        $this->size += max(0, $size);

        if (count($this->files) < $this->maxEntries) {
            $this->files[$path] = ['size' => max(0, $size), 'modified' => $modified, 'encrypted' => $encrypted];
        }
    }

    /**
     * The listing. `complete` is false when the reader stopped before the
     * end of the archive (TarReader's unpack budget), so the totals only
     * count what it got to.
     */
    public function listing(bool $complete = true, bool $encrypted = false): ArchiveListing
    {
        return new ArchiveListing(
            $this->tree(),
            $this->count,
            $this->size,
            $this->encrypted || $encrypted,
            $this->count > count($this->files) || false === $complete,
            $complete,
        );
    }

    /**
     * The files and folders as a flattened tree: within each folder, its
     * folders first, then its files, each group in natural, case-blind
     * order ("file2" before "file10"). A folder that holds nothing but one
     * other folder shares its row with it — "src/main/java" rather than
     * three rows, each indented further — as code hosts show such chains.
     *
     * @return list<ArchiveEntry>
     */
    private function tree(): array
    {
        $root = ['folders' => [], 'files' => []];

        foreach (array_keys($this->folders) as $folder) {
            self::place($root, explode('/', (string) $folder), null);
        }

        foreach ($this->files as $path => $file) {
            self::place($root, explode('/', (string) $path), $file);
        }

        return self::flatten($root, '', 0);
    }

    /**
     * @param array<string, mixed>                                                 $node
     * @param list<string>                                                         $parts
     * @param array{size: int, modified: ?DateTimeImmutable, encrypted: bool}|null $file
     */
    private static function place(array &$node, array $parts, ?array $file): void
    {
        $name = array_shift($parts);

        if (null === $name) {
            return;
        }

        if ([] === $parts && null !== $file) {
            $node['files'][$name] = $file;

            return;
        }

        $node['folders'][$name] ??= ['folders' => [], 'files' => []];
        self::place($node['folders'][$name], $parts, $file);
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return list<ArchiveEntry>
     */
    private static function flatten(array $node, string $prefix, int $depth): array
    {
        $entries = [];
        $folders = $node['folders'];
        $files   = $node['files'];

        uksort($folders, 'strnatcasecmp');
        uksort($files, 'strnatcasecmp');

        foreach ($folders as $name => $child) {
            $name = (string) $name;

            while ([] === $child['files'] && 1 === count($child['folders'])) {
                $inner = (string) array_key_first($child['folders']);
                $name .= '/' . $inner;
                $child = $child['folders'][$inner];
            }

            $entries[] = new ArchiveEntry($prefix . $name . '/', $name, $depth, true);
            array_push($entries, ...self::flatten($child, $prefix . $name . '/', $depth + 1));
        }

        foreach ($files as $name => $file) {
            $entries[] = new ArchiveEntry($prefix . $name, (string) $name, $depth, false, $file['size'], $file['modified'], $file['encrypted']);
        }

        return $entries;
    }

    private static function clean(string $path): string
    {
        $path = mb_scrub(str_replace('\\', '/', $path), 'UTF-8');

        return Package::resolve('', $path);
    }

    private static function isJunk(string $path): bool
    {
        $base = basename($path);

        return str_starts_with($path, '__MACOSX/') || '__MACOSX' === $path
            || str_starts_with($base, '._') || '.DS_Store' === $base;
    }

    /**
     * A name in an archive that predates UTF-8 everywhere: kept when it is
     * valid UTF-8, else read as IBM 437, the DOS code page zip and RAR 4
     * assumed. A name written in another local code page still comes out
     * mangled, as it does in every other archive tool.
     */
    public static function decodeName(string $name): string
    {
        if (true === mb_check_encoding($name, 'UTF-8')) {
            return $name;
        }

        $decoded = @iconv('CP437', 'UTF-8//IGNORE', $name);

        return false === $decoded ? mb_scrub($name, 'UTF-8') : $decoded;
    }
}

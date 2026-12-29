<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use XMLReader;
use ZipArchive;

/**
 * A zip package — .docx, .xlsx, .odt, .ods — opened for reading its XML parts
 * under limits a mailed file cannot talk its way past.
 *
 * THE LIMITS, AND WHAT EACH STOPS
 * ───────────────────────────────
 * A zip states each entry's size, and a few kilobytes can claim gigabytes of
 * XML. Every read here is capped: a part is refused when its stated size is
 * over MAX_PART_BYTES, and read with that same cap as the length, so a size
 * that lied about itself still stops there. The readers that stream (the two
 * spreadsheet ones) stop at a row and cell budget long before any of that.
 *
 * XML with a DOCTYPE is refused outright. Office and ODF parts never carry
 * one, and a DTD is the only way to the entity tricks — internal expansion,
 * external files — that make XML parsing dangerous. LIBXML_NONET is passed as
 * well, and no flag that substitutes entities ever is.
 *
 * Part names are what the package's own relationships say. resolve() keeps a
 * target inside the package: a `..` that climbs out of the root is dropped
 * rather than followed, and nothing here ever touches a path on disk other
 * than the package itself.
 */
final class Package
{
    /** The most any one XML part may unpack to. */
    public const int MAX_PART_BYTES = 48 * 1024 * 1024;

    private ZipArchive $zip;

    private function __construct(
        private readonly string $path,
    ) {
        $this->zip = new ZipArchive();
    }

    /** @throws UnreadableDocument when the file is not a zip */
    public static function open(string $path): self
    {
        $package = new self($path);

        if (true !== $package->zip->open($path, ZipArchive::RDONLY)) {
            throw new UnreadableDocument('Not a zip package.');
        }

        return $package;
    }

    public function __destruct()
    {
        // close() on an archive that never opened warns; status is 0 then.
        if (0 < $this->zip->numFiles) {
            $this->zip->close();
        }
    }

    public function has(string $name): bool
    {
        return false !== $this->zip->locateName($name);
    }

    /**
     * A part's raw bytes, capped.
     *
     * @throws UnreadableDocument when it is missing or too large
     */
    public function bytes(string $name, int $max = self::MAX_PART_BYTES): string
    {
        $stat = $this->zip->statName($name);

        if (false === $stat) {
            throw new UnreadableDocument(sprintf('Missing part %s.', $name));
        }

        if ($stat['size'] > $max) {
            throw new UnreadableDocument(sprintf('Part %s is %d bytes.', $name, $stat['size']));
        }

        $bytes = $this->zip->getFromName($name, $max);

        if (false === $bytes) {
            throw new UnreadableDocument(sprintf('Part %s did not unpack.', $name));
        }

        return $bytes;
    }

    /**
     * A part parsed as XML.
     *
     * @throws UnreadableDocument
     */
    public function xml(string $name): \DOMDocument
    {
        return self::parse($this->bytes($name));
    }

    /** The part as XML, or null when the package does not have it. */
    public function optionalXml(string $name): ?\DOMDocument
    {
        return true === $this->has($name) ? $this->xml($name) : null;
    }

    /**
     * A part opened for streaming, for the sheets that may be far larger
     * than is worth building a tree of. The size check is the same as
     * bytes(); the reader decides how much of it to read.
     *
     * @throws UnreadableDocument
     */
    public function stream(string $name): XMLReader
    {
        $stat = $this->zip->statName($name);

        if (false === $stat || $stat['size'] > self::MAX_PART_BYTES) {
            throw new UnreadableDocument(sprintf('Missing or oversized part %s.', $name));
        }

        // The same DTD refusal parse() makes, on the part's head: a DOCTYPE
        // can only come before the root element.
        if (false !== stripos((string) $this->zip->getFromName($name, 4096), '<!DOCTYPE')) {
            throw new UnreadableDocument(sprintf('Part %s carries a DTD.', $name));
        }

        $reader = XMLReader::open('zip://' . $this->path . '#' . $name, null, LIBXML_NONET | LIBXML_COMPACT);

        if (false === $reader) {
            throw new UnreadableDocument(sprintf('Part %s did not open.', $name));
        }

        $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
        $reader->setParserProperty(XMLReader::LOADDTD, false);

        return $reader;
    }

    /**
     * An OPC part's relationships (`_rels/<part>.rels`), by id: the target,
     * resolved against the part's folder, and whether it points outside the
     * package (a hyperlink) rather than at another part.
     *
     * @return array<string, array{target: string, external: bool, type: string}>
     */
    public function relationships(string $part): array
    {
        $folder = dirname($part);
        $rels   = ('.' === $folder ? '' : $folder . '/') . '_rels/' . basename($part) . '.rels';
        $xml    = $this->optionalXml($rels);

        if (null === $xml) {
            return [];
        }

        $found = [];

        foreach ($xml->getElementsByTagName('Relationship') as $relationship) {
            $id       = $relationship->getAttribute('Id');
            $target   = $relationship->getAttribute('Target');
            $external = 'external' === strtolower($relationship->getAttribute('TargetMode'));

            $found[$id] = [
                'target'   => true === $external ? $target : self::resolve('.' === $folder ? '' : $folder, $target),
                'external' => $external,
                'type'     => $relationship->getAttribute('Type'),
            ];
        }

        return $found;
    }

    /**
     * A relative target, joined to the folder it is relative to and walked
     * free of `.` and `..`. A leading `/` means the package root. A `..` with
     * nothing left to climb is dropped: there is nothing above the root.
     */
    public static function resolve(string $folder, string $target): string
    {
        $path     = true === str_starts_with($target, '/') ? $target : $folder . '/' . $target;
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ('' === $segment || '.' === $segment) {
                continue;
            }

            if ('..' === $segment) {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    /**
     * XML from a string, refusing a DTD.
     *
     * @throws UnreadableDocument
     */
    public static function parse(string $bytes): \DOMDocument
    {
        // Checked in the first few kilobytes, where a DOCTYPE has to be: it
        // may only come before the root element.
        if (false !== stripos(substr($bytes, 0, 4096), '<!DOCTYPE')) {
            throw new UnreadableDocument('XML with a DTD.');
        }

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $document->loadXML($bytes, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (false === $loaded || null !== $document->doctype) {
            throw new UnreadableDocument('XML that does not parse.');
        }

        return $document;
    }
}

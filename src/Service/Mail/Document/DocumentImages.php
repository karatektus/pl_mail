<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

/**
 * A picture inside a .docx or .odt, served on its own so the viewer's page
 * can show it.
 *
 * The page asks for it by its name inside the package, and that name came
 * from the page, so it is a request parameter like any other and checked as
 * one. Served only when all of these hold:
 *
 *   - the name has a raster extension a browser draws (isDrawable), so a
 *     request for `word/document.xml` or `content.xml` gets nothing;
 *   - the part exists and is under MAX_BYTES;
 *   - the bytes really are that picture — getimagesizefromstring() decides
 *     the type served, never the name — so a part named .png that holds
 *     HTML is refused.
 *
 * SVG is not on the list, for the reason InlineDisposition gives: a picture
 * that can carry script does not get served from plMail's origin.
 */
final class DocumentImages
{
    /** The largest picture worth sending to a preview. */
    private const int MAX_BYTES = 16 * 1024 * 1024;

    private const array EXTENSIONS = ['png', 'jpg', 'jpeg', 'jpe', 'gif', 'bmp', 'webp'];

    /** IMAGETYPE_* → the type served, for the ones a browser draws. */
    private const array TYPES = [
        IMAGETYPE_PNG  => 'image/png',
        IMAGETYPE_JPEG => 'image/jpeg',
        IMAGETYPE_GIF  => 'image/gif',
        IMAGETYPE_BMP  => 'image/bmp',
        IMAGETYPE_WEBP => 'image/webp',
    ];

    public static function isDrawable(string $name): bool
    {
        return true === in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true);
    }

    /**
     * The picture's bytes and the type to serve them as, or null.
     *
     * @return array{bytes: string, type: string}|null
     */
    public function find(string $packagePath, string $name): ?array
    {
        if (false === self::isDrawable($name) || $name !== Package::resolve('', $name)) {
            return null;
        }

        try {
            $bytes = Package::open($packagePath)->bytes($name, self::MAX_BYTES);
        } catch (UnreadableDocument) {
            return null;
        }

        $info = @getimagesizefromstring($bytes);
        $type = false === $info ? null : (self::TYPES[$info[2]] ?? null);

        return null === $type ? null : ['bytes' => $bytes, 'type' => $type];
    }
}

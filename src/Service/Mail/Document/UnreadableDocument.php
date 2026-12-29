<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

/**
 * The file could not be shown as the format it claimed to be: not a zip, a
 * part missing, XML that does not parse, or past the size the viewer reads.
 *
 * One exception for all of it, because there is one recovery: the viewer
 * says it could not show the file, and the download link is the way out.
 * The message is for the log, never for the page.
 */
final class UnreadableDocument extends \RuntimeException
{
}

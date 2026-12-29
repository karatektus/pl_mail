<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use App\Domain\DTO\Mail\Document\PlainText;

/** A text attachment, decoded (TextFile) and shown as written. */
final class TextReader
{
    /** @throws UnreadableDocument */
    public function read(string $path, ?string $contentType): PlainText
    {
        ['text' => $text, 'truncated' => $truncated] = TextFile::read($path, $contentType);

        return new PlainText(str_replace(["\r\n", "\r"], "\n", $text), $truncated);
    }
}

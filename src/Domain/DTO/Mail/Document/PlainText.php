<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/** A text file, decoded to UTF-8, shown as it was written. */
final readonly class PlainText implements DocumentPreview
{
    public function __construct(
        public string $text,
        public bool   $truncated = false,
    ) {
    }

    public function kind(): string
    {
        return self::TEXT;
    }
}

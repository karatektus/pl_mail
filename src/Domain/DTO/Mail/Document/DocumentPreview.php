<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * What a document reader hands the viewer: running text, a workbook, or plain
 * text. `kind()` is for the template, which has no instanceof.
 */
interface DocumentPreview
{
    public const string DOCUMENT = 'document';
    public const string WORKBOOK = 'workbook';
    public const string TEXT     = 'text';

    public function kind(): string;
}

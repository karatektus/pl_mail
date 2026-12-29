<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail\Document;

/**
 * What a document reader hands the viewer: running text, a workbook, plain
 * text, a presentation's slides, or an archive's listing. `kind()` is for
 * the template, which has no instanceof.
 */
interface DocumentPreview
{
    public const string DOCUMENT = 'document';
    public const string WORKBOOK = 'workbook';
    public const string TEXT     = 'text';
    public const string SLIDES   = 'slides';
    public const string ARCHIVE  = 'archive';

    public function kind(): string;
}

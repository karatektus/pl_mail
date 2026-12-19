<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\SamplePdf;
use PHPUnit\Framework\TestCase;

/**
 * The locked sample document is actually locked.
 *
 * Whether a reader opens it with the right password is the browser spec's to
 * prove (pdf-preview.spec.ts) — that is the only check worth having, since
 * pdf.js is the thing it has to satisfy. What is checked here is the failure
 * that spec would not explain: a document that carries an /Encrypt entry but
 * whose content was written in the clear, which some readers open without
 * asking and others refuse as damaged.
 */
final class SamplePdfTest extends TestCase
{
    public function testTheLockedDocumentHidesItsText(): void
    {
        $locked = SamplePdf::locked('secret');

        self::assertStringContainsString('/Encrypt 6 0 R', $locked);
        self::assertStringContainsString('/Filter /Standard /V 2 /R 3', $locked);
        self::assertStringNotContainsString('plMail locked page', $locked);
    }

    /** The comparison the test above leans on: the heading is there when nothing is locked. */
    public function testAnUnlockedDocumentShowsItsText(): void
    {
        self::assertStringContainsString('plMail test page one', SamplePdf::awkward());
    }

    public function testThePasswordDecidesTheBytesAndNothingElseDoes(): void
    {
        self::assertSame(SamplePdf::locked('secret'), SamplePdf::locked('secret'));
        self::assertNotSame(SamplePdf::locked('secret'), SamplePdf::locked('another'));
    }

    /**
     * The restricted sample is encrypted, withholds printing and copying, and
     * is not the locked one with another name (#1195).
     *
     * Encrypted with an empty user password, so its text is still unreadable in
     * the bytes even though every reader opens it without asking. That is what
     * makes pdf.js report it as encrypted, which is the one thing the reader's
     * "Download unlocked" button is shown on.
     */
    public function testTheRestrictedDocumentWithholdsPrintingAndCopying(): void
    {
        $restricted = SamplePdf::restricted();

        self::assertStringContainsString('/Encrypt 6 0 R', $restricted);
        self::assertStringContainsString('/P -24 ', $restricted);
        self::assertStringNotContainsString('plMail restricted page', $restricted);
        self::assertSame(SamplePdf::restricted(), SamplePdf::restricted());
        self::assertNotSame(SamplePdf::locked(''), $restricted);
    }
}

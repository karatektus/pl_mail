<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\InlineImageRewriter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * markEmbedded(): a forwarded quote's `cid:` images become the draft's own.
 *
 * The quote arrives through the mail allow-list, which drops `data-cid` and
 * writes `@` as `&#64;`. An image left unmarked is one toDisplay() passes by,
 * and the editor shows nothing where the picture is — the bug a forward of a
 * screenshot had. One marked that the draft holds no part for would claim a
 * picture that is not there.
 */
final class InlineImageRewriterTest extends KernelTestCase
{
    private InlineImageRewriter $rewriter;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->rewriter = self::getContainer()->get(InlineImageRewriter::class);
    }

    public function testAnEscapedReferenceIsMarkedWithTheContentIdAsCopied(): void
    {
        $html = $this->rewriter->markEmbedded('<p><img src="cid:Shot&#64;Example.test" alt="x" /></p>', ['shot@example.test']);

        self::assertStringContainsString('data-cid="shot@example.test"', (string) $html);
        self::assertStringContainsString('src="cid:Shot&#64;Example.test"', (string) $html, 'the src is left for the save to restore');
    }

    public function testAnImageWhosePartWasNotCopiedIsLeftAlone(): void
    {
        $html = '<p><img src="cid:other@example.test" /><img src="https://example.test/a.png" /></p>';

        self::assertSame($html, $this->rewriter->markEmbedded($html, ['shot@example.test']));
    }

    public function testAnImageAlreadyMarkedIsNotMarkedTwice(): void
    {
        $html = '<img data-cid="shot@example.test" src="cid:shot@example.test" />';

        self::assertSame($html, $this->rewriter->markEmbedded($html, ['shot@example.test']));
    }

    /** Marked, the next step is the one that was missing: the editor gets a URL. */
    public function testAMarkedImageIsOneToCidRecognises(): void
    {
        $html = $this->rewriter->markEmbedded('<img src="cid:shot&#64;example.test" />', ['shot@example.test']);

        self::assertStringContainsString('src="cid:shot@example.test"', (string) $this->rewriter->toCid($html));
    }
}

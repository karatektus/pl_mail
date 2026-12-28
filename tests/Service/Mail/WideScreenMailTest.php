<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Entity\Mail\Message;
use App\Service\Mail\MailBodySanitizer;
use App\Service\Mail\WideScreenLayout;
use Dom\HTMLDocument;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A mail built for the phone first keeps its phone layout and gets its
 * desktop layout where the frame is wide enough.
 *
 * The template lays out one column with plain rules and switches two columns
 * on inside `@media only screen and (min-width:640px)`. The plain rules are
 * inlined, the wide-screen ones are kept on the elements and become a media
 * query when the message is shown.
 *
 * Through the real sanitizer, because the claim is about what is stored.
 */
final class WideScreenMailTest extends KernelTestCase
{
    private const string PHONE_FIRST = '<html><head><style>'
        . '.col{display:block;padding:4px}'
        . '@media only screen and (min-width:640px){.x{width:1px}.col{display:table-cell;width:300px !important;color:red}}'
        . '@media only screen and (max-width:639px){.col{display:none}}'
        . '</style></head><body>'
        . '<div class="col" id="a">One</div><div class="col" id="b" style="width:200px">Two</div>'
        . '</body></html>';

    private MailBodySanitizer $sanitizer;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->sanitizer = self::getContainer()->get(MailBodySanitizer::class);
    }

    /** The phone layout is what is inlined; nothing for a wide screen is. */
    public function testThePlainRulesAreInlinedAndTheWideScreenRulesAreNot(): void
    {
        $document = $this->document($this->sanitize(self::PHONE_FIRST));

        self::assertSame('display: block; padding: 4px', $document->getElementById('a')?->getAttribute('style'));
    }

    /**
     * The wide-screen rule is kept on the element it matches. A colour is left
     * out, for the dark reading pane; the element's own width stays its own
     * unless the rule says !important, which this one does.
     */
    public function testTheWideScreenRuleIsKeptOnTheElement(): void
    {
        $document = $this->document($this->sanitize(self::PHONE_FIRST));

        self::assertSame('640{display:table-cell;width:300px}', $document->getElementById('a')?->getAttribute('data-plmail-wide'));
        self::assertSame('640{display:table-cell;width:300px}', $document->getElementById('b')?->getAttribute('data-plmail-wide'));
    }

    /** The element's own style outranks a rule that is not !important. */
    public function testTheElementsOwnStyleOutranksAPlainRule(): void
    {
        $document = $this->document($this->sanitize(
            '<html><head><style>@media (min-width:640px){p{display:table-cell;width:300px}}</style></head>'
            . '<body><p id="t" style="width:200px">x</p></body></html>',
        ));

        self::assertSame('640{display:table-cell}', $document->getElementById('t')?->getAttribute('data-plmail-wide'));
    }

    /** Within the query, too: a later rule does not undo an !important one. */
    public function testALaterPlainRuleDoesNotUndoAnImportantOne(): void
    {
        $document = $this->document($this->sanitize(
            '<html><head><style>@media (min-width:640px){.half{width:50% !important}p{width:100%;justify-content:center}}</style></head>'
            . '<body><p id="t" class="half">x</p></body></html>',
        ));

        self::assertSame('640{width:50%;justify-content:center}', $document->getElementById('t')?->getAttribute('data-plmail-wide'));
    }

    /** The rules are for showing this mail: a quote of it that is sent on has none. */
    public function testAQuoteDoesNotCarryTheRules(): void
    {
        $quoted = $this->sanitizer->sanitizeQuotedBody($this->sanitize(self::PHONE_FIRST));

        self::assertStringNotContainsString('data-plmail-wide', $quoted);
        self::assertStringNotContainsString('data-plmail-narrow', $quoted);
    }

    /**
     * Desktop-first templates inline their wide layout and switch to mobile
     * inside max-width queries. Those rules are kept in data-plmail-narrow,
     * sorted descending so narrower breakpoints override wider ones, while
     * colours stay out for the dark reading pane.
     */
    public function testNarrowScreenRulesAreKeptInDescendingWidthOrder(): void
    {
        $html = '<html><head><style>'
            . '.box{width:600px;display:table}'
            . '@media only screen and (max-width:480px){.box{width:100% !important;padding:8px}}'
            . '@media (max-width:620px){.box{width:90% !important;display:block;color:red}}'
            . '</style></head><body><div class="box" id="t" style="width:600px">x</div></body></html>';

        $document = $this->document($this->sanitize($html));

        self::assertSame('620{width:90%;display:block}480{width:100%;padding:8px}', $document->getElementById('t')?->getAttribute('data-plmail-narrow'));
        self::assertNull($document->getElementById('t')?->getAttribute('data-plmail-wide'));
    }

    /** Legacy max-device-width and level-4 range queries work the same way. */
    public function testMaxDeviceWidthAndRangeQueriesAreKept(): void
    {
        $html = '<html><head><style>'
            . '@media only screen and (max-device-width:600px){.a{width:100%}}'
            . '@media (width <= 500px){.b{display:block}}'
            . '@media (width < 480px){.c{padding:4px}}'
            . '</style></head><body><div class="a" id="a">a</div><div class="b" id="b">b</div><div class="c" id="c">c</div></body></html>';

        $document = $this->document($this->sanitize($html));

        self::assertSame('600{width:100%}', $document->getElementById('a')?->getAttribute('data-plmail-narrow'));
        self::assertSame('500{display:block}', $document->getElementById('b')?->getAttribute('data-plmail-narrow'));
        self::assertSame('479{padding:4px}', $document->getElementById('c')?->getAttribute('data-plmail-narrow'));
    }

    /** Queries about print, colour scheme, `not`, or mixed min/max stay out. */
    public function testNonWidthAndMixedQueriesLeaveNoTrace(): void
    {
        $safe = $this->sanitize(
            '<html><head><style>'
            . '@media print{p{display:none}}'
            . '@media (prefers-color-scheme:dark){p{display:none}}'
            . '@media not screen and (max-width:600px){p{display:none}}'
            . '@media (max-width:600px) and (orientation:portrait){p{display:none}}'
            . '@media (min-width:400px) and (max-width:600px){p{display:none}}'
            . '</style></head><body><p>x</p></body></html>',
        );

        self::assertStringNotContainsString('data-plmail-wide', $safe);
        self::assertStringNotContainsString('data-plmail-narrow', $safe);
    }

    /**
     * Marketing templates often pair portrait and landscape orientation queries
     * alongside non-screen branches (yahoo, print) in one comma-separated block.
     */
    public function testCompoundOrientationAndNonScreenBranchesStillResolve(): void
    {
        $safe = $this->sanitize(
            '<html><head><style>'
            . '@media screen and (max-width: 599px) and (orientation: portrait), '
            . '(max-width: 599px) and (orientation: landscape), '
            . 'yahoo and (max-width: 599px), '
            . 'print and (max-width: 599px) { .wrap { width: 100% !important; } }'
            . '</style></head><body><table id="t" class="wrap" style="width: 600px"><tr><td>x</td></tr></table></body></html>',
        );

        self::assertSame('599{width:100%}', $this->document($safe)->getElementById('t')?->getAttribute('data-plmail-narrow'));
    }

    /** A missing closing brace at the end of a style tag is auto-closed like browsers do. */
    public function testUnclosedMediaBlockAtEndOfStylesheetStillApplies(): void
    {
        $safe = $this->sanitize(
            '<html><head><style>'
            . '@media only screen and (max-width: 600px) { .wrap { width: 100% !important; }'
            . '</style></head><body><table id="t" class="wrap" style="width: 600px"><tr><td>x</td></tr></table></body></html>',
        );

        self::assertSame('600{width:100%}', $this->document($safe)->getElementById('t')?->getAttribute('data-plmail-narrow'));
    }

    /** Shown, the kept rules apply at the widths they ask for and nowhere else. */
    public function testTheShownBodyCarriesTheRuleAsAMediaQuery(): void
    {
        $shown = WideScreenLayout::apply($this->sanitize(self::PHONE_FIRST));

        self::assertStringStartsWith(
            '<style>@media (min-width:640px){[data-plmail-w="0"]{display:table-cell !important;width:300px !important}}'
            . '@media (min-width:640px){[data-plmail-w="1"]{display:table-cell !important;width:300px !important}}'
            . '@media (max-width:639px){[data-plmail-n="0"]{display:none !important}}'
            . '@media (max-width:639px){[data-plmail-n="1"]{display:none !important}}</style>',
            $shown,
        );
        self::assertSame('0', $this->document($shown)->getElementById('a')?->getAttribute('data-plmail-w'));
        self::assertSame('0', $this->document($shown)->getElementById('a')?->getAttribute('data-plmail-n'));
    }

    private function sanitize(string $html): string
    {
        $message           = new Message();
        $message->bodyHtml = $html;

        $this->sanitizer->sanitize($message);

        return (string) $message->bodyHtmlSafe;
    }

    private function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
    }
}

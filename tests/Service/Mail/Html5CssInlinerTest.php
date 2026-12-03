<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\Html5CssInliner;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The stylesheet meets an inline style the way the cascade says it does.
 *
 * The library keeps an inline property whatever the rule says. Mail that picks
 * a variant with `!important` — a Bazaarvoice review request switches each
 * product card on with `.d {display:block !important}` over an inline
 * `display:none` — came out with every card hidden (#271).
 */
final class Html5CssInlinerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function cascade(): iterable
    {
        yield 'an important rule beats a plain inline style' => [
            '.d { display: block !important }',
            'display: none',
            'display: block !important;',
        ];

        yield 'a plain rule loses to the inline style' => [
            '.d { display: block }',
            'display: none',
            'display: none;',
        ];

        yield 'an important inline style beats an important rule' => [
            '.d { display: block !important }',
            'display: none !important',
            'display: none !important;',
        ];
    }

    #[DataProvider('cascade')]
    public function testTheCascadeDecides(string $css, string $inline, string $expected): void
    {
        self::assertSame($expected, $this->styleOf(
            '<style>' . $css . '</style><div id="t" class="d" style="' . $inline . '">x</div>',
        ));
    }

    /**
     * Everything else on the element stays where it was. Only the one
     * property the rule outranks is replaced.
     */
    public function testAnOutrankedPropertyIsReplacedInPlace(): void
    {
        self::assertSame(
            'color: red; display: block !important; margin: 0;',
            $this->styleOf(
                '<style>.d { display: block !important; color: blue }</style>'
                . '<div id="t" class="d" style="color: red; display: none; margin: 0">x</div>',
            ),
        );
    }

    /**
     * A form is matched as the div the reader will see. `form .a` is the
     * sender's rule for clients that can submit the form; plMail cannot, and
     * takes the fallback the sender wrote for that (#271).
     */
    public function testFormRulesDoNotMatchBecauseTheFormIsADiv(): void
    {
        $html = (new Html5CssInliner())->convert(
            '<html><head><style>form .a { display: none !important } .f { color: green }</style></head><body>'
            . '<form class="f" method="get" action="https://example.test/r"><div id="t" class="a" style="display: block">x</div></form>'
            . '</body></html>',
        );

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8');
        $wrapper  = $document->getElementById('t')?->parentElement;

        self::assertNull($document->querySelector('form'));
        self::assertSame('display: block', $document->getElementById('t')?->getAttribute('style'), 'no rule matched it at all');
        self::assertSame('DIV', $wrapper?->tagName);
        self::assertSame('color: green;', $wrapper->getAttribute('style'), 'rules on the form\'s class still apply to it');
        self::assertFalse($wrapper->hasAttribute('action'));
        self::assertFalse($wrapper->hasAttribute('method'));
    }

    /**
     * An XHTML template declares the namespace on `<html>` itself, and the
     * HTML5 parser then writes it out twice. Only the first copy was removed,
     * the second left every element in the namespace, and not one rule of the
     * stylesheet matched: spacing, link styles, `img { display: block }`, all
     * gone without a word.
     */
    public function testAStylesheetStillAppliesWhenTheMailDeclaresTheXhtmlNamespace(): void
    {
        $html = (new Html5CssInliner())->convert(
            '<html xmlns="http://www.w3.org/1999/xhtml"><head><style>p { margin: 0 }</style></head>'
            . '<body><p id="t">x</p></body></html>',
        );

        self::assertSame(
            'margin: 0;',
            HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->getElementById('t')?->getAttribute('style'),
        );
    }

    /**
     * A rule for narrow screens is never written onto an element, however the
     * media query is spelled. Minified templates write `@media(` with no space,
     * and the library recognised only `@media ` followed by one. It then split
     * the block into rules at each `}`: the first one inside it got a selector
     * that matched nothing, and every one after it applied to every screen.
     * So the rule under test is never the first in its block.
     *
     * @return iterable<string, array{string}>
     */
    public static function mediaQuerySpellings(): iterable
    {
        yield 'no space'     => ['@media(max-width:620px){.x{color:red}.m{display:none}}'];
        yield 'newline'      => ["@media\n(max-width:620px){.x{color:red}.m{display:none}}"];
        yield 'tab'          => ["@media\t(max-width:620px){.x{color:red}.m{display:none}}"];
        yield 'upper case'   => ['@MEDIA (max-width:620px){.x{color:red}.m{display:none}}'];
        yield 'with a space' => ['@media (max-width:620px){.x{color:red}.m{display:none}}'];
    }

    #[DataProvider('mediaQuerySpellings')]
    public function testARuleInsideAMediaQueryIsNotInlined(string $mediaQuery): void
    {
        $html = (new Html5CssInliner())->convert(
            '<html><head><style>.m { color: blue }' . $mediaQuery . '</style></head>'
            . '<body><p id="t" class="m">x</p></body></html>',
        );

        self::assertSame(
            'color: blue;',
            HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->getElementById('t')?->getAttribute('style'),
        );
    }

    /** Only the stylesheet is respelled: the words of the mail stay as written. */
    public function testTheTextOfTheMailKeepsItsSpelling(): void
    {
        $html = (new Html5CssInliner())->convert(
            '<html><head><style>p { margin: 0 }</style></head><body><p id="t">@media(x)</p></body></html>',
        );

        self::assertSame(
            '@media(x)',
            HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->getElementById('t')?->textContent,
        );
    }

    private function styleOf(string $body): ?string
    {
        $html = (new Html5CssInliner())->convert('<html><head></head><body>' . $body . '</body></html>');

        return HTMLDocument::createFromString($html, LIBXML_NOERROR, 'UTF-8')->getElementById('t')?->getAttribute('style');
    }
}

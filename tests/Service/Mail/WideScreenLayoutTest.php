<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\WideScreenLayout;
use PHPUnit\Framework\TestCase;

/**
 * What reaches the frame's stylesheet from `data-plmail-wide`: nothing the
 * reader would not accept on an element's own style.
 */
final class WideScreenLayoutTest extends TestCase
{
    public function testABodyWithoutTheAttributeIsLeftAsItIs(): void
    {
        self::assertSame('<p>x</p>', WideScreenLayout::apply('<p>x</p>'));
    }

    public function testEachWidthBecomesAMediaQuery(): void
    {
        self::assertSame(
            '<style>@media (min-width:480px){[data-plmail-w="0"]{width:50% !important}}'
            . '@media (min-width:768px){[data-plmail-w="0"]{width:33% !important}}</style>'
            . '<td data-plmail-wide="480{width:50%}768{width:33%}" data-plmail-w="0">x</td>',
            WideScreenLayout::apply('<td data-plmail-wide="480{width:50%}768{width:33%}">x</td>'),
        );
    }

    public function testNarrowScreenWidthsBecomeMaxWidthMediaQueries(): void
    {
        self::assertSame(
            '<style>@media (max-width:620px){[data-plmail-n="0"]{width:50% !important}}'
            . '@media (max-width:480px){[data-plmail-n="0"]{width:100% !important}}</style>'
            . '<td data-plmail-narrow="620{width:50%}480{width:100%}" data-plmail-n="0">x</td>',
            WideScreenLayout::apply('<td data-plmail-narrow="620{width:50%}480{width:100%}">x</td>'),
        );
    }

    public function testWideAndNarrowAttributesComposeOnOneElement(): void
    {
        self::assertSame(
            '<style>@media (min-width:640px){[data-plmail-w="0"]{display:table-cell !important}}'
            . '@media (max-width:480px){[data-plmail-n="0"]{width:100% !important}}</style>'
            . '<td data-plmail-wide="640{display:table-cell}" data-plmail-w="0" data-plmail-narrow="480{width:100%}" data-plmail-n="0">x</td>',
            WideScreenLayout::apply('<td data-plmail-wide="640{display:table-cell}" data-plmail-narrow="480{width:100%}">x</td>'),
        );
    }

    /**
     * Written by the sanitizer from the sender's CSS, but read here as if it
     * were not: a URL, an escape, or anything that could end the rule or the
     * element never reaches the stylesheet.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function unsafeValues(): iterable
    {
        yield 'url'        => ['width:url(https://tracker.example.test/p.gif)', 'url('];
        yield 'escape'     => ['width:\\75 rl(x)', '\\'];
        yield 'end rule'   => ['width:1px}body{display:none', 'body'];
        yield 'end style'  => ['width:1px&lt;/style&gt;&lt;script&gt;', '<'];
        yield 'at-rule'    => ['width:@import', '@import'];
        yield 'expression' => ['width:expression(alert(1))', 'expression'];
        yield 'bad name'   => ['wid/th:1px', 'wid/th'];
        yield 'src()'      => ['mask:src(&quot;https://tracker.example.test/p.gif&quot;)', 'src('];
        yield 'comment'    => ['width:1px/*', '/*'];
        // What is taken out of an inline style has to stay out here too.
        yield 'over the app'  => ['position:fixed', 'position'];
        yield 'colour'        => ['background-color:#fff', 'background'];
        yield 'viewport unit' => ['min-height:100vh', 'min-height'];
        yield 'dynamic unit'  => ['height:calc(100dvh - 1px)', 'height'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeValues')]
    public function testAnUnsafeDeclarationNeverReachesTheStylesheet(string $declaration, string $unsafe): void
    {
        foreach (['data-plmail-wide', 'data-plmail-narrow'] as $attribute) {
            $html  = WideScreenLayout::apply('<td ' . $attribute . '="640{' . $declaration . '}">x</td>');
            $style = str_starts_with($html, '<style>') ? substr($html, 7, (int) strpos($html, '</style>') - 7) : '';

            self::assertStringNotContainsString($unsafe, $style);
        }
    }
}

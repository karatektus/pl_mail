<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\PageBackground;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A mail's page colour, found where senders put it and nowhere else.
 *
 * The bug: MailBodySanitizer keeps the content of `<body>` and not the element,
 * so `body { background-color: #fff }` was lost and a newsletter's white boxes
 * sat on the reading sheet's tint. The other half of the claim matters as much:
 * what comes out is a colour or nothing, because the input is the sender's raw
 * HTML.
 */
final class PageBackgroundTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function pages(): iterable
    {
        yield 'a body rule in the stylesheet' => [
            '<html><head><style>body { width: 100% !important; background-color: #fff; }</style></head><body style="margin:0">x</body></html>',
            '#fff',
        ];
        yield 'the background shorthand' => [
            '<style>body{background:#F2F2F2 url(https://cdn.example/bg.png) no-repeat}</style><body>x</body>',
            '#f2f2f2',
        ];
        yield 'a selector list naming body' => [
            '<style>html, body { background-color: rgb(250, 250, 250) }</style><body>x</body>',
            'rgb(250, 250, 250)',
        ];
        yield 'the bgcolor attribute' => [
            '<body bgcolor="#eeeeee"><table>x</table></body>',
            '#eeeeee',
        ];
        yield 'a named colour' => [
            '<body style="background-color: White">x</body>',
            'white',
        ];
        yield 'the inline style outranks the stylesheet' => [
            '<style>body { background: #000000 }</style><body style="background-color:#ffffff">x</body>',
            '#ffffff',
        ];
        yield 'the stylesheet outranks the attribute' => [
            '<style>body { background-color: #fafafa }</style><body bgcolor="#000000">x</body>',
            '#fafafa',
        ];
        yield 'the later rule wins' => [
            '<style>body { background-color: #111111 } body { background-color: #eeeeee }</style><body>x</body>',
            '#eeeeee',
        ];
        yield 'nothing set' => [
            '<p>Just a paragraph.</p>',
            null,
        ];
    }

    #[DataProvider('pages')]
    public function testThePageColourIsFoundWhereTheSenderPutIt(string $html, ?string $expected): void
    {
        self::assertSame($expected, new PageBackground()->of($html));
    }

    /**
     * A mail's dark-mode colours live in `@media (prefers-color-scheme: dark)`.
     * The reading sheet is light, so taking them would paint a black page under
     * text meant for white.
     */
    public function testARuleInsideAMediaQueryIsNotThePage(): void
    {
        $html = '<style>body { background-color: #ffffff }'
            . '@media (prefers-color-scheme: dark) { body { background-color: #000000 } }</style><body>x</body>';

        self::assertSame('#ffffff', new PageBackground()->of($html));
    }

    /** A selector that merely contains the word is a different element. */
    public function testOnlyBodyItselfCounts(): void
    {
        $html = '<style>.body, body.dark, tbody { background-color: #000000 }</style><body>x</body>';

        self::assertNull(new PageBackground()->of($html));
    }

    /**
     * The body's own attributes only: a `data-` attribute ending in the same
     * name, or `style=` written inside another attribute's value, used to be
     * read as the body's style.
     */
    public function testOnlyTheBodysOwnAttributeIsRead(): void
    {
        self::assertSame('#ffffff', new PageBackground()->of('<body data-style="background:#000000" style="background:#ffffff">x</body>'));
        self::assertSame('#ffffff', new PageBackground()->of('<body title="style=background:#000000" style="background-color:#ffffff">x</body>'));
        self::assertSame('#ffffff', new PageBackground()->of('<body data-bgcolor="#000000" bgcolor=#ffffff>x</body>'));
        self::assertNull(new PageBackground()->of('<body data-style="background:#000000">x</body>'));
    }

    /** @return iterable<string, array{string}> */
    public static function notColours(): iterable
    {
        yield 'markup through a quote'   => ['<body style="background-color: #fff&quot; onload=&quot;x">x</body>'];
        yield 'a url instead of a colour' => ['<style>body { background-color: url(https://tracker.example/p.gif) }</style><body>x</body>'];
        yield 'an expression'             => ['<body style="background-color: expression(alert(1))">x</body>'];
        yield 'transparent'               => ['<body bgcolor="transparent">x</body>'];
        yield 'a CSS-wide keyword'        => ['<style>body { background-color: inherit }</style><body>x</body>'];
    }

    /**
     * What leaves this class goes into a style attribute on the page, so it is
     * a colour or nothing — never whatever the sender wrote in its place.
     */
    #[DataProvider('notColours')]
    public function testAnythingButAColourIsDropped(string $html): void
    {
        self::assertNull(new PageBackground()->of($html));
    }
}

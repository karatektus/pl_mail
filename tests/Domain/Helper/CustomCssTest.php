<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\CustomCss;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What the Custom CSS field takes and refuses (#1304). */
final class CustomCssTest extends TestCase
{
    /** @return iterable<string, array{string, ?string}> */
    public static function css(): iterable
    {
        $loads = 'settings.custom_css.error.loads';

        yield 'an ordinary rule' => ['a:hover > b::after { content: "\201C"; color: rgb(var(--rgb-ink) / 0.8); }', null];
        yield 'container and media queries' => ['@container (width >= 48rem) { a { width: clamp(1rem, 13cqi, 2rem); } }', null];
        yield 'a picture in the CSS itself' => ['a { background: url("data:image/png;base64,AAAA"); }', null];
        yield 'the same without quotes' => ['a { background: url( data:image/png;base64,AAAA ); }', null];
        yield 'the background variable' => ['a { background: var(--app-bg) center / cover; }', null];
        yield 'a word that contains url' => ['.curl { color: red; }', null];

        yield 'another host' => ['a { background: url(https://example.org/x.png); }', $loads];
        yield 'this host' => ['a { background: url("/logout"); }', $loads];
        yield 'an import' => ['@import "https://example.org/x.css";', $loads];
        yield 'in capitals' => ['a { background: URL(//example.org/x); }', $loads];
        yield 'an escaped letter' => ['a { background: u\72 l(//example.org/x); }', $loads];
        yield 'an escape that is not a number' => ['@\import "x.css";', $loads];
        yield 'image-set, which takes a bare string' => ['a { background: image-set("/x.png" 1x); }', $loads];
        yield 'after a data picture' => ['a { background: url(data:,), url(/x); }', $loads];

        yield 'behind a comment sign in a string' => ['a { content: "/*"; background: url(/x); quotes: "*/"; }', $loads];
        yield 'the same in single quotes' => ["a { content: '/*'; background: url(/x); quotes: '*/'; }", $loads];
        yield 'behind an escaped quote' => ['a\" { background: url(/x); } /*"*/', $loads];
        yield 'behind a comment sign in an address' => ['a { background: url(data:,/*); } b { background: url(/x); /**/ }', $loads];
        yield 'behind an escaped quote in an address' => ['a { background: url("\22 /../x"); }', $loads];
        yield 'an escaped backslash before data, which is a path' => ['a { background: url("\\\\data:/../logout"); }', $loads];
        yield 'the same as a number' => ['a { background: url("\5c data:/../logout"); }', $loads];
        yield 'data with an escaped letter' => ['a { background: url("d\61 ta:,"); }', null];
        yield 'behind an escaped bracket' => ['a { background: url(\29 /../x); }', $loads];
        yield 'in a comment too, which is simpler than being wrong' => ['/* was: url(/x) */ a { color: red; }', $loads];

        yield 'a large picture in the CSS' => ['a { background: url("data:,' . str_repeat('A', 60000) . '"); }', null];
        yield 'something after a large picture' => ['a { background: url("data:,' . str_repeat('A', 60000) . '"), url(/x); }', $loads];

        yield 'too long' => [str_repeat('a', CustomCss::MAX_LENGTH + 1), 'settings.custom_css.error.too_long'];
        yield 'not UTF-8' => ["a { content: '\xff'; }", 'settings.custom_css.error.not_text'];
    }

    #[DataProvider('css')]
    public function testWhatIsAccepted(string $css, ?string $problem): void
    {
        self::assertSame($problem, CustomCss::problem($css));
    }

    public function testNothingTypedIsNoCss(): void
    {
        self::assertNull(CustomCss::normalise(" \r\n "));
        self::assertSame("a {\n}", CustomCss::normalise("a {\r\n}\r\n"));
        self::assertNull(CustomCss::problem(null));
    }
}

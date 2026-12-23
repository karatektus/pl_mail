<?php

declare(strict_types=1);

namespace App\Tests\Service\Task;

use App\Service\Task\TextLinkifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Text in a task is not markup, and only an address becomes a link.
 *
 * Marked safe in Twig, so this is the only thing between a title from a CalDAV
 * server and the application's own document. The first two cases are the ones
 * that matter: everything is escaped, and no scheme but the two it names can ever
 * reach an href.
 */
final class TextLinkifierTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function cases(): iterable
    {
        yield 'markup is escaped rather than rendered' => [
            '<img src=x onerror=alert(1)>',
            '&lt;img src=x onerror=alert(1)&gt;',
        ];
        yield 'another scheme stays text' => ['javascript:alert(1)', 'javascript:alert(1)'];
        yield 'a quote cannot leave the attribute' => [
            'https://example.org/"onmouseover="x',
            '<a href="https://example.org/" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org/</a>&quot;onmouseover=&quot;x',
        ];
        yield 'a bare www gets a scheme in the href alone' => [
            'see www.example.org now',
            'see <a href="https://www.example.org" target="_blank" rel="noopener noreferrer" class="text-accent underline">www.example.org</a> now',
        ];
        yield 'sentence punctuation stays outside' => [
            'https://example.org.',
            '<a href="https://example.org" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org</a>.',
        ];
        yield 'an unbalanced bracket stays outside' => [
            '(https://example.org)',
            '(<a href="https://example.org" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org</a>)',
        ];
        yield 'a balanced bracket stays in' => [
            'https://example.org/Foo_(bar)',
            '<a href="https://example.org/Foo_(bar)" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org/Foo_(bar)</a>',
        ];
        yield 'an ampersand is one address, escaped once' => [
            'https://example.org/?a=1&b=2',
            '<a href="https://example.org/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org/?a=1&amp;b=2</a>',
        ];
        yield 'a Japanese full stop ends it, with no space after' => [
            'https://example.org/a。次の文',
            '<a href="https://example.org/a" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org/a</a>。次の文',
        ];
        yield 'an ellipsis stays outside' => [
            'https://example.org/a…',
            '<a href="https://example.org/a" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org/a</a>…',
        ];
        yield 'a typographic apostrophe stays outside' => [
            'https://example.org/a’',
            '<a href="https://example.org/a" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org/a</a>’',
        ];
        yield 'a star for bold stays outside' => [
            'https://example.org/a*',
            '<a href="https://example.org/a" target="_blank" rel="noopener noreferrer" class="text-accent underline">https://example.org/a</a>*',
        ];
        yield 'a character that turns the text around ends it' => [
            "https://example.org/a\u{202E}gpj.exe",
            "<a href=\"https://example.org/a\" target=\"_blank\" rel=\"noopener noreferrer\" class=\"text-accent underline\">https://example.org/a</a>\u{202E}gpj.exe",
        ];
        yield 'a scheme with nothing after it stays text' => ['https:// and www.', 'https:// and www.'];
        yield 'a www inside another name stays text' => ['me@www.example.org', 'me@www.example.org'];
        yield 'a name with no scheme stays text' => ['example.org, report.md', 'example.org, report.md'];
    }

    #[DataProvider('cases')]
    public function testItEscapesTheTextAndLinksOnlyAddresses(string $text, string $expected): void
    {
        self::assertSame($expected, (new TextLinkifier())->linkify($text));
    }

    /**
     * A stranger writes the mail this reads. Recounting the brackets for each
     * one taken off made this very text half a minute of work.
     */
    public function testAnAddressEndingInVeryManyBracketsIsQuick(): void
    {
        $brackets = str_repeat(')', 100_000);
        $started  = hrtime(true);

        $addresses = (new TextLinkifier())->addresses('https://example.org' . $brackets);

        self::assertSame('https://example.org', $addresses[0]['text']);
        self::assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
    }

    public function testNothingIsNothing(): void
    {
        self::assertSame('', (new TextLinkifier())->linkify(null));
    }
}

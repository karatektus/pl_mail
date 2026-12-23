<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\BareAddressLinker;
use App\Service\Task\TextLinkifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BareAddressLinkerTest extends TestCase
{
    private const string LINK = '<a href="%1$s" target="_blank" rel="noopener noreferrer">%1$s</a>';

    /** @return iterable<string, array{string, string}> */
    public static function linked(): iterable
    {
        yield 'in brackets, with an address in its path' => [
            '<p><span>Unsubscribe (https://example.org/unsub/1a2b/jane&#64;example.org)</span></p>',
            '<p><span>Unsubscribe (' . sprintf(self::LINK, 'https://example.org/unsub/1a2b/jane@example.org') . ')</span></p>',
        ];
        yield 'two in one text, accents before them' => [
            '<p>Café: https://example.org/a, http://example.org/b.</p>',
            '<p>Café: ' . sprintf(self::LINK, 'https://example.org/a') . ', ' . sprintf(self::LINK, 'http://example.org/b') . '.</p>',
        ];
        yield 'a query string is escaped once' => [
            '<p>https://example.org/?a=1&amp;b=2</p>',
            '<p>' . sprintf(self::LINK, 'https://example.org/?a=1&amp;b=2') . '</p>',
        ];
        yield 'a bare www' => [
            '<p>www.example.org</p>',
            '<p><a href="https://www.example.org" target="_blank" rel="noopener noreferrer">www.example.org</a></p>',
        ];
        yield 'a line break ends it' => [
            '<p>https://example.org<br>Jane</p>',
            '<p>' . sprintf(self::LINK, 'https://example.org') . '<br>Jane</p>',
        ];
        yield 'bold, with the full stop outside' => [
            '<p><b>https://example.org</b>.</p>',
            '<p><b>' . sprintf(self::LINK, 'https://example.org') . '</b>.</p>',
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function untouched(): iterable
    {
        yield 'already a link' => ['<p><a href="https://example.org/x"><b>https://example.org</b></a></p>'];
        yield 'only in an attribute' => ['<p><img src="https://example.org/a.png">Hello</p>'];
        yield 'another scheme' => ['<p>javascript:alert(1)//www</p>'];
        yield 'a name with no scheme' => ['<p>example.org and report.md</p>'];
        yield 'escaped markup' => ['<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>'];
        yield 'cut by a wbr' => ['<p>https://example.org/unsub/<wbr>1a2b</p>'];
        yield 'cut by a span' => ['<p><span>https://example.org/unsub/</span><span>1a2b</span></p>'];
    }

    #[DataProvider('linked')]
    public function testItLinksAWrittenOutAddress(string $html, string $expected): void
    {
        self::assertSame($expected, $this->linker()->link($html));
    }

    #[DataProvider('untouched')]
    public function testItLeavesTheRestAlone(string $html): void
    {
        self::assertSame($html, $this->linker()->link($html));
    }

    public function testASecondPassChangesNothing(): void
    {
        $once = $this->linker()->link('<p>(https://example.org)</p>');

        self::assertSame($once, $this->linker()->link($once));
    }

    private function linker(): BareAddressLinker
    {
        return new BareAddressLinker(new TextLinkifier());
    }
}

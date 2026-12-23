<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\LongTextBreaker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A printed address can wrap, and nothing else about the mail changes.
 *
 * The text must read back identical: a reset link printed with a character
 * more or less is a link that does not work.
 */
final class LongTextBreakerTest extends TestCase
{
    public function testALongAddressCanWrapAndStillReadsTheSame(): void
    {
        $link = 'https://e2e.test/reset?a=1&b=' . str_repeat('x', 200);
        $html = sprintf('<table><tbody><tr><td>Grüße: <a href="%1$s">%1$s</a> – danke</td></tr></tbody></table>', htmlspecialchars($link));

        $broken = new LongTextBreaker()->apply($html);

        self::assertStringContainsString('<wbr>', $broken);
        self::assertStringContainsString(sprintf('href="%s"', htmlspecialchars($link)), $broken, 'the link target was touched');
        self::assertSame($html, str_replace('<wbr>', '', $broken), 'something besides the break points changed');
    }

    #[DataProvider('ordinaryBodies')]
    public function testOrdinaryTextIsLeftAlone(string $html): void
    {
        self::assertSame($html, new LongTextBreaker()->apply($html));
    }

    /** @return iterable<string, array{string}> */
    public static function ordinaryBodies(): iterable
    {
        yield 'words'                => ['<p>Commit 9f1c2d3 by Jane</p>'];
        yield 'a long German word'   => ['<p>Donaudampfschifffahrtsgesellschaft</p>'];
        yield 'text without spaces'  => ['<p>' . str_repeat('漢字', 40) . '</p>'];
        yield 'only the target long' => ['<p><a href="https://e2e.test/' . str_repeat('x', 60) . '">Reset</a></p>'];
        yield 'nothing'              => [''];
    }
}

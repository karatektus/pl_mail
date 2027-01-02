<?php

declare(strict_types=1);

namespace App\Tests\Domain\Helper;

use App\Domain\Helper\LabelPathKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What counts as the same label path (#1347), and what does not.
 *
 * Each pair is a way two mailboxes write one label that a plain comparison
 * would split into two rows, or two labels a too-loose one would merge.
 */
final class LabelPathKeyTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function samePaths(): iterable
    {
        yield 'case'                         => ['Work', 'work'];
        yield 'case in a nested segment'     => ['Work/Invoices', 'work/INVOICES'];
        yield 'composed and decomposed'      => ["Caf\u{00E9}", "Cafe\u{0301}"];
        yield 'folded, not merely lowered'   => ['Straße', 'STRASSE'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function differentPaths(): iterable
    {
        yield 'same name, different parent' => ['Work/Invoices', 'Home/Invoices'];
        yield 'nested against flat'         => ['Work/Invoices', 'Invoices'];
        yield 'a different name'            => ['Invoices', 'Invoice'];
    }

    #[DataProvider('samePaths')]
    public function testTheseCountAsOnePath(string $one, string $other): void
    {
        self::assertSame(LabelPathKey::of($one), LabelPathKey::of($other));
    }

    #[DataProvider('differentPaths')]
    public function testTheseStayTwoPaths(string $one, string $other): void
    {
        self::assertNotSame(LabelPathKey::of($one), LabelPathKey::of($other));
    }
}

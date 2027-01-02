<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Document;

use App\Service\Mail\Document\ExcelNumberFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Excel's format codes, applied as Excel applies them. The codes are ones
 * Excel itself writes for the formats in its dialog; the expected text is
 * what Excel shows for them with an English locale.
 */
final class ExcelNumberFormatTest extends TestCase
{
    /** @return iterable<string, array{float, string, string}> */
    public static function formats(): iterable
    {
        yield 'General integer'          => [42, 'General', '42'];
        yield 'General decimal'          => [3.14159265358979, 'General', '3.141592654'];
        yield 'General huge'             => [1.5e15, 'General', '1.5E+15'];
        yield 'two decimals'             => [1234.5, '0.00', '1234.50'];
        yield 'thousands'                => [1234567.891, '#,##0.00', '1,234,567.89'];
        yield 'optional decimals'        => [2.5, '0.##', '2.5'];
        yield 'negative, one section'    => [-3, '0.0', '-3.0'];
        yield 'negative in brackets'     => [-1234, '#,##0;(#,##0)', '(1,234)'];
        yield 'zero section'             => [0, '0.00;-0.00;"–"', '–'];
        yield 'percent'                  => [0.256, '0.0%', '25.6%'];
        yield 'euro suffix'              => [1234.5, '#,##0.00\ "€"', '1,234.50 €'];
        yield 'currency tag'             => [99, '[$$-409]#,##0.00', '$99.00'];
        yield 'red negatives'            => [-5, '0;[Red]-0', '-5'];
        yield 'scientific'               => [12345, '0.00E+00', '1.23E+04'];
        yield 'iso date'                 => [46388, 'yyyy-mm-dd', '2027-01-01'];
        yield 'german date'              => [46388, 'dd.mm.yyyy', '01.01.2027'];
        yield 'month name'               => [46388, 'd mmmm yyyy', '1 January 2027'];
        yield 'short month and weekday'  => [46388, 'ddd, d mmm', 'Fri, 1 Jan'];
        yield 'time'                     => [0.75, 'h:mm', '18:00'];
        yield 'minutes after hours'      => [0.5104166667, 'hh:mm:ss', '12:15:00'];
        yield 'am pm'                    => [0.75, 'h:mm AM/PM', '6:00 PM'];
        yield 'elapsed hours'            => [1.5, '[h]:mm', '36:00'];
        yield 'date and time'            => [46388.5, 'yyyy-mm-dd hh:mm', '2027-01-01 12:00'];
        yield 'before the leap bug'      => [59, 'yyyy-mm-dd', '1900-02-28'];
        yield 'after the leap bug'       => [61, 'yyyy-mm-dd', '1900-03-01'];
        yield 'text section'             => [7, '0;-0;0;@', '7'];
    }

    #[DataProvider('formats')]
    public function testItFormatsAsExcelDoes(float $value, string $code, string $expected): void
    {
        self::assertSame($expected, (new ExcelNumberFormat('en'))->format($value, $code));
    }

    public function testTheBuiltInShortDateIsTheReadersOwn(): void
    {
        self::assertSame('1/1/2027', (new ExcelNumberFormat('en'))->format(46388, null, 14));
        self::assertSame('01.01.2027', (new ExcelNumberFormat('de'))->format(46388, null, 14));
    }

    public function testThe1904SystemCountsFromThen(): void
    {
        self::assertSame('1904-01-02', (new ExcelNumberFormat('en', true))->format(1, 'yyyy-mm-dd'));
    }
}

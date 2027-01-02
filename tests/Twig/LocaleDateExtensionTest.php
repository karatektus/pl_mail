<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Twig\LocaleDateExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Extension\CoreExtension;
use Twig\Loader\ArrayLoader;

/**
 * Dates come out in the reader's language, and in their language's order.
 *
 * The reported symptom was calendar column heads reading MON TUE WED over a
 * German interface, and "Aug 3, 13:04" on German mail. Both came from PHP's
 * date(), which has no locale: `date('D')` is "Mon" for every reader there has
 * ever been.
 *
 * The assertions that matter here are the ones about ORDER. Translating the
 * month name and leaving "Aug 3" arranged as it is would be a smaller version
 * of the same mistake — German writes the day first, and the skeleton is what
 * lets ICU decide that rather than the template.
 */
final class LocaleDateExtensionTest extends TestCase
{
    private const string INSTANT = '2026-08-03 13:04:00';

    /** @return iterable<string, array{string, string, string}> */
    public static function renderings(): iterable
    {
        // locale, skeleton, expected
        yield 'en weekday'        => ['en', 'EEE', 'Mon'];
        yield 'de weekday'        => ['de', 'EEE', 'Mo'];
        yield 'en month'          => ['en', 'MMM', 'Aug'];
        yield 'de month'          => ['de', 'MMM', 'Aug'];
        yield 'en day and month'  => ['en', 'dMMM', 'Aug 3'];
        yield 'de day and month'  => ['de', 'dMMM', '3. Aug.'];
        yield 'en full date'      => ['en', 'dMMMy', 'Aug 3, 2026'];
        yield 'de full date'      => ['de', 'dMMMy', '3. Aug. 2026'];
        yield 'en weekday date'   => ['en', 'EEEdMMM', 'Mon, Aug 3'];
        yield 'de weekday date'   => ['de', 'EEEdMMM', 'Mo., 3. Aug.'];
        yield 'en month and year' => ['en', 'yMMMM', 'August 2026'];
        yield 'de month and year' => ['de', 'yMMMM', 'August 2026'];
        yield 'zh weekday'       => ['zh_CN', 'EEE', '周一'];
        yield 'zh full date'     => ['zh_CN', 'dMMMy', '2026年8月3日'];
        yield 'ja weekday'       => ['ja', 'EEE', '月'];
        yield 'ja full date'     => ['ja', 'dMMMy', '2026年8月3日'];
        yield 'ko weekday'       => ['ko', 'EEE', '월'];
        yield 'ko full date'     => ['ko', 'dMMMy', '2026년 8월 3일'];
        yield 'nl weekday'       => ['nl', 'EEE', 'ma'];
        yield 'nl full date'     => ['nl', 'dMMMy', '3 aug 2026'];
        yield 'pt weekday'       => ['pt_PT', 'EEE', 'segunda'];
        yield 'pt_BR full date'  => ['pt_BR', 'dMMMy', '3 de ago. de 2026'];
        yield 'ru weekday'       => ['ru', 'EEE', 'пн'];
        yield 'ru full date'     => ['ru', 'dMMMy', "3 авг. 2026\u{202F}г."];
    }

    #[DataProvider('renderings')]
    public function testTheLocaleDecidesTheWording(string $locale, string $skeleton, string $expected): void
    {
        self::assertSame($expected, $this->render($this->extension($locale), $this->instant(), $skeleton, false));
    }

    /**
     * The pirate catalogue translates words, not calendars. ICU has no en_PI
     * data and resolves it to en, which is the intended behaviour rather than
     * something to work around.
     */
    public function testPirateRidesTheEnglishFormats(): void
    {
        $pirate  = $this->render($this->extension('en_PI'), $this->instant(), 'EEEdMMM', false);
        $english = $this->render($this->extension('en'), $this->instant(), 'EEEdMMM', false);

        self::assertSame($english, $pirate);
    }

    /**
     * The one thing that must NOT be locale-driven: whether the day number
     * comes before the month is a language question, but whether 13:04 is
     * written "1:04 pm" is a preference, and it lives in ClockGlobal. This
     * filter renders no time at all, so a skeleton asking for one gets nothing
     * rather than quietly overriding that preference.
     */
    public function testNothingHereRendersATime(): void
    {
        $rendered = $this->render($this->extension('de'), $this->instant(), 'dMMMy', false);

        self::assertStringNotContainsString('13', $rendered);
        self::assertStringNotContainsString('04', $rendered);
    }

    public function testAnEmptyDateRendersNothingRatherThanToday(): void
    {
        self::assertSame('', $this->render($this->extension('en'), null, 'dMMM'));
    }

    /** A zone given explicitly moves the instant before it is written down. */
    public function testTheTimezoneCanPushItOntoAnotherDay(): void
    {
        $extension = $this->extension('en');
        $instant   = new \DateTimeImmutable('2026-08-03 23:30:00', new \DateTimeZone('UTC'));

        self::assertSame('Aug 3', $this->render($extension, $instant, 'dMMM', 'UTC'));
        self::assertSame('Aug 4', $this->render($extension, $instant, 'dMMM', 'Europe/Berlin'));
    }

    /**
     * Left out, the zone is the reader's, as it is for `|date` beside it
     * (#834). 00:04 UTC on the 29th is 19:04 on the 28th in New York, and the
     * row used to read "Nov 29, 7:04 PM": the right time, tomorrow's date.
     */
    public function testTheDefaultZoneIsTheReadersNotTheValues(): void
    {
        $instant = new \DateTimeImmutable('2026-11-29 00:04:00', new \DateTimeZone('UTC'));

        self::assertSame('Nov 28', $this->render($this->extension('en'), $instant, 'dMMM', null, 'America/New_York'));
        self::assertSame('Nov 29', $this->render($this->extension('en'), $instant, 'dMMM', null, 'Asia/Tokyo'));
    }

    /**
     * The pairing every mail template uses, through Twig itself: with no zone
     * on either filter, the day and the time beside it agree.
     */
    public function testTheDayAndTheTimeBesideItComeFromOneClock(): void
    {
        $twig = new Environment(new ArrayLoader([
            'row' => "{{ at|intl_date('dMMM') }}, {{ at|date('g:i A') }}",
        ]));
        $twig->addExtension($this->extension('en'));
        $twig->getExtension(CoreExtension::class)->setTimezone('America/New_York');

        $at = new \DateTimeImmutable('2026-11-29 00:04:00', new \DateTimeZone('UTC'));

        self::assertSame('Nov 28, 7:04 PM', $twig->render('row', ['at' => $at]));
    }

    /** The other side of the date line: just after midnight is still yesterday in UTC. */
    public function testEastOfUtcTheDayMovesForward(): void
    {
        $instant = new \DateTimeImmutable('2026-11-28 23:30:00', new \DateTimeZone('UTC'));

        self::assertSame('Nov 29', $this->render($this->extension('en'), $instant, 'dMMM', null, 'Europe/Berlin'));
    }

    /**
     * `false` keeps the value's own zone, for a date that is a wall date and
     * not an instant — midnight UTC of a release day must not slide to the
     * evening before in New York.
     */
    public function testFalseKeepsTheValuesOwnZone(): void
    {
        $day = new \DateTimeImmutable('2026-11-06', new \DateTimeZone('UTC'));

        self::assertSame('Nov 6', $this->render($this->extension('en'), $day, 'dMMM', false, 'America/Los_Angeles'));
    }

    /**
     * A day key names its day wherever the reader is. Read as midnight UTC and
     * then moved to Los Angeles it would be the 5th (#325), so a string is read
     * in the zone it is about to be written in.
     */
    public function testADayKeyStaysOnItsDayWestOfUtc(): void
    {
        $extension = $this->extension('en');

        self::assertSame('Fri, Nov 6', $this->render($extension, '2026-11-06', 'EEEdMMM', null, 'America/Los_Angeles'));
        self::assertSame('Fri, Nov 6', $this->render($extension, '2026-11-06', 'EEEdMMM', null, 'Pacific/Kiritimati'));
    }

    /** A string with an offset of its own is an instant, and converts like one. */
    public function testAStringWithAnOffsetIsStillAnInstant(): void
    {
        self::assertSame('Nov 28', $this->render($this->extension('en'), '2026-11-29T00:04:00+00:00', 'dMMM', null, 'America/New_York'));
    }

    /** Twig's zone, not PHP's, is the one `'now'` is read in. */
    public function testNowIsTodayInTheReadersZone(): void
    {
        $zone = new \DateTimeZone('Pacific/Kiritimati');

        self::assertSame(
            $this->render($this->extension('en'), new \DateTimeImmutable('now', $zone), 'dMMMy', false),
            $this->render($this->extension('en'), 'now', 'dMMMy', null, $zone->getName()),
        );
    }

    private function instant(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::INSTANT, new \DateTimeZone('UTC'));
    }

    private function extension(string $locale): LocaleDateExtension
    {
        $request = new Request();
        $request->setLocale($locale);

        $stack = new RequestStack();
        $stack->push($request);

        return new LocaleDateExtension($stack);
    }

    /**
     * The filter as a template calls it: Twig hands over its environment, and
     * the environment holds the reader's zone.
     */
    private function render(
        LocaleDateExtension             $extension,
        \DateTimeInterface|string|null  $date,
        string                          $skeleton,
        \DateTimeZone|string|false|null $timezone = null,
        string                          $readerZone = 'UTC',
    ): string {
        $twig = new Environment(new ArrayLoader());
        $twig->getExtension(CoreExtension::class)->setTimezone($readerZone);

        return $extension->format($twig, $date, $skeleton, $timezone);
    }
}

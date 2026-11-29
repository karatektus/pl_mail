<?php

declare(strict_types=1);

namespace App\Twig;

use IntlDateFormatter;
use IntlDatePatternGenerator;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\CoreExtension;
use Twig\TwigFilter;

/**
 * `|intl_date`: a date rendered in the reader's language.
 *
 * Twig's own `|date` takes a PHP format string, and PHP's date() has no idea
 * what language it is in — `date('D, j M')` is "Mon, 3 Aug" for everybody, in a
 * German UI as much as an English one. That is how a fully translated interface
 * ended up with English weekday headers over its calendar and "Aug 3, 13:04" on
 * every message.
 *
 * The argument here is an ICU SKELETON, not a pattern: it says which fields to
 * show, not how to arrange them. `'dMMM'` is "a day number and an abbreviated
 * month", and the arrangement is the locale's business — "3 Aug" in English,
 * "3. Aug." in German. Passing a pattern instead would move the ordering
 * decision back into the template, which is the bug in a new spelling: German
 * writes the day first and English does not, and no single pattern is right for
 * both.
 *
 * Skeletons in use, shown as en / de:
 *   EEE      Mon        / Mo.          weekday, abbreviated
 *   MMM      Aug        / Aug          month, abbreviated
 *   d        3          / 3            day of month
 *   dMMM     Aug 3      / 3. Aug.
 *   dMMMy    Aug 3, 2026 / 3. Aug. 2026
 *   EEEdMMM  Mon, Aug 3 / Mo., 3. Aug.
 *   yMMMM    August 2026 / August 2026
 *
 * Note the field ORDER flips between the two in every skeleton that carries
 * both a day and a month. That flip is the whole point.
 *
 * Not the time of day. That is the user's 12/24-hour preference rather than a
 * property of their language — see ClockGlobal — so times keep going through
 * `|date(clock.time)`, and a template that shows both composes the two.
 */
final class LocaleDateExtension extends AbstractExtension
{
    /**
     * Pattern generators are not cheap to build and there is one locale per
     * request, so this ends up holding exactly one entry in practice. Keyed all
     * the same, because a mail can carry a locale of its own.
     *
     * @var array<string, IntlDatePatternGenerator>
     */
    private array $generators = [];

    /** @var array<string, IntlDateFormatter> */
    private array $formatters = [];

    public function __construct(private readonly RequestStack $requestStack)
    {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('intl_date', $this->format(...), ['needs_environment' => true]),
        ];
    }

    /**
     * The zone works as `|date`'s does, so the day and the time of one
     * timestamp come from the same clock. Left out, it is the one Twig holds —
     * the reader's, set per request by TwigTimezoneSubscriber. It used to mean
     * "whatever zone the value carries", which for a Doctrine timestamp is UTC:
     * mail that arrived at 19:04 in New York, 00:04 UTC the next day, was dated
     * tomorrow beside a correct "7:04 PM" (#834). Every template that showed a
     * day and a time had to remember to pass `clock.timezone`, and most did not.
     *
     * `false` still keeps the value's own zone, for a value that is a date on a
     * wall calendar rather than an instant — a release date, a day already in
     * the calendar owner's zone. Converting one of those moves it a day back
     * west of UTC.
     *
     * A string is read in the target zone, not PHP's, and only then formatted.
     * That is where this departs from `|date`, deliberately: a day key such as
     * "2026-11-06" names that day, and reading it as midnight UTC before moving
     * it into Los Angeles is how the calendar came to head Friday the 6th with
     * a 5 (#325). An instant written with its own offset keeps it either way.
     *
     * @param \DateTimeInterface|string|int|null   $date     anything Twig's own date filter accepts
     * @param \DateTimeZone|string|false|null      $timezone null for Twig's zone, false for the date's own
     */
    public function format(
        Environment                        $twig,
        \DateTimeInterface|string|int|null $date,
        string                             $skeleton,
        \DateTimeZone|string|false|null    $timezone = null,
        ?string                            $locale = null,
    ): string {
        if (null === $date || '' === $date) {
            return '';
        }

        $zone = match (true) {
            false === $timezone                   => null,
            null === $timezone                    => $twig->getExtension(CoreExtension::class)->getTimezone(),
            $timezone instanceof \DateTimeZone    => $timezone,
            default                               => new \DateTimeZone($timezone),
        };

        $date = $this->coerce($date, $zone);

        if (null !== $zone) {
            $date = $date->setTimezone($zone);
        }

        $locale ??= $this->locale();

        return $this->formatter($locale, $skeleton, $date->getTimezone())->format($date) ?: '';
    }

    private function formatter(string $locale, string $skeleton, \DateTimeZone $zone): IntlDateFormatter
    {
        $key = $locale . '|' . $skeleton . '|' . $zone->getName();

        if (isset($this->formatters[$key])) {
            return $this->formatters[$key];
        }

        $generator = $this->generators[$locale] ??= new IntlDatePatternGenerator($locale);

        return $this->formatters[$key] = new IntlDateFormatter(
            $locale,
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            $zone,
            IntlDateFormatter::GREGORIAN,
            $generator->getBestPattern($skeleton),
        );
    }

    /**
     * Immutable specifically, not merely DateTimeInterface: the interface has
     * no setTimezone(), and a mutable DateTime would have its zone changed
     * under whoever passed it in — the template hands us the entity's own
     * object, and rendering a date must not edit it.
     */
    private function coerce(\DateTimeInterface|string|int $date, ?\DateTimeZone $zone): \DateTimeImmutable
    {
        if ($date instanceof \DateTimeImmutable) {
            return $date;
        }

        if ($date instanceof \DateTime) {
            return \DateTimeImmutable::createFromMutable($date);
        }

        if (is_int($date)) {
            return (new \DateTimeImmutable())->setTimestamp($date);
        }

        // 'now' and friends, the same strings Twig's date filter takes, read
        // as wall time in the zone they are about to be written in.
        return new \DateTimeImmutable($date, $zone);
    }

    /**
     * en_PI has no ICU data and never will — it is a joke locale. ICU falls
     * back to `en` for it on its own, which is exactly the intent: the pirate
     * catalogue translates words, not date conventions.
     */
    private function locale(): string
    {
        return $this->requestStack->getCurrentRequest()?->getLocale() ?? 'en';
    }
}

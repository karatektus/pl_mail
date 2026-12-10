<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Calendar\Calendar;
use App\Entity\User\User;
use App\Service\Calendar\SharedCalendar;
use App\Service\Calendar\SharedCalendars;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `shared_calendar(calendar)`: the shared mailbox a calendar reaches the reader
 * through (#1020), or null for their own. `calendar_locked(calendar)`: whether
 * the reader may not change its events — a read-only mirror, or a shared
 * mailbox they may only read. `shared_calendars()`: all of them, for Settings.
 * Drawing only; every route checks again.
 */
final class SharedCalendarExtension extends AbstractExtension
{
    public function __construct(
        private readonly SharedCalendars $shared,
        private readonly Security        $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('shared_calendar', $this->sharedCalendar(...)),
            new TwigFunction('calendar_locked', $this->locked(...)),
            new TwigFunction('shared_calendars', $this->all(...)),
        ];
    }

    public function sharedCalendar(?Calendar $calendar): ?SharedCalendar
    {
        $user = $this->security->getUser();

        if (null === $calendar?->id || false === $user instanceof User || $calendar->usr === $user) {
            return null;
        }

        return $this->shared->find($user, $calendar->id);
    }

    /** @return list<SharedCalendar> every shared mailbox calendar the reader may read */
    public function all(): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->shared->all($user) : [];
    }

    public function locked(?Calendar $calendar): bool
    {
        if (null === $calendar || true === $calendar->isReadOnly) {
            return true;
        }

        $shared = $this->sharedCalendar($calendar);

        return null !== $shared && false === $shared->editable;
    }
}

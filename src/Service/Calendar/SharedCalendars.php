<?php

declare(strict_types=1);

namespace App\Service\Calendar;

use App\Entity\Calendar\Calendar;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Service\Mail\MailboxAccess;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The calendars a person reaches through mailboxes shared with them (#1020).
 *
 * A shared mailbox's calendars are those whose account is the mailbox and
 * whose owner is the mailbox's owner. Members with Read see them; with
 * Organize they also change their events. Nothing here while team features
 * are off, because MailboxAccess then shares nothing.
 *
 * Per request, like MailboxAccess: a right taken away holds from the next one.
 */
final class SharedCalendars implements ResetInterface
{
    /** @var array<int, list<SharedCalendar>> */
    private array $byUser = [];

    public function __construct(
        private readonly MailboxAccess      $access,
        private readonly CalendarRepository $calendars,
    ) {
    }

    public function reset(): void
    {
        $this->byUser = [];
    }

    /**
     * Every shared mailbox calendar this person may read, hidden ones included.
     *
     * @return list<SharedCalendar>
     */
    public function all(User $user): array
    {
        if (null === $user->id) {
            return [];
        }

        if (isset($this->byUser[$user->id])) {
            return $this->byUser[$user->id];
        }

        $rights = [];

        foreach ($this->access->sharedWith($user) as $entry) {
            $rights[(int) $entry['account']->id] = $entry['rights'];
        }

        $shared = [];

        foreach ($this->calendars->findForSharedAccounts(array_keys($rights)) as $calendar) {
            /** @var Account $account findForSharedAccounts() joins it */
            $account  = $calendar->account;
            $shared[] = new SharedCalendar(
                $calendar,
                $account,
                $rights[(int) $account->id]->mayOrganize() && false === $calendar->isReadOnly,
                false === $user->hidesSharedCalendar((int) $calendar->id),
                $user->showsSharedCalendarSoon((int) $calendar->id),
            );
        }

        return $this->byUser[$user->id] = $shared;
    }

    /**
     * The ones this person has not hidden for themselves.
     *
     * @return list<SharedCalendar>
     */
    public function visible(User $user): array
    {
        return array_values(array_filter($this->all($user), static fn (SharedCalendar $shared): bool => $shared->visible));
    }

    /**
     * The ones this person lets into Happening soon (#1029): chosen there, and
     * not hidden, since hiding a calendar hides it everywhere.
     *
     * @return list<SharedCalendar>
     */
    public function inHappeningSoon(User $user): array
    {
        return array_values(array_filter($this->visible($user), static fn (SharedCalendar $shared): bool => $shared->inSoon));
    }

    /**
     * The ones they may add events to.
     *
     * @return list<SharedCalendar>
     */
    public function editable(User $user): array
    {
        return array_values(array_filter($this->all($user), static fn (SharedCalendar $shared): bool => $shared->editable));
    }

    public function find(User $user, int $calendarId): ?SharedCalendar
    {
        foreach ($this->all($user) as $shared) {
            if ((int) $shared->calendar->id === $calendarId) {
                return $shared;
            }
        }

        return null;
    }

    public function mayRead(User $user, Calendar $calendar): bool
    {
        return null !== $calendar->id && null !== $this->find($user, $calendar->id);
    }

    public function mayEdit(User $user, Calendar $calendar): bool
    {
        return null !== $calendar->id && true === $this->find($user, $calendar->id)?->editable;
    }

    /** Whether a calendar reaches this person through a mailbox rather than being theirs. */
    public function isShared(User $user, Calendar $calendar): bool
    {
        return $calendar->usr !== $user && $this->mayRead($user, $calendar);
    }
}

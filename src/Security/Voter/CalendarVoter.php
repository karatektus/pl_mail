<?php

declare(strict_types=1);

namespace App\Security\Voter;

use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use App\Service\Calendar\SharedCalendars;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may look at or change a calendar and its events (#1020).
 *
 * The owner may do both, as OwnershipVoter::OWN says. A member of a shared
 * mailbox may read the mailbox's calendars with Read and change their events
 * with Organize; SharedCalendars decides which calendars those are.
 *
 * EDIT is about the events. Renaming, recolouring, deleting a calendar, share
 * links and booking pages stay on OWN. A read-only mirror is refused to
 * everybody's edits elsewhere (EventClusterer::chosen()), owner included; EDIT
 * refuses it to members too, so their lock is drawn.
 */
final class CalendarVoter extends Voter
{
    public const string READ = 'CALENDAR_READ';
    public const string EDIT = 'CALENDAR_EDIT';

    public function __construct(private readonly SharedCalendars $shared)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::READ, self::EDIT], true)
            && ($subject instanceof Calendar || $subject instanceof CalendarEvent);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        if (false === $user instanceof User) {
            $vote?->addReason('The request is not authenticated as a user.');

            return false;
        }

        $calendar = $subject instanceof CalendarEvent ? $subject->calendar : $subject;

        if (null === $calendar || null === $calendar->usr) {
            $vote?->addReason('The calendar has no owner.');

            return false;
        }

        // An event is the calendar owner's, whoever wrote it; one that is not
        // is a row this check has no answer for.
        if ($subject instanceof CalendarEvent && $subject->usr !== $calendar->usr) {
            return false;
        }

        if ($calendar->usr === $user) {
            return true;
        }

        return self::READ === $attribute
            ? $this->shared->mayRead($user, $calendar)
            : $this->shared->mayEdit($user, $calendar);
    }
}

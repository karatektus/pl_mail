<?php

declare(strict_types=1);

namespace App\Jmap\Method\Calendar;

use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Calendar\IetfCalendarShape;
use App\Jmap\Mapper\CalendarMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Calendar\Change\CalendarChangeReader;

/**
 * "Calendar/get". ids = null returns every calendar the user owns, in sidebar
 * order; otherwise the named ones, with anything missing listed in notFound.
 *
 * Shaped like Mailbox/get, including the "null means all of them" default: a
 * user has a handful of calendars, not an unbounded mailbox, so there is
 * nothing here for a /query to page through and none is implemented.
 *
 * The calendars of the account asked, and only those: each calendar is in the
 * account of its Owner. Another user's calendar, or another account's, is not
 * in the answer and is reported as notFound, never as an error: "there is no
 * calendar 41 here" and "calendar 41 is somebody else's" have to be the same
 * sentence.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final class CalendarGetMethod implements JmapMethod
{
    public function __construct(
        private readonly JmapAccounts       $accounts,
        private readonly CalendarRepository $calendars,
        private readonly CalendarMapper $mapper,
        private readonly CalendarChangeReader $changes,
        private readonly IetfCalendarShape $ietf,
    ) {
    }

    public function name(): string
    {
        return 'Calendar/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $owner = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        $properties = $arguments['properties'] ?? null;

        if (null !== $properties && false === is_array($properties)) {
            throw new MethodException('invalidArguments', '"properties" must be an array or null.');
        }

        $requestedIds = $arguments['ids'] ?? null;
        $notFound = [];

        if (null === $requestedIds) {
            $calendars = array_values(array_filter(
                $this->calendars->findForUser($owner->actingUser($context->user)),
                $owner->owns(...),
            ));
        } else {
            if (false === is_array($requestedIds)) {
                throw new MethodException('invalidArguments', '"ids" must be an array or null.');
            }

            $calendars = [];

            foreach ($requestedIds as $id) {
                $id = $context->resolveId((string) $id) ?? (string) $id;
                $calendar = false === ctype_digit($id)
                    ? null
                    : $this->calendars->findOneForUser($owner->actingUser($context->user), (int) $id);

                // Another account's calendar is not in this one.
                if (null === $calendar || false === $owner->owns($calendar)) {
                    $notFound[] = $id;

                    continue;
                }

                $calendars[] = $calendar;
            }
        }

        $list = [];

        foreach ($calendars as $calendar) {
            $object = $this->mapper->toJmap($calendar, $properties);

            // A shared mailbox's calendar (#1073): shown or hidden by the
            // member's own choice, and writable only with organize.
            if (true === $owner->isShared()) {
                if (array_key_exists('isVisible', $object)) {
                    $object['isVisible'] = false === $context->user->hidesSharedCalendar((int) $calendar->id);
                }

                if (false === $owner->writable && is_array($object['myRights'] ?? null)) {
                    $object['myRights'] = array_map(static fn (bool $right): bool => false, $object['myRights']) + ['mayReadItems' => true];
                    $object['myRights']['mayReadItems'] = true;
                }
            }

            $list[] = $this->ietf->calendar($object);
        }

        return [
            'accountId' => $owner->id(),
            'state' => $this->changes->stateForUserCollections((int) $owner->actingUser($context->user)->id),
            'list' => $list,
            'notFound' => $notFound,
        ];
    }
}

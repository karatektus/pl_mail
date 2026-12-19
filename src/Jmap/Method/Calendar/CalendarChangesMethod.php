<?php

declare(strict_types=1);

namespace App\Jmap\Method\Calendar;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\CalendarStateTokenException;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Account\OwnedChanges;
use App\Jmap\Account\Owner;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Calendar\Calendar\CalendarRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Calendar\Change\CalendarChangeReader;

/**
 * "Calendar/changes": what happened to the calendars themselves.
 *
 * The last of the fixed states to go. When CalendarEvent/changes landed this
 * one was left behind on the argument that the gap was small — a user has a
 * handful of calendars and Calendar/get returns all of them by default, so
 * re-running it is cheap. That is true about cost and beside the point about
 * correctness: a state that never moves is a claim that nothing changed, and a
 * client is entitled to believe it. Renaming a calendar left the old name in
 * the sidebar until something unrelated forced a reload.
 *
 * Read from the user's log, like every other calendar method, then split by
 * who owns each calendar now (OwnedChanges): the account asked hears of its
 * own calendars, and of one that left it as destroyed.
 *
 * The delta reports calendar ids, not event ids — the rows behind it are the
 * ones with no event, and the collapse keys them by the calendar they are
 * about. An event moving between calendars is not a change here: both
 * collections still exist and neither was renamed.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final class CalendarChangesMethod implements JmapMethod
{
    public function __construct(
        private readonly JmapAccounts         $accounts,
        private readonly CalendarChangeReader $changes,
        private readonly CalendarRepository $calendars,
    ) {
    }

    public function name(): string
    {
        return 'Calendar/changes';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $owner = $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        $sinceState = $arguments['sinceState'] ?? null;

        if (false === is_string($sinceState)) {
            throw new MethodException('invalidArguments', '"sinceState" is required.');
        }

        $maxChanges = $arguments['maxChanges'] ?? null;

        if (null !== $maxChanges && false === is_int($maxChanges)) {
            throw new MethodException('invalidArguments', '"maxChanges" must be a number.');
        }

        try {
            $delta = $this->changes->collectionsSinceForUser(
                (int) $owner->actingUser($context->user)->id,
                $sinceState,
                $maxChanges,
            );
        } catch (CalendarStateTokenException $e) {
            throw new MethodException('cannotCalculateChanges', $e->getMessage());
        }

        $ownerOf = [];

        foreach ($this->calendars->findForUser($owner->actingUser($context->user)) as $calendar) {
            $ownerOf[(string) $calendar->id] = Owner::of($calendar)->id();
        }

        return [
            'accountId'      => $owner->id(),
            'oldState'       => $delta->oldState,
            'newState'       => $delta->newState,
            'hasMoreChanges' => $delta->hasMoreChanges,
        ] + OwnedChanges::for($owner, $delta->createdIds(), $delta->updatedIds(), $delta->destroyedIds(), $ownerOf);
    }
}

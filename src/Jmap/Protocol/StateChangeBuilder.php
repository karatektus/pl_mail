<?php

declare(strict_types=1);

namespace App\Jmap\Protocol;

use App\Entity\User\User;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Push\TaskStateCollector;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Service\Calendar\Change\CalendarChangeReader;
use App\Service\Contacts\Change\ContactChangeReader;

/**
 * Builds the StateChange object (RFC 8620 §7.1) that both EventSource and
 * PushSubscription deliver:
 *
 *   {"@type":"StateChange","changed":{"<accountId>":{"Email":"9","Mailbox":"3"}}}
 *
 * Deliberately tiny: JMAP never pushes mail content, only the news that a
 * state token moved. The client then calls Email/changes to find out what.
 * Every token here comes from StateManager::stateFor(), so a push and a
 * subsequent /changes call can never disagree.
 */
final class StateChangeBuilder
{
    /**
     * Types worth waking a client for. Identity is omitted: it changes only
     * when the user edits their own addresses, which the client just did.
     */
    private const array TYPES = [
        JmapObjectType::Mailbox,
        JmapObjectType::Email,
        JmapObjectType::Thread,
        JmapObjectType::EmailSubmission,
        // Rare — a tab made, renamed, switched or moved in Settings — and
        // exactly what a phone cannot find out any other way.
        JmapObjectType::InboxTab,
        // Rare for the same reason: an inbox made, renamed, moved, or an
        // account moved into another one (#265).
        JmapObjectType::UnifiedInbox,
    ];

    public function __construct(
        private readonly StateManager $stateManager,
        private readonly CalendarChangeReader $calendarChanges,
        private readonly JmapAccounts $accounts,
        private readonly ContactChangeReader $contactChanges,
        private readonly TaskStateCollector $taskStates,
    ) {
    }

    /**
     * Current state token for every (account, type) the user can see.
     *
     * @return array<string,array<string,string>> accountId => type => state
     */
    public function snapshot(User $user): array
    {
        $snapshot = [];

        $mailAccounts = [...$user->accounts, ...array_column($this->accounts->sharedMailAccounts($user), 'account')];

        foreach ($mailAccounts as $account) {
            $accountId = (string) $account->id;

            foreach (self::TYPES as $type) {
                $snapshot[$accountId][$type->value] = $this->stateManager->stateFor(
                    (int) $account->id,
                    $type,
                );
            }
        }

        // Calendars, contacts and tasks are in the accounts that own them
        // (pl_mail#923), and their states are their change logs' rather than
        // StateManager's — the same tokens Calendar/get, ContactCard/get and
        // Task/get answer with, the user's and so the same in every account
        // holding the type. Left out, a change to an event was news to nobody:
        // every client found it only at its next sweep.
        foreach ($this->accounts->holdings($user) as $accountId => $held) {
            // A shared mailbox's are its owner's logs (#1073).
            $userId = (int) $held->owner->actingUser($user)->id;

            if (true === $held->calendars) {
                $snapshot[$accountId]['CalendarEvent'] = $this->calendarChanges->stateForUser($userId);
                $snapshot[$accountId]['Calendar'] = $this->calendarChanges->stateForUserCollections($userId);
            }

            if (true === $held->contacts) {
                $snapshot[$accountId]['ContactCard'] = $this->contactChanges->cardState($userId);
                $snapshot[$accountId]['AddressBook'] = $this->contactChanges->bookState($userId);
            }

            if (true === $held->tasks) {
                $snapshot[$accountId] = ($snapshot[$accountId] ?? []) + $this->taskStates->states($userId);
            }
        }

        return $snapshot;
    }

    /**
     * The subset of $current that differs from $previous, in the same shape.
     *
     * Only changed types are reported: sending the full snapshot every time
     * would make every client refetch everything on any change.
     *
     * @param array<string,array<string,string>> $previous
     * @param array<string,array<string,string>> $current
     *
     * @return array<string,array<string,string>>
     */
    public function diff(array $previous, array $current): array
    {
        $changed = [];

        foreach ($current as $accountId => $types) {
            foreach ($types as $type => $state) {
                if (($previous[$accountId][$type] ?? null) === $state) {
                    continue;
                }

                $changed[$accountId][$type] = $state;
            }
        }

        return $changed;
    }

    /**
     * @param array<string,array<string,string>> $changed
     *
     * @return array<string,mixed>
     */
    public function format(array $changed): array
    {
        return [
            '@type' => 'StateChange',
            // An empty map must serialise as {} rather than [].
            'changed' => 0 === count($changed) ? new \stdClass() : $changed,
        ];
    }
}

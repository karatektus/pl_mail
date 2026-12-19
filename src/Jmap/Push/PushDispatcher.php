<?php

declare(strict_types=1);

namespace App\Jmap\Push;

use App\Entity\User\PushSubscription;
use App\Entity\User\User;
use App\Jmap\Protocol\StateChangeBuilder;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\SharedMailboxPreference\SharedMailboxPreferenceRepository;
use App\Repository\User\PushSubscription\PushSubscriptionRepository;
use App\Repository\User\User\UserRepository;
use Psr\Log\LoggerInterface;

/**
 * Turns "these accounts changed" into one StateChange per subscribed device.
 *
 * Called once per request/handler, never per changed row: StateManager
 * accumulates the dirty (account, type) pairs in memory and this drains them,
 * so a Gmail batch that imports 50 messages produces one notification rather
 * than fifty.
 *
 * **The transport is per subscription, not per install.** A user with a phone
 * on FCM and a desktop browser on Web Push has both told, from the same drained
 * set, in the same pass — the registry answers with the sender each row asks
 * for. An unconfigured transport skips its own rows and leaves the others
 * alone, which is what makes turning Firebase off a decision about Android
 * rather than about push.
 *
 * **A subscription can ask for arrivals only.** The in-app browser/PWA device
 * wants "new mail" and nothing else, and a StateChange cannot say which it is:
 * it names an Email that changed, and a read, a flag or a sent copy changes one
 * too. So such a row is sent only when mail arrived in one of its user's
 * accounts since the last drain. Every other row is sent exactly as before, and
 * a silenced row records nothing, the same as a row the type filter skips.
 */
final class PushDispatcher
{
    public function __construct(
        private readonly PushSubscriptionRepository $subscriptions,
        private readonly UserRepository $users,
        private readonly PushSenderRegistry $senders,
        private readonly StateChangeBuilder $stateChangeBuilder,
        private readonly LoggerInterface $logger,
        private readonly ?AccountAccessRepository $access = null,
        private readonly ?SharedMailboxPreferenceRepository $preferences = null,
    ) {
    }

    /**
     * @param array<int,array<string,string>>                $changed  accountId => type => state
     * @param array<int,list<string>>                        $arrivals accountId => the notification scopes mail
     *                                                                 arrived under since the last drain
     * @param array<int,array<string,array<string,string>>> $byUser   userId => accountId => type => state,
     *                                                                 for changes under accounts that are not
     *                                                                 mail accounts (`local`, `c<id>`) and so
     *                                                                 cannot be traced to a user by their id
     */
    public function dispatch(array $changed, array $arrivals, array $byUser = []): void
    {
        if ((0 === count($changed) && 0 === count($byUser)) || false === $this->senders->anyConfigured()) {
            return;
        }

        $grouped = 0 === count($changed) ? [] : $this->groupByUser($changed);

        foreach ($byUser as $userId => $accounts) {
            foreach ($accounts as $accountId => $types) {
                $grouped[$userId][$accountId] = [...($grouped[$userId][$accountId] ?? []), ...$types];
            }
        }

        $grouped = $this->withMembers($grouped);

        foreach ($grouped as $userId => $userChanges) {
            $deliverable = $this->subscriptions->findDeliverableForUser($userId);

            foreach ($deliverable as $subscription) {
                $sender = $this->senders->for($subscription);

                // Not logged per subscription: an install with Firebase
                // switched off has one of these per Android device per state
                // change, and a message repeated several times a second buries
                // everything else. The Session already tells those clients that
                // FCM is unavailable.
                if (null === $sender || false === $sender->isConfigured()) {
                    continue;
                }

                // Judged per user, not per change: a StateChange for this user's
                // own mail is what the PWA is waiting for, and another user's
                // arrival says nothing about it.
                //
                // And judged by what this user asked to hear about (#369): mail
                // arrived under one of the switches they have on — a tab, a
                // label — or the browser is not woken at all. The phone apps
                // are not arrivals-only rows: their pushes also drive their
                // sync, so they get every StateChange and apply the same
                // switches themselves (NotificationSettings/get).
                if (true === $subscription->arrivalsOnly && false === $this->arrivalIsWanted($subscription->usr, $userChanges, $arrivals)) {
                    continue;
                }

                $filtered = $this->filterToWantedTypes($subscription, $userChanges);

                if (0 === count($filtered)) {
                    continue;
                }

                $sender->send($subscription, $this->stateChangeBuilder->format($filtered));
            }
        }
    }

    /**
     * A subscription belongs to a user, but changes are recorded per account —
     * so the accounts have to be resolved back to their owners before anything
     * can be delivered.
     *
     * @param array<int,array<string,string>> $changed
     *
     * @return array<int,array<string,array<string,string>>> userId => accountId => type => state
     */
    private function groupByUser(array $changed): array
    {
        $byUser = [];
        $owners = $this->users->findOwnersOfAccounts(array_keys($changed));

        foreach ($changed as $accountId => $types) {
            $userId = $owners[$accountId] ?? null;

            if (null === $userId) {
                $this->logger->warning('Push: no owner for account, skipping', ['accountId' => $accountId]);

                continue;
            }

            $byUser[$userId][(string) $accountId] = $types;
        }

        return $byUser;
    }

    /**
     * A shared mailbox's changes reach its members too (#1068, #1073) — it
     * is an account in their Session, with the owner's state for its mail and
     * its calendars, lists and books — except those who put it away, as the
     * web leaves it out of their sidebar. Nothing with team features off.
     *
     * @param array<int,array<string,array<string,string>>> $grouped userId => accountId => type => state
     *
     * @return array<int,array<string,array<string,string>>>
     */
    private function withMembers(array $grouped): array
    {
        if (null === $this->access) {
            return $grouped;
        }

        /** @var array<int, array<string,string>> $byAccount account id => type => state, from its owner's entry */
        $byAccount = [];
        /** @var array<int, int> $ownerOf */
        $ownerOf = [];

        foreach ($grouped as $userId => $accounts) {
            foreach ($accounts as $accountId => $types) {
                if (true === ctype_digit((string) $accountId)) {
                    $byAccount[(int) $accountId] = [...($byAccount[(int) $accountId] ?? []), ...$types];
                    $ownerOf[(int) $accountId] ??= $userId;
                }
            }
        }

        $members = [] === $byAccount ? [] : $this->access->findMemberIds(array_keys($byAccount));
        $hidden  = [] === $members ? [] : ($this->preferences?->findHiddenMemberIds(array_keys($members)) ?? []);

        foreach ($members as $accountId => $memberIds) {
            foreach ($memberIds as $memberId) {
                if ($memberId === ($ownerOf[$accountId] ?? null) || in_array($memberId, $hidden[$accountId] ?? [], true)) {
                    continue;
                }

                $grouped[$memberId][(string) $accountId] = [...($grouped[$memberId][(string) $accountId] ?? []), ...$byAccount[$accountId]];
            }
        }

        return $grouped;
    }

    /**
     * @param array<string,array<string,string>> $userChanges accountId => type => state, for one user
     * @param array<int,list<string>>            $arrivals    accountId => scopes mail arrived under
     */
    private function arrivalIsWanted(User $user, array $userChanges, array $arrivals): bool
    {
        foreach (array_keys($userChanges) as $accountId) {
            foreach ($arrivals[(int) $accountId] ?? [] as $scope) {
                if (true === $user->notifiesFor($scope)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string,array<string,string>> $changes
     *
     * @return array<string,array<string,string>>
     */
    private function filterToWantedTypes(PushSubscription $subscription, array $changes): array
    {
        $filtered = [];

        foreach ($changes as $accountId => $types) {
            foreach ($types as $type => $state) {
                if (false === $subscription->wants($type)) {
                    continue;
                }

                $filtered[$accountId][$type] = $state;
            }
        }

        return $filtered;
    }
}

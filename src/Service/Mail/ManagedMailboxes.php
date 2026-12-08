<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;

/**
 * What the owner of a managed mailbox may do with it (#988), asked by the
 * settings page that draws the buttons and by the routes behind them, so a
 * button that is not shown is also a request that is refused.
 *
 * A mailbox is only held to these while team features are on: switched off,
 * a managed mailbox is an ordinary one, removable and editable like any
 * other — the same pause every other team feature takes.
 */
final readonly class ManagedMailboxes
{
    public function __construct(
        private InstanceSwitches $switches,
        private PolicyResolver   $policies,
    ) {
    }

    /** Whether the mailbox is held to the managed rules right now. */
    public function isLocked(Account $account): bool
    {
        return true === $account->managed && true === $this->switches->teamFeatures();
    }

    /** Whether the owner may remove it: never while it is locked; hiding is the way to put it away. */
    public function mayRemove(Account $account): bool
    {
        return false === $this->isLocked($account);
    }

    /** Whether the owner may change its servers and password: as their policy says. */
    public function mayEditServer(User $user, Account $account): bool
    {
        return false === $this->isLocked($account)
            || true === $this->policies->allows($user, PolicyKey::ManagedServerSettings);
    }
}

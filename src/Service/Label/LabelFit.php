<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Entity\Label\Label;
use App\Entity\Mail\Account;

/**
 * Whether a custom label may go on a mailbox's mail (#1014).
 *
 * A shared mailbox that owns its labels takes its own labels and nobody
 * else's, its owner's included: a person's label on the mailbox's mail would
 * be seen by every member and belong to one of them. Any other mailbox takes
 * its owner's labels, as it always has.
 *
 * System labels are not asked about here. They are the owner's on every
 * mailbox, and a member's Inbox stands for the mailbox owner's
 * (MoveToService translates it).
 */
final class LabelFit
{
    public static function fits(Label $label, Account $account): bool
    {
        if (null !== $label->account) {
            return $label->account === $account;
        }

        return false === $account->ownsLabels && $label->usr === $account->usr;
    }
}

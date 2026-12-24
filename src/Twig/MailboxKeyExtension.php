<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Mail\Account;
use App\Service\Crypto\MailboxKeys;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `mailbox_key_account(account)`: the account id an encrypted message in it
 * opens with the mailbox's own keys (#1033), or 0 for the reader's own keys.
 *
 * A mailbox with a key of its own opens with that key, for its owner too —
 * their address keys for it were handed over. One shared with the reader and
 * still without a key opens with nothing: the reader waits for it, rather
 * than being told their own keys do not fit. Asked only for an encrypted
 * message, so the one query (MailboxKeys::keyedAccountIds(), kept for the
 * request) is not on every page.
 */
final class MailboxKeyExtension extends AbstractExtension
{
    public function __construct(
        private readonly MailboxKeys $mailboxKeys,
        private readonly Security    $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('mailbox_key_account', $this->accountFor(...)),
        ];
    }

    public function accountFor(Account $account): int
    {
        if (null === $account->id) {
            return 0;
        }

        $keyed  = in_array((int) $account->id, $this->mailboxKeys->keyedAccountIds(), true);
        $shared = $account->usr !== $this->security->getUser();

        return true === $keyed || true === $shared ? (int) $account->id : 0;
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Policy;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\MailboxRefused;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;

/**
 * Whether a person may add this mailbox themselves (#596), asked by both
 * ways a mailbox is added — AccountCreator for a password account and
 * OAuthAccountLinker for a connected one — so the settings page, the setup
 * wizard and the OAuth callback cannot disagree.
 *
 * In the order a person would want to hear it: adding at all, then the way
 * (OAuth), then the address, then the count. A domain outside the list is a
 * more useful thing to be told than "you are at your limit" when both are
 * true, because only one of them is fixed by choosing another address.
 */
final readonly class MailboxCreationGuard
{
    public function __construct(
        private PolicyResolver    $policies,
        private AccountRepository $accounts,
    ) {
    }

    /**
     * @throws MailboxRefused
     */
    public function assertMayAdd(User $user, string $email, bool $viaOAuth): void
    {
        $policies = $this->policies->for($user);
        $own      = $policies->value(PolicyKey::OwnMailboxes);

        if (PolicyKey::OWN_NO === $own) {
            throw new MailboxRefused('account.refused.own_off');
        }

        if (true === $viaOAuth && false === $policies->allows(PolicyKey::OAuth)) {
            throw new MailboxRefused('account.refused.oauth_off');
        }

        if (PolicyKey::OWN_DOMAINS === $own) {
            $domains = $policies->mailboxDomains();
            $at      = strrpos($email, '@');
            $domain  = false === $at ? '' : mb_strtolower(substr($email, $at + 1));

            if (false === in_array($domain, $domains, true)) {
                throw new MailboxRefused('account.refused.domain', ['%domains%' => implode(', ', $domains)]);
            }
        }

        $max = $policies->maxMailboxes();

        if (null !== $max && $this->accounts->countOwnForUser($user) >= $max) {
            throw new MailboxRefused('account.refused.limit', ['%count%' => $max]);
        }
    }

    /** Whether the person may add any mailbox at all: the "Add account" button. */
    public function mayAddAny(User $user): bool
    {
        $policies = $this->policies->for($user);
        $max      = $policies->maxMailboxes();

        return PolicyKey::OWN_NO !== $policies->value(PolicyKey::OwnMailboxes)
            && (null === $max || $this->accounts->countOwnForUser($user) < $max);
    }
}

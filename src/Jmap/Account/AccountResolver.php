<?php

declare(strict_types=1);

namespace App\Jmap\Account;

use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Jmap\Protocol\Exception\MethodException;
use App\Service\Mail\MailboxAccess;

/**
 * Resolves and access-checks the accountId that every mail method carries.
 * A JMAP accountId maps 1:1 onto a mail Account: one of the user's own, or —
 * with team features on — a shared mailbox the user may read (#1068).
 *
 * Every method says what it needs (AccountNeed), and the default is
 * Organize: a method that forgets to say refuses a read-only member rather
 * than letting them change mail. The check runs on every request, so an app
 * screen opened before access was taken away is refused: `accountNotFound`
 * once the mailbox cannot be read at all — the same answer as an id that
 * never existed — and `forbidden` for a right the person does not have.
 *
 * Properties, not accessors — this named getMailAccounts() and getId() long
 * after both getters were removed.
 */
final class AccountResolver
{
    public function __construct(
        private readonly ?MailboxAccess $access = null,
    ) {
    }

    public function resolve(User $user, mixed $accountId, AccountNeed $need = AccountNeed::Organize): Account
    {
        if (false === is_string($accountId) || '' === $accountId) {
            throw new MethodException('invalidArguments', 'A string "accountId" is required.');
        }

        foreach ($user->accounts as $account) {
            if ((string) $account->id === $accountId) {
                return $account;
            }
        }

        foreach ($this->access?->sharedWith($user) ?? [] as $entry) {
            if ((string) $entry['account']->id !== $accountId) {
                continue;
            }

            if (false === $need->isMetBy($entry['rights'])) {
                throw new MethodException('forbidden', sprintf('You may not do this in the shared mailbox "%s".', $accountId));
            }

            return $entry['account'];
        }

        throw new MethodException('accountNotFound', sprintf('No account "%s" for this user.', $accountId));
    }

    /** What the user may do with an account: everything with their own. */
    public function rights(User $user, Account $account): MailboxRights
    {
        if ($account->usr === $user || null === $this->access) {
            return MailboxRights::owner();
        }

        return $this->access->rightsFor($user, $account);
    }
}

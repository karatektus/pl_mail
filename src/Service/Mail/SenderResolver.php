<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The From selector: who the user picked to send as.
 *
 * The compose form offers one option per sendable address — an account and each
 * of its aliases — and carries the choice as a single "accountId|address"
 * token, because a Symfony choice value is one string and the answer is two
 * things. ComposeType writes those tokens; this reads them back.
 *
 * Reading one is an authorisation decision as much as a parse: the token comes
 * back from the browser, so an id in it is a claim, not a fact. A token naming
 * an account the user does not own, or one that has been deactivated since the
 * window opened, resolves to nothing and the caller falls back — it is never
 * trusted far enough to send from.
 *
 * A shared mailbox resolves for a member who may write from it, and only with
 * an address their access allows (#1004, SendPermission). Writing is not
 * sending: a draft-only member's token resolves, so their draft is saved in
 * the mailbox, and ComposeController refuses to send it (#1008).
 */
final readonly class SenderResolver
{
    public function __construct(
        private AccountRepository $accountRepository,
        private SendPermission    $permission,
    ) {
    }

    /** The token that pre-selects an account in a freshly opened window. */
    public function token(Account $account): string
    {
        return sprintf('%d|%s', $account->id, $account->displayAddress ?? $account->email ?? '');
    }

    /**
     * The token a window editing this draft opens on: the address the draft
     * already carries, when the account may still send as it.
     *
     * A draft has an opinion about its From in two cases — a reply, which
     * ReplyDraftBuilder addresses from whichever of the account's addresses
     * the original was sent to, and a draft saved earlier with an alias
     * picked. Both used to reopen on the primary address, because every window
     * was pre-set from the account alone: the alias the user had chosen was
     * silently swapped back, and the next autosave stored the swap.
     *
     * Checked against Account::maySendAs() rather than trusted, so an alias
     * disabled since the draft was written falls back to the primary address
     * instead of offering an option the selector no longer has.
     *
     * The account's own address comes back as token() spells it, not
     * lowercased. An account with no alias rows yet offers its legacy email
     * as typed ("Jane.Doe@Example.com"), and ComposeType keys that option by
     * exactly that spelling; a lowercased token matched no option, so every
     * draft of such an account reopened with no From and could not be sent
     * (#729 made that a refusal; before, the browser posted the first option).
     * Aliases and catch-all addresses are stored lowercase, so theirs match.
     */
    public function tokenFor(Message $draft, Account $account): string
    {
        $address = strtolower(trim((string) $draft->fromAddress));

        if ($draft->account === $account && true === $account->maySendAs($address)) {
            if ($address === strtolower((string) $account->displayAddress)) {
                return $this->token($account);
            }

            return sprintf('%d|%s', $account->id, $address);
        }

        return $this->token($account);
    }

    /**
     * The account a submitted token selects, or null when it selects nothing
     * the user may send from.
     */
    public function accountFor(mixed $token, ?UserInterface $user): ?Account
    {
        $parsed = $this->parse($token, $user);

        return null !== $parsed ? $parsed[0] : null;
    }

    /**
     * The exact From address the user picked, falling back to the account's
     * display address when the token is absent or points elsewhere.
     *
     * "Points elsewhere" is the case that matters: the caller may have settled
     * on a different account than the token names (a stale window, a token that
     * no longer resolves), and an alias of one account is not an address of
     * another.
     */
    public function addressFor(mixed $token, Account $account, ?UserInterface $user): string
    {
        $parsed = $this->parse($token, $user);

        if (null !== $parsed && $parsed[0] === $account) {
            return $parsed[1];
        }

        return $account->displayAddress ?? $account->email ?? '';
    }

    /**
     * @return array{0: Account, 1: string}|null
     */
    private function parse(mixed $token, ?UserInterface $user): ?array
    {
        if (false === is_string($token) || false === str_contains($token, '|')) {
            return null;
        }

        [$id, $address] = explode('|', $token, 2);
        $account = $this->accountRepository->find((int) $id);

        if (null === $account || false === $user instanceof User || false === $account->sendEnabled) {
            return null;
        }

        if ($account->usr !== $user && false === $this->permission->mayDraftWith($user, $account, $address)) {
            return null;
        }

        return [$account, $address];
    }
}

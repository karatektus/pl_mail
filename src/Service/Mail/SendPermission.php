<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\Account;
use App\Entity\User\User;

/**
 * Who may send from which address, and how (#1004): the one answer the From
 * picker, the token it posts back and the send itself all ask.
 *
 * The owner sends from their account as they always did. Anybody else needs a
 * send right on the mailbox, and an address their access allows; Manage
 * includes both. The rights are read through MailboxAccess, so a share that
 * was revoked or paused (team features off) refuses here too — which is what
 * makes a send waiting in its undo window, or scheduled for later, fail when
 * it runs rather than when it was written.
 */
final readonly class SendPermission
{
    public function __construct(
        private MailboxAccess            $access,
        private SharedMailboxPreferences $preferences,
    ) {
    }

    /**
     * The name in From when this person sends from this address. A member
     * who sends as the mailbox does so under their own sender name for it
     * when they set one; otherwise, and on behalf, it is the mailbox's —
     * on behalf, the member's name goes in Sender instead (senderOf()).
     */
    public function senderNameFor(User $user, Account $account, ?string $address, ?string $chosen = null): ?string
    {
        if ($account->usr !== $user && SendRight::As === $this->modeFor($user, $account)) {
            $own = $this->ownName($user, $account);

            if (null !== $own) {
                return $own;
            }
        }

        return $account->senderNameFor($address, $chosen);
    }

    /**
     * The name in `Sender:` when a member sends on behalf of the mailbox:
     * their own sender name for it, else their name.
     */
    public function onBehalfName(User $user, Account $account): string
    {
        return $this->ownName($user, $account)
            ?? trim(sprintf('%s %s', $user->nameFirst ?? '', $user->nameLast ?? ''));
    }

    private function ownName(User $user, Account $account): ?string
    {
        $own = $this->preferences->of($user, $account)->senderName;

        return null !== $own && '' !== trim($own) ? trim($own) : null;
    }

    /**
     * How this person writes from this mailbox: As for the owner and for
     * send-as members, OnBehalf, Draft for those who may only write its
     * drafts (#1008), or None.
     */
    public function modeFor(User $user, Account $account): SendRight
    {
        if (false === $account->sendEnabled) {
            return SendRight::None;
        }

        return $this->access->rightsFor($user, $account)->sendMode();
    }

    /**
     * Whether this person may send from this mailbox with this address in
     * From. For the owner the address is the account's business, as it always
     * was (SenderResolver, Account::maySendAs()); a member is held to the
     * addresses the mailbox has and their access allows.
     */
    public function mayUse(User $user, Account $account, string $address): bool
    {
        if (false === $account->sendEnabled) {
            return false;
        }

        $rights = $this->access->rightsFor($user, $account);

        if (true === $rights->owner) {
            return true;
        }

        return $rights->maySendFrom($address) && $account->maySendAs($address);
    }

    /**
     * Whether this person may write drafts from this mailbox with this address
     * in From (#1008): what saving a draft needs. Sending needs mayUse().
     */
    public function mayDraftWith(User $user, Account $account, string $address): bool
    {
        if (false === $account->sendEnabled) {
            return false;
        }

        $rights = $this->access->rightsFor($user, $account);

        if (true === $rights->owner) {
            return true;
        }

        return $rights->mayDraftFrom($address) && $account->maySendAs($address);
    }

    /**
     * The addresses of a shared mailbox this member may pick in From, primary
     * first: the ones they may write from, which for a draft-only member
     * (#1008) are not ones they may send from. Empty when they may do neither.
     *
     * @return list<string>
     */
    public function addressesFor(User $user, Account $account): array
    {
        if (false === $account->sendEnabled) {
            return [];
        }

        $rights = $this->access->rightsFor($user, $account);

        if (false === $rights->mayDraft()) {
            return [];
        }

        $addresses = array_map(static fn ($alias): string => $alias->address, $account->sendableAliases);

        if ([] === $addresses) {
            $address   = $account->displayAddress ?? $account->email;
            $addresses = null !== $address && '' !== $address ? [$address] : [];
        }

        return array_values(array_filter($addresses, $rights->mayDraftFrom(...)));
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Crypto;

use App\Domain\Enum\Crypto\AddressKeyStatus;
use App\Domain\Enum\Crypto\MailboxKeyStatus;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Crypto\AddressKey\AddressKeyRepository;
use App\Repository\Crypto\MailboxKey\MailboxKeyRepository;

/**
 * Which of a person's own keys stands for the address a message is sent from.
 *
 * An active key bound to that address, the one marked primary for it when
 * there are several — the same choice the browser makes when it signs
 * (assets/crypto/compose.js, signingKeyFor()), so the key a recipient is told
 * about in the Autocrypt header is the key the signature was made with.
 *
 * A mailbox with a key of its own (#1032) sends with that key, whoever
 * writes: mailbox(), and the methods taking an account, ask it first (#1034).
 * Nobody's personal key stands in for it.
 */
final readonly class SendingKey
{
    public function __construct(
        private AddressKeyRepository $addressKeys,
        private MailboxKeyRepository $mailboxKeys,
    ) {
    }

    public function for(User $user, string $email): ?AddressKey
    {
        $email = strtolower(trim($email));
        $found = null;

        foreach ($this->addressKeys->findForUser($user) as $key) {
            if (AddressKeyStatus::Active !== $key->status) {
                continue;
            }

            foreach ($key->bindings as $binding) {
                if ($email !== strtolower($binding->email)) {
                    continue;
                }

                if (true === $binding->isPrimary) {
                    return $key;
                }

                $found ??= $key;
            }
        }

        return $found;
    }

    /**
     * The key a message from this account is signed with: the one for the
     * address it is sent from, or — when that address has none, or is not an
     * address at all (an IMAP account whose "email" is a display name) — the
     * first of the account's own addresses that has one, in the order the
     * account lists them.
     */
    public function forAccount(User $user, Account $account, string $address): ?AddressKey
    {
        $key = $this->for($user, $address);

        foreach ($account->ownedAddresses as $owned) {
            $key ??= $this->for($user, (string) $owned);
        }

        return $key;
    }

    /** The mailbox's active key, when it has one of its own (#1032). */
    public function mailbox(Account $account): ?MailboxKey
    {
        foreach ($this->mailboxKeys->findForAccount($account) as $key) {
            if (MailboxKeyStatus::Active === $key->status) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The key mail from $account goes out with, written by nobody in
     * particular: the Autocrypt header and the attached key of mail the
     * server builds. The mailbox's own, else its owner's for the address.
     */
    public function forMail(Account $account, string $address): AddressKey|MailboxKey|null
    {
        return $this->mailbox($account) ?? (null === $account->usr ? null : $this->for($account->usr, $address));
    }

    /**
     * The key $user signs with as $account: the mailbox's own when it has one,
     * their own for the address when the account is theirs (forAccount()),
     * and none for somebody else's mailbox without a key — a member's
     * personal key never signs for it.
     */
    public function forSender(User $user, Account $account, string $address): AddressKey|MailboxKey|null
    {
        $mailbox = $this->mailbox($account);

        if (null !== $mailbox) {
            return $mailbox;
        }

        return $user === $account->usr ? $this->forAccount($user, $account, $address) : null;
    }

    /**
     * The key a message to $email is encrypted to as one of the sender's own:
     * the mailbox's when $email is one of $account's addresses and it has a
     * key, else $user's own for it.
     */
    public function ownFor(User $user, ?Account $account, string $email): AddressKey|MailboxKey|null
    {
        if (null !== $account && true === in_array(strtolower(trim($email)), array_map('strtolower', $account->ownedAddresses), true)) {
            $mailbox = $this->mailbox($account);

            if (null !== $mailbox) {
                return $mailbox;
            }
        }

        return $this->for($user, $email);
    }

    /**
     * The binary key inside an ASCII-armored block, or null when it is not one.
     * What Autocrypt's keydata and an attached `.asc` are made of.
     */
    public static function dearmor(string $armored): ?string
    {
        if (1 !== preg_match('/-----BEGIN PGP PUBLIC KEY BLOCK-----\r?\n(?:[^\r\n]+\r?\n)*?\r?\n([A-Za-z0-9+\/=\s]+?)(?:\r?\n=[A-Za-z0-9+\/]{4})?\s*-----END PGP PUBLIC KEY BLOCK-----/', $armored, $match)) {
            return null;
        }

        $binary = base64_decode((string) preg_replace('/\s+/', '', $match[1]), true);

        return false === $binary || '' === $binary ? null : $binary;
    }
}

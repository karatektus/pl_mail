<?php

declare(strict_types=1);

namespace App\Service\Gmail;

use App\Entity\Mail\Account;

/**
 * Decides which account a Gmail API message payload belongs to.
 *
 * Gmail-specific address normalisation rules applied before any comparison:
 *   1. Lowercase the entire address.
 *   2. Strip the +tag suffix from the local part  (foo+bar@gmail.com → foo).
 *   3. Remove all dots from the local part        (f.o.o@gmail.com  → foo).
 *   4. Read googlemail.com as gmail.com           (foo@googlemail.com → foo@gmail.com).
 *
 * After normalisation karatektus@gmail.com, kara.te.ktus@gmail.com and
 * karatektus+newsletter@gmail.com all reduce to the same canonical form.
 *
 * ── Which addresses are an account's own (#823) ─────────────────────────────
 * Not only Account::$email. That is the address the account was connected
 * as, and a Google account's primary address can change underneath it — a
 * Workspace domain renamed, a Gmail address added to a Google account that
 * had none. Mail then arrives Delivered-To the new address, and compared
 * with $email alone it named nobody: received mail from another of the
 * user's own accounts was taken for that account's copy and left there.
 *
 * So an account's own addresses are, strongest first:
 *   - $email and its primary alias — always its own;
 *   - its other aliases that count for ownership (Account::$ownedAddresses)
 *     — its own unless another connected account claims the address. A
 *     Gmail account that sends as the user's work address must not take the
 *     work account's mail, which is what Gmailify attribution is for.
 * siblingMap() and ownAddresses() build the two sides of that by the same
 * rule; every comparison below goes through them.
 *
 * Entry points:
 *
 *   resolveReceivedAccount() — attribution for received mail (carrier vs the
 *                              accounts it collects for).
 *   sharesAddress()          — whether two accounts have an address in common.
 *   isAddressedToAccount()   — whether the headers name this account at all.
 *   isSentByAccount()        — sent mail (SENT label): checks From.
 */
final class GmailAddressFilter
{
    /**
     * Attribution for received mail on a Gmailify carrier.
     *
     * Gmail stamps its OWN address into Delivered-To when it ingests
     * fetched mail, so "Delivered-To: <carrier>" is NOT evidence the mail
     * was for the carrier — for those messages To/Cc is the stronger
     * signal. Resolution order:
     *
     *   1. A sibling appears in Delivered-To  → that sibling.
     *      (the original server's stamp survived — authoritative)
     *   2. The carrier appears in To/Cc       → carrier.
     *      (genuinely addressed to the Gmail address)
     *   3. A sibling appears in To/Cc         → that sibling.
     *      (fetched mail wearing only Gmail's own Delivered-To stamp)
     *   4. The carrier appears in Delivered-To → carrier.
     *      (BCC/list mail to the Gmail address — no other signal left)
     *   5. Nothing matches                    → null.
     *
     * Known limitation: BCC/list mail delivered to a sibling and fetched
     * by Gmail carries no sibling signal at all and lands on the carrier
     * via step 4 — imported and visible, just not re-attributed.
     *
     * @param array<string,string>  $headers                     lower-cased header name → value
     * @param array<string,Account> $siblingsByNormalisedEmail   normalisedEmail → Account
     */
    public function resolveReceivedAccount(
        array   $headers,
        Account $carrier,
        array   $siblingsByNormalisedEmail,
    ): ?Account {
        $carrierOwn = $this->ownAddresses($carrier, $siblingsByNormalisedEmail);

        $deliveredTo = $this->normalisedList($headers['delivered-to'] ?? '');
        $toCc        = array_merge(
            $this->normalisedList($headers['to'] ?? ''),
            $this->normalisedList($headers['cc'] ?? ''),
        );

        foreach ($deliveredTo as $norm) {
            if (true === isset($siblingsByNormalisedEmail[$norm])) {
                return $siblingsByNormalisedEmail[$norm];
            }
        }

        if ([] !== array_intersect($carrierOwn, $toCc)) {
            return $carrier;
        }

        foreach ($toCc as $norm) {
            if (true === isset($siblingsByNormalisedEmail[$norm])) {
                return $siblingsByNormalisedEmail[$norm];
            }
        }

        if ([] !== array_intersect($carrierOwn, $deliveredTo)) {
            return $carrier;
        }

        return null;
    }

    /**
     * Returns true when at least one Delivered-To (or, as a fallback, To)
     * address in the headers normalises to the same canonical form as
     * $account. Not attribution: Gmail's own Delivered-To stamp on collected
     * mail passes this test.
     *
     * @param array<string,string>  $headers                    lower-cased header name → value
     * @param array<string,Account> $siblingsByNormalisedEmail  see siblingMap()
     */
    public function isAddressedToAccount(array $headers, Account $account, array $siblingsByNormalisedEmail = []): bool
    {
        $own = $this->ownAddresses($account, $siblingsByNormalisedEmail);

        $deliveredTo = $headers['delivered-to'] ?? '';

        if ('' !== $deliveredTo) {
            return [] !== array_intersect($own, $this->normalisedList($deliveredTo));
        }

        return [] !== array_intersect($own, $this->normalisedList($headers['to'] ?? ''));
    }

    /**
     * Returns true when the From address in the headers normalises to the
     * same canonical form as $account.
     *
     * @param array<string,string>  $headers                    lower-cased header name → value
     * @param array<string,Account> $siblingsByNormalisedEmail  see siblingMap()
     */
    public function isSentByAccount(array $headers, Account $account, array $siblingsByNormalisedEmail = []): bool
    {
        $from = $headers['from'] ?? '';

        if ('' === $from) {
            return false;
        }

        return [] !== array_intersect(
            $this->ownAddresses($account, $siblingsByNormalisedEmail),
            $this->normalisedList($from),
        );
    }

    /**
     * Normalised address → account, for the accounts the carrier collects for
     * (Account::$gmailCollectedBy).
     *
     * Every address of theirs that counts for ownership, with one exception:
     * an alias the carrier also owns is left out — the carrier has that
     * address in its own mailbox, and a sibling's send-as for it is no
     * better a claim. A sibling's $email is never left out: one that is the
     * carrier's own is a Gmail mailbox connected twice, since the owner said
     * the carrier collects its mail. Until they had to say so, it could as
     * well be an account that only signs in with that address (#842).
     *
     * @param iterable<Account> $siblings the accounts $carrier collects for, $carrier not among them
     *
     * @return array<string,Account>
     */
    public function siblingMap(Account $carrier, iterable $siblings): array
    {
        $siblings   = true === is_array($siblings) ? $siblings : iterator_to_array($siblings, false);
        $carrierAll = array_merge($this->strongAddresses($carrier), $this->aliasAddresses($carrier));
        $map        = [];

        foreach ($siblings as $sibling) {
            foreach ($this->aliasAddresses($sibling) as $norm) {
                if (false === in_array($norm, $carrierAll, true)) {
                    $map[$norm] = $sibling;
                }
            }
        }

        // Second, so a sibling's $email beats any alias for it — the one
        // entry the map always had, kept exactly as it was.
        foreach ($siblings as $sibling) {
            if (null !== $sibling->email && '' !== trim($sibling->email)) {
                $map[$this->normalise($sibling->email)] = $sibling;
            }
        }

        return $map;
    }

    /**
     * The normalised addresses that are this account's own: $email and the
     * primary alias always, its other aliases unless $siblingsByNormalisedEmail
     * gives one to another account.
     *
     * @param array<string,Account> $siblingsByNormalisedEmail see siblingMap()
     *
     * @return list<string>
     */
    public function ownAddresses(Account $account, array $siblingsByNormalisedEmail = []): array
    {
        $own = $this->strongAddresses($account);

        foreach ($this->aliasAddresses($account) as $norm) {
            if (false === isset($siblingsByNormalisedEmail[$norm])) {
                $own[] = $norm;
            }
        }

        return array_values(array_unique($own));
    }

    /**
     * Apply Gmail normalisation to a raw email address or "Name <email>" string.
     * Returns the normalised local-part@domain string.
     */
    public function normalise(string $raw): string
    {
        $raw = trim($raw);

        // Extract bare address from "Name <email>" format.
        if (preg_match('/<([^>]+)>/', $raw, $m)) {
            $raw = $m[1];
        }

        $raw = strtolower($raw);

        $atPos = strrpos($raw, '@');

        if (false === $atPos) {
            return $raw;
        }

        $local  = substr($raw, 0, $atPos);
        $domain = substr($raw, $atPos + 1);

        // One mailbox, two spellings: Gmail delivers to name@googlemail.com
        // and name@gmail.com alike, and accounts from where the googlemail
        // domain was the only one still receive on it. Compared as different
        // addresses, mail to the old spelling belonged to nobody (#90).
        if ('googlemail.com' === $domain) {
            $domain = 'gmail.com';
        }

        // Strip +tag
        $plusPos = strpos($local, '+');
        if (false !== $plusPos) {
            $local = substr($local, 0, $plusPos);
        }

        // Remove all dots from local part (Gmail ignores them)
        $local = str_replace('.', '', $local);

        return $local . '@' . $domain;
    }

    /** Whether the two accounts have $email or a primary alias in common. */
    public function sharesAddress(Account $account, Account $other): bool
    {
        return [] !== array_intersect($this->strongAddresses($account), $this->strongAddresses($other));
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * $email and the primary alias, normalised.
     *
     * @return list<string>
     */
    private function strongAddresses(Account $account): array
    {
        $strong = [];

        foreach ([$account->email, $account->primaryAlias?->address] as $address) {
            if (null !== $address && '' !== trim($address)) {
                $strong[] = $this->normalise($address);
            }
        }

        return array_values(array_unique($strong));
    }

    /**
     * Every address that counts for ownership (Account::$ownedAddresses),
     * normalised, and only the ones that are addresses: before its aliases
     * are seeded, an account falls back to its username, and a password
     * login's username need not be an address at all.
     *
     * @return list<string>
     */
    private function aliasAddresses(Account $account): array
    {
        $aliases = [];

        foreach ($account->ownedAddresses as $address) {
            if (true === str_contains($address, '@')) {
                $aliases[] = $this->normalise($address);
            }
        }

        return array_values(array_unique($aliases));
    }

    /**
     * Split a raw address-list header and normalise every entry.
     *
     * @return list<string>
     */
    private function normalisedList(string $raw): array
    {
        $normalised = [];

        foreach ($this->splitAddressList($raw) as $addr) {
            $normalised[] = $this->normalise($addr);
        }

        return $normalised;
    }

    /**
     * Split a comma-separated address list into individual raw address strings.
     *
     * @return list<string>
     */
    private function splitAddressList(string $raw): array
    {
        if ('' === trim($raw)) {
            return [];
        }

        // Split on commas that are not inside angle brackets.
        $parts = preg_split('/,(?![^<]*>)/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts)));
    }
}

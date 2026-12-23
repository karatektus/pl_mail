<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;

/**
 * A compose default that is a list of addresses per sending address: Always
 * Bcc (#692) and Reply-To (#1237) are both one.
 *
 * Two levels, read the same way for both: the account's list, and per alias
 * an override read by its key's PRESENCE — an alias key holding an empty list
 * is the answer "none", and only an absent key falls through to the account.
 * What a list does on a draft differs, and stays with DefaultBccProvider and
 * DefaultReplyToProvider.
 *
 * Writing goes through here too (storeForAlias()), so an address's three
 * states mean the same wherever they are set.
 */
final readonly class DefaultAddressList
{
    /**
     * @param string                $accountKey the account's list in Account::$settings
     * @param \Closure(int): string $aliasKey   the override's key, from an alias id
     */
    private function __construct(
        private string   $accountKey,
        private \Closure $aliasKey,
    ) {
    }

    public static function bcc(): self
    {
        return new self(Account::SETTING_DEFAULT_BCC, Account::defaultBccAliasSetting(...));
    }

    public static function replyTo(): self
    {
        return new self(Account::SETTING_DEFAULT_REPLY_TO, Account::defaultReplyToAliasSetting(...));
    }

    /**
     * Store the account's own list.
     *
     * Nothing above the account to inherit from, so an empty list and no key
     * say the same thing — and no key is the one that keeps the bag free of a
     * setting nobody has.
     *
     * @param list<string> $addresses
     */
    public function storeForAccount(Account $account, array $addresses): void
    {
        if ([] === $addresses) {
            $account->unsetSetting($this->accountKey);

            return;
        }

        $account->setSetting($this->accountKey, $addresses);
    }

    /**
     * Change one address's list: `inherit` removes its key, so the account's
     * applies again; `own` starts a list of its own from the account's, so
     * the field opens on what was in force; a list is stored as its own,
     * empty included, which is the deliberate "none".
     *
     * @param 'inherit'|'own'|list<string> $change
     */
    public function storeForAlias(Account $account, int $aliasId, string|array $change): void
    {
        $key = ($this->aliasKey)($aliasId);

        if ('inherit' === $change) {
            $account->unsetSetting($key);

            return;
        }

        if ('own' === $change) {
            // Posted twice by a stale panel or client, it must not overwrite
            // a list that has been edited since with the account's.
            if (null === $account->getSetting($key)) {
                $account->setSetting($key, DefaultBccProvider::normalize($account->getSetting($this->accountKey)));
            }

            return;
        }

        $account->setSetting($key, $change);
    }

    /**
     * The addresses in force for one sending address, lowercased, never
     * containing the sending address itself.
     *
     * The address is matched against the account's aliases the way
     * SignatureProvider matches it, from the From selector's address string.
     *
     * @return list<string>
     */
    public function addressesFor(Account $account, ?string $address): array
    {
        $alias  = $this->aliasFor($account, $address);
        $stored = $account->getSetting($this->accountKey);

        if (null !== $alias && null !== $alias->id) {
            $override = $account->getSetting(($this->aliasKey)((int) $alias->id));

            // Present-but-empty is an answer: this address has none.
            if (null !== $override) {
                $stored = $override;
            }
        }

        $from = AddressHelper::email($address ?? $account->displayAddress ?? $account->email);

        // A Bcc to the sending address is a second Sent folder, a Reply-To to
        // it changes nothing — and copying the account's list onto an alias
        // is the easy way to set either up by accident.
        return array_values(array_filter(
            DefaultBccProvider::normalize($stored),
            static fn (string $listed): bool => $listed !== $from,
        ));
    }

    /**
     * Every sending address of every account, keyed by the From selector's
     * "accountId|address" token, mapped to its list — so the composer swaps
     * the list on a From change without asking the server. Built over the
     * same tokens as SignatureProvider::tokenMap(), catch-all wildcard
     * included, so that every option that has a signature also has an answer
     * here.
     *
     * @param iterable<Account> $accounts
     *
     * @return array<string, list<string>>
     */
    public function tokenMap(iterable $accounts): array
    {
        $map = [];

        foreach ($accounts as $account) {
            if (false === $account->sendEnabled) {
                continue;
            }

            $addresses = [];

            foreach ($account->sendableAliases as $alias) {
                $addresses[] = $alias->address;
            }

            $addresses[] = $account->displayAddress ?? $account->email ?? '';

            foreach ($addresses as $address) {
                if ('' === $address) {
                    continue;
                }

                $map[$account->id . '|' . $address] = $this->addressesFor($account, $address);
            }

            if ([] !== $account->catchAllDomains) {
                $map[$account->id . '|*'] = DefaultBccProvider::normalize($account->getSetting($this->accountKey));
            }
        }

        return $map;
    }

    private function aliasFor(Account $account, ?string $address): ?EmailAlias
    {
        $wanted = AddressHelper::email($address);

        if ('' === $wanted) {
            return null;
        }

        foreach ($account->aliases as $alias) {
            if (AddressHelper::email($alias->address) === $wanted) {
                return $alias;
            }
        }

        return null;
    }
}

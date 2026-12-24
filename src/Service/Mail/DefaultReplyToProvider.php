<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;

/**
 * Where replies to mail from one sending address go by default (#1237), and
 * putting that on a draft.
 *
 * The case it serves: a shared or group address that sends, while the answers
 * belong in somebody's own mailbox. Set once for the address rather than
 * typed into every message.
 *
 * SHAPED LIKE DefaultBccProvider, ON PURPOSE
 * ──────────────────────────────────────────
 * The same two levels, read by one DefaultAddressList, so the two defaults on
 * one settings card cannot disagree about which list is in force. A class of
 * its own only where the two differ: a Bcc is a recipient, merged into a row
 * and kept out of To and Cc; a Reply-To sends nobody anything and is set
 * whole (applyTo()).
 *
 * IN THE FIELD, NOT ADDED AT SEND
 * ───────────────────────────────
 * For DefaultBccProvider's reason: the Reply-To row opens filled, where the
 * sender sees it and can clear it for one message, and a reopened draft keeps
 * what was left in it. Asked when a window is built, never when a saved draft
 * is loaded.
 */
final readonly class DefaultReplyToProvider
{
    private DefaultAddressList $list;

    public function __construct()
    {
        $this->list = DefaultAddressList::replyTo();
    }

    /**
     * The Reply-To list in force for one sending address. See
     * DefaultAddressList::addressesFor().
     *
     * @return list<string>
     */
    public function addressesFor(Account $account, ?string $address): array
    {
        return $this->list->addressesFor($account, $address);
    }

    /**
     * Put the default Reply-To on a draft that is being built, unless it has
     * one already: a Reply-To is set whole, so one the draft brought (a
     * mailto: link, a JMAP client) is not mixed with the default.
     */
    public function applyTo(Message $draft, Account $account, ?string $from): void
    {
        if ([] !== ($draft->replyToAddresses ?? [])) {
            return;
        }

        $addresses = $this->addressesFor($account, $from ?? $account->displayAddress);

        $draft->replyToAddresses = [] === $addresses
            ? null
            : array_map(static fn (string $address): array => ['name' => null, 'address' => $address], $addresses);
    }

    /**
     * Every From option's Reply-To list. See DefaultAddressList::tokenMap().
     *
     * @param iterable<Account> $accounts
     *
     * @return array<string, list<string>>
     */
    public function tokenMap(iterable $accounts): array
    {
        return $this->list->tokenMap($accounts);
    }
}

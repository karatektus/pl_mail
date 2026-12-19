<?php

declare(strict_types=1);

namespace App\Jmap\Method\Rule;

use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Jmap\Protocol\Exception\MethodException;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Service\Rule\MailboxRuleScopes;

/**
 * Whose rules a person reaches over JMAP (#1121), the same as on the Filters
 * page: their own, and the own rules of each shared mailbox they manage
 * (#1016).
 */
final readonly class MailRuleScope
{
    public function __construct(
        private MailRuleRepository $rules,
        private AccountRepository  $accounts,
        private LabelRepository    $labels,
        private MailboxRuleScopes  $mailboxes,
    ) {
    }

    /**
     * Every rule the person edits: their own in order, then each mailbox's.
     *
     * @return list<MailRule>
     */
    public function all(User $user): array
    {
        $all = $this->rules->findForUserOrdered($user);

        foreach ($this->mailboxes->manageable($user) as $mailbox) {
            array_push($all, ...$this->rules->findForMailboxOrdered($mailbox));
        }

        return $all;
    }

    /** @return list<string> the account ids of the mailboxes whose own rules the person edits */
    public function mailboxIds(User $user): array
    {
        return array_map(static fn (Account $account): string => (string) $account->id, $this->mailboxes->manageable($user));
    }

    public function editable(string $id, User $user): ?MailRule
    {
        $rule = 1 === preg_match('/^\d{1,9}$/', $id) ? $this->rules->find((int) $id) : null;

        if (null === $rule) {
            return null;
        }

        if (true === $rule->ofMailbox) {
            return null !== $rule->account && true === $this->mailboxes->mayEdit($user, $rule->account) ? $rule : null;
        }

        return $rule->usr?->id === $user->id ? $rule : null;
    }

    /**
     * The account a write names: for a personal rule one of the person's own,
     * not a mailbox that keeps its own rules, or null for every account; for
     * a mailbox's own rule a mailbox they manage, never null.
     */
    public function account(mixed $id, User $user, bool $ofMailbox): ?Account
    {
        if (null === $id && false === $ofMailbox) {
            return null;
        }

        $account = is_string($id) && 1 === preg_match('/^\d{1,9}$/', $id) ? $this->accounts->find((int) $id) : null;

        $fits = null !== $account && (true === $ofMailbox
            ? $this->mailboxes->mayEdit($user, $account)
            : $account->usr?->id === $user->id && false === $account->ownsLabels);

        if (false === $fits) {
            throw new MethodException('invalidProperties', true === $ofMailbox
                ? sprintf('"accountId" must be a shared mailbox whose filters you manage; "%s" is not.', is_scalar($id) ? (string) $id : 'null')
                : sprintf('"accountId" must be one of your own mail accounts, or null for every account; "%s" is not.', is_scalar($id) ? (string) $id : get_debug_type($id)));
        }

        return $account;
    }

    /**
     * The labels a rule's conditions may name, by id: the person's own, or a
     * mailbox's and its owner's system labels — what the page offers.
     *
     * @return array<int, true>
     */
    public function labelIds(User $user, ?Account $mailbox): array
    {
        $labels = null === $mailbox ? $this->labels->findForUserTreeOrdered($user) : $this->mailboxes->labelsFor($mailbox);

        return array_fill_keys(array_values(array_filter(array_map(static fn (Label $label): ?int => $label->id, $labels))), true);
    }

    /** Whose things a mailbox's rule counts and acts with: its owner (#1016). */
    public function subject(User $user, ?Account $mailbox): User
    {
        return $mailbox->usr ?? $user;
    }
}

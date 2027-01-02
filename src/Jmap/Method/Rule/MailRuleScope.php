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
use App\Service\Label\LabelGroups;
use App\Service\Rule\FilterCopies;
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
        private LabelGroups        $groups,
        private FilterCopies       $copies,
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

        // Not the copies of the person's own filters (#1347): they are the
        // filter's, and its runsOn says where they are.
        foreach ($this->mailboxes->manageable($user) as $mailbox) {
            foreach ($this->rules->findForMailboxOrdered($mailbox) as $rule) {
                if (null === $rule->template?->usr || $rule->template->usr->id !== $user->id) {
                    $all[] = $rule;
                }
            }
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
        // A person's filter names any row of their merged list, by any of its
        // labels (#1347); each copy takes its mailbox's own with the path.
        $labels = null === $mailbox
            ? [...$this->labels->findRoleLabelsForUser($user), ...array_merge([], ...array_map(static fn ($group): array => $group->members, $this->groups->flattened($user, merged: true)))]
            : $this->mailboxes->labelsFor($mailbox);

        return array_fill_keys(array_values(array_filter(array_map(static fn (Label $label): ?int => $label->id, $labels))), true);
    }

    /**
     * Where each of the person's filters runs (#1347), by the filter's id.
     *
     * @param list<MailRule> $rules
     *
     * @return array<int, list<Account>>
     */
    public function runsOn(array $rules): array
    {
        return $this->copies->runsOn(array_values(array_filter($rules, static fn (MailRule $rule): bool => false === $rule->ofMailbox)));
    }

    /**
     * A client's runsOn, as account ids: every one a mailbox whose filters
     * the person edits.
     *
     * @return list<int>
     */
    public function runsOnIds(mixed $ids, User $user): array
    {
        $editable = array_map('intval', $this->mailboxIds($user));

        if (false === is_array($ids) || false === array_is_list($ids)) {
            throw new MethodException('invalidProperties', '"runsOn" must be a list of account ids.');
        }

        $clean = [];

        foreach ($ids as $id) {
            $number = is_string($id) && 1 === preg_match('/^\d{1,9}$/', $id) ? (int) $id : null;

            if (null === $number || false === in_array($number, $editable, true)) {
                throw new MethodException('invalidProperties', sprintf('"runsOn" names "%s", which is not a mailbox whose filters you manage.', is_scalar($id) ? (string) $id : 'null'));
            }

            $clean[] = $number;
        }

        return array_values(array_unique($clean));
    }

    /** Whose things a mailbox's rule counts and acts with: its owner (#1016). */
    public function subject(User $user, ?Account $mailbox): User
    {
        return $mailbox->usr ?? $user;
    }
}

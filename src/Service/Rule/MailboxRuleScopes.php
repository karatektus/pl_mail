<?php

declare(strict_types=1);

namespace App\Service\Rule;

use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Service\Mail\MailboxAccess;

/**
 * The shared mailboxes whose own rules (#1016) somebody edits on their
 * Filters page: the ones that own their labels, among their own and those
 * shared with them with Manage.
 */
final readonly class MailboxRuleScopes
{
    public function __construct(
        private AccountRepository  $accounts,
        private MailboxAccess      $access,
        private MailRuleRepository $rules,
        private LabelRepository    $labels,
    ) {
    }

    /** @return list<Account> */
    public function manageable(User $user): array
    {
        $own = array_filter(
            $this->accounts->findForUserOrdered($user),
            static fn (Account $account): bool => true === $account->ownsLabels,
        );

        $shared = array_map(
            static fn (array $entry): Account => $entry['account'],
            array_filter(
                $this->access->sharedWith($user),
                static fn (array $entry): bool => true === $entry['account']->ownsLabels && true === $entry['rights']->mayManage(),
            ),
        );

        return [...array_values($own), ...array_values($shared)];
    }

    public function mayEdit(User $user, Account $account): bool
    {
        return true === $account->ownsLabels && true === $this->access->rightsFor($user, $account)->mayManage();
    }

    /**
     * One section per mailbox, for the list.
     *
     * @return list<array{account: Account, rules: list<MailRule>, labels: list<Label>}>
     */
    public function sections(User $user): array
    {
        return array_map(
            fn (Account $account): array => [
                'account' => $account,
                // Not the copies of the reader's own filters (#1347): those
                // are the filter's, and its row says where it runs.
                'rules'   => array_values(array_filter(
                    $this->rules->findForMailboxOrdered($account),
                    static fn (MailRule $rule): bool => null === $rule->template?->usr || $rule->template->usr->id !== $user->id,
                )),
                'labels'  => $this->labelsFor($account),
            ],
            $this->manageable($user),
        );
    }

    /**
     * What a mailbox's rule may name: its own labels, and its owner's system
     * labels, which its mail wears.
     *
     * @return list<Label>
     */
    public function labelsFor(Account $account): array
    {
        return [
            ...(null === $account->usr ? [] : $this->labels->findRoleLabelsForUser($account->usr)),
            ...$this->labels->findForAccountTreeOrdered($account),
        ];
    }
}

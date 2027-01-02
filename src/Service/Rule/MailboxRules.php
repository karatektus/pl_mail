<?php

declare(strict_types=1);

namespace App\Service\Rule;

use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Service\Label\LabelForMailbox;
use App\Service\Label\LabelResolver;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A shared mailbox's rules become its own (#1016), when its labels do.
 *
 * From then on only the mailbox's own rules run on its mail, so its owner's
 * rules that reached it go over to it, in their order:
 *
 *   - a rule limited to this mailbox moves, id and run history and all;
 *   - a rule for every account is copied, limited to the mailbox, and the
 *     copy remembers the original (MailRule::$template, #1347). The original
 *     goes on running on the owner's accounts that do not own their labels
 *     yet; once every one of them does, it runs nowhere itself and is only
 *     what its copies came from.
 *
 * The labels they name, in actions and in conditions, are pointed at the
 * mailbox's: the label a split made (MailboxLabels hands the map over), or
 * the mailbox's label at the same path, made if missing. System labels stay
 * the owner's, which is what the mailbox's mail wears.
 */
final readonly class MailboxRules
{
    public function __construct(
        private MailRuleRepository     $rules,
        private LabelRepository        $labels,
        private LabelResolver          $resolver,
        private EntityManagerInterface $em,
        private LabelForMailbox        $labelsForMailbox,
    ) {
    }

    /**
     * @param array<int, int> $labelMap the owner's label id => the mailbox's, for labels split off
     */
    public function adopt(Account $account, array $labelMap): void
    {
        $owner = $account->usr;

        if (null === $owner) {
            return;
        }

        $position = $this->rules->nextSortOrder($account);

        // The mailbox's labels have just moved: read them afresh.
        $this->labelsForMailbox->reset();

        foreach ($this->rules->findForUserOrdered($owner) as $rule) {
            if ($rule->account === $account) {
                $rule->usr = null;
            } elseif (null === $rule->account) {
                $rule = $this->copy($rule, $account);
            } else {
                continue;
            }

            $rule->sortOrder  = $position++;
            $rule->actions    = $this->relabelActions($rule->actions, $account, $labelMap);
            $rule->conditions = $this->relabelConditions($rule->conditions, $account, $labelMap);
        }

        $this->em->flush();
    }

    /**
     * The mailbox's copy of a person's filter made or brought in step with it
     * (#1347): the same name, conditions, actions and switches, the labels
     * they name pointed at the mailbox's own with the same path. A new copy
     * goes last in the mailbox's order. Not flushed.
     */
    public function writeCopy(MailRule $template, Account $account, ?MailRule $copy = null): MailRule
    {
        $isNew = null === $copy;
        $copy  = $this->copy($template, $account, $copy);

        $copy->actions    = $this->relabelActions($copy->actions, $account, []);
        $copy->conditions = $this->relabelConditions($copy->conditions, $account, []);

        if ($isNew) {
            $copy->sortOrder = $this->rules->nextSortOrder($account);
        }

        return $copy;
    }

    private function copy(MailRule $rule, Account $account, ?MailRule $copy = null): MailRule
    {
        $copy ??= new MailRule();

        $copy->account        = $account;
        $copy->usr            = null;
        $copy->name           = $rule->name;
        $copy->conditions     = $rule->conditions;
        $copy->actions        = $rule->actions;
        $copy->isEnabled      = $rule->isEnabled;
        $copy->stopProcessing = $rule->stopProcessing;
        $copy->template       = $rule;

        $this->em->persist($copy);

        return $copy;
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @param array<int, int>            $labelMap
     *
     * @return list<array<string, mixed>>
     */
    private function relabelActions(array $actions, Account $account, array $labelMap): array
    {
        foreach ($actions as $index => $action) {
            if (true === is_int($action['labelId'] ?? null)) {
                $actions[$index]['labelId'] = $this->mailboxLabelId($action['labelId'], $account, $labelMap);
            }
        }

        return $actions;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, int>      $labelMap
     *
     * @return array<string, mixed>
     */
    private function relabelConditions(array $node, Account $account, array $labelMap): array
    {
        if (true === is_array($node['conditions'] ?? null)) {
            foreach ($node['conditions'] as $index => $child) {
                if (true === is_array($child)) {
                    $node['conditions'][$index] = $this->relabelConditions($child, $account, $labelMap);
                }
            }

            return $node;
        }

        $id = $node['hasLabel'] ?? null;

        if (true === is_int($id) || (true === is_string($id) && true === ctype_digit($id))) {
            $node['hasLabel'] = $this->mailboxLabelId((int) $id, $account, $labelMap);
        }

        return $node;
    }

    /** @param array<int, int> $labelMap */
    private function mailboxLabelId(int $id, Account $account, array $labelMap): int
    {
        if (true === isset($labelMap[$id])) {
            return $labelMap[$id];
        }

        $label = $this->labels->find($id);

        // Gone, a system label, or the mailbox's already. Another mailbox's
        // label (a row of the merged list, #1347) names a path like the
        // person's own does.
        if (false === $label instanceof Label || null !== $label->role || $label->account === $account) {
            return $id;
        }

        // The mailbox's label with the path as the label list matches it,
        // case and Unicode form aside (LabelPathKey), so "invoices" on the
        // mailbox is the copy's "Invoices" and no second one is made.
        $own = $this->labelsForMailbox->forLabelling($label, $account);

        if (null !== $own) {
            return (int) $own->id;
        }

        /** @var non-empty-list<string> $segments */
        $segments = explode('/', $label->fullName);
        $target   = $this->resolver->path($segments, $account);

        if (null === $target->id) {
            $this->em->flush();
        }

        return (int) $target->id;
    }
}

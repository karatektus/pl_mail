<?php

declare(strict_types=1);

namespace App\Service\Rule;

use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * One filter, ticked per mailbox (#1347).
 *
 * Every mailbox owns its labels and runs its own rules, so a person's filter
 * runs nowhere itself: it is the template, and each mailbox it is ticked for
 * runs a copy that remembers it (MailRule::$template). Saving the filter
 * brings the copies in step — made where a mailbox is ticked, rewritten where
 * one was, removed where it was unticked — on the mailboxes the person may
 * edit the rules of (MailboxRuleScopes). A copy on any other mailbox is left
 * to whoever manages that one.
 *
 * A copy edited on its own, from the mailbox's section of the list, stops
 * being one: it no longer says what the filter says (MailRuleController).
 */
final readonly class FilterCopies
{
    public function __construct(
        private MailRuleRepository     $rules,
        private MailboxRules           $mailboxRules,
        private MailboxRuleScopes      $scopes,
        private RuleActionSanitizer    $sanitizer,
        private EntityManagerInterface $em,
        private AccountRepository      $accounts,
    ) {
    }

    /**
     * The mailboxes each filter runs on, by the filter's id.
     *
     * @param list<MailRule> $templates
     *
     * @return array<int, list<Account>>
     */
    public function runsOn(array $templates): array
    {
        $runsOn = [];

        foreach ($this->rules->findCopiesOf($templates) as $copy) {
            if (null !== $copy->template && null !== $copy->account) {
                $runsOn[(int) $copy->template->id][] = $copy->account;
            }
        }

        return $runsOn;
    }

    /**
     * What a new filter is ticked for: every mailbox of the person's own
     * whose rules they edit. A shared one is ticked by hand.
     *
     * @return list<Account>
     */
    public function defaultTicks(User $user): array
    {
        return array_values(array_filter(
            $this->scopes->manageable($user),
            static fn (Account $account): bool => $account->usr === $user,
        ));
    }

    /**
     * Brings the copies in step with the filter, on the mailboxes the person
     * edits. Flushes.
     *
     * @param list<int> $tickedIds the mailboxes ticked, by id
     */
    public function apply(MailRule $template, User $user, array $tickedIds): void
    {
        $copies = [];

        foreach ($this->rules->findCopiesOf([$template]) as $copy) {
            $copies[(int) $copy->account?->id] = $copy;
        }

        foreach ($this->scopes->manageable($user) as $account) {
            $id   = (int) $account->id;
            $copy = $copies[$id] ?? null;

            if (false === in_array($id, $tickedIds, true)) {
                if (null !== $copy) {
                    $this->em->remove($copy);
                }

                continue;
            }

            $copy = $this->mailboxRules->writeCopy($template, $account, $copy);

            // What the mailbox may carry: its labels, and its owner's
            // categories and connections only where the owner is the author.
            // No rule to carry actions over from: the copy's are the
            // filter's, just written, and would pass as carried.
            $copy->actions = $this->sanitizer->mailbox($copy->actions, $account, $user);
        }

        $this->em->flush();
    }

    /** @return list<int> the mailboxes the filter runs on now, by id */
    public function tickedIds(MailRule $template): array
    {
        return array_map(static fn (Account $account): int => (int) $account->id, $this->runsOn([$template])[(int) $template->id] ?? []);
    }

    /**
     * What "apply to existing mail" queues for a person's filter: its copies
     * on the mailboxes the person edits, each walking its own mailbox's mail.
     * Not one already running.
     *
     * @return list<MailRule>
     */
    public function toRun(MailRule $template, User $user): array
    {
        return array_values(array_filter(
            $this->rules->findCopiesOf([$template]),
            fn (MailRule $copy): bool => false === $copy->runState->isBusy()
                && null !== $copy->account
                && true === $this->scopes->mayEdit($user, $copy->account),
        ));
    }

    /**
     * Whether a person's filter for every account still runs itself: on an
     * account of theirs that does not own its labels yet, before the
     * upgrade (#1347 step 1) reached it.
     */
    public function runsItself(MailRule $template): bool
    {
        if (null === $template->usr || null !== $template->account) {
            return null !== $template->usr;
        }

        foreach ($this->accounts->findForUserOrdered($template->usr) as $account) {
            if (false === $account->ownsLabels) {
                return true;
            }
        }

        return false;
    }

    /** The copies on the mailboxes the person edits go with the filter. Not flushed. */
    public function removeWith(MailRule $template, User $user): void
    {
        $editable = array_map(static fn (Account $account): int => (int) $account->id, $this->scopes->manageable($user));

        foreach ($this->rules->findCopiesOf([$template]) as $copy) {
            if (true === in_array((int) $copy->account?->id, $editable, true)) {
                $this->em->remove($copy);
            }
        }
    }
}

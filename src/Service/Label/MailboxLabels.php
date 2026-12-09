<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Domain\DTO\Push\NotifyScope;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Service\Mail\MailChangeRecorder;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A shared mailbox's labels become its own (#1014).
 *
 * Until it is shared, a mailbox's folders and tags are its owner's labels, the
 * way every account's are: one "Receipts" across all of a person's accounts.
 * Shared, they would stay the owner's — members could see them but nothing
 * they did with them would be the mailbox's, and they would go with the owner.
 * So on the first access row they move to the mailbox:
 *
 *   - a label on this mailbox alone, and everything under it, moves as it is:
 *     same id, same binding, the mail keeps it;
 *   - a label the owner also has on other accounts is split, the way #690's
 *     rename for one account splits it: the mailbox gets a label of its own by
 *     that name, this mailbox's binding and mail move to it, and the owner's
 *     other accounts keep theirs.
 *
 * A rule of the owner's limited to this mailbox that applied the old label
 * applies the mailbox's after a split, and a notification switch for it is
 * turned on for the new one too, as LabelSplitter does. A rule for every
 * account keeps the owner's label, which is still theirs everywhere else.
 *
 * System labels are not touched. They are views across a person's accounts,
 * and members reach them narrowed to the mailbox already.
 *
 * Done once: Account::$ownsLabels records it, and from then on the sync files
 * new folders under the mailbox's labels (Account::$labelOwner).
 */
final readonly class MailboxLabels
{
    public function __construct(
        private LabelRepository        $labels,
        private MailRuleRepository     $rules,
        private LabelResolver          $resolver,
        private MailChangeRecorder     $changes,
        private EntityManagerInterface $em,
    ) {
    }

    public function adopt(Account $account): void
    {
        if (true === $account->ownsLabels) {
            return;
        }

        $owner = $account->usr;

        foreach ($this->labels->findPersonalBoundToAccount($account) as $label) {
            // Moved already, with a label above it.
            if (true === $label->ofMailbox) {
                continue;
            }

            $parent = $this->counterpart($label->parent, $account);

            if (true === $this->onlyOn($label, $account)
                && null === $this->labels->findOneChildByName($account, $parent, (string) $label->name)) {
                $this->moveInPlace($label, $account, $parent);

                continue;
            }

            $this->split($label, $account, $parent, $owner);
        }

        $account->ownsLabels = true;

        $this->em->flush();

        $this->resolver->forgetPaths($account);

        if (null !== $owner) {
            $this->resolver->forgetPaths($owner);
        }
    }

    /**
     * Where a label's parent is among the mailbox's labels: the parent
     * itself if it moved already, else the mailbox's label at its path, made
     * if missing.
     */
    private function counterpart(?Label $parent, Account $account): ?Label
    {
        if (null === $parent) {
            return null;
        }

        if ($parent->account === $account) {
            return $parent;
        }

        /** @var non-empty-list<string> $segments */
        $segments = explode('/', $parent->fullName);

        return $this->resolver->path($segments, $account);
    }

    /** The label and everything under it become the mailbox's, ids and all. */
    private function moveInPlace(Label $label, Account $account, ?Label $parent): void
    {
        if ($label->parent !== $parent) {
            $label->parent?->removeChild($label);
            $parent?->addChild($label);
            $label->parent = $parent;
        }

        $this->ownAll($label, $account);
    }

    private function ownAll(Label $label, Account $account): void
    {
        $label->owner = $account;

        $this->changes->labelChanged($label);

        foreach ($label->children as $child) {
            $this->ownAll($child, $account);
        }
    }

    /**
     * The mailbox gets its own label by this name; this mailbox's binding and
     * mail go to it, and the owner keeps theirs for their other accounts.
     */
    private function split(Label $label, Account $account, ?Label $parent, ?User $owner): void
    {
        $target = $this->labels->findOneChildByName($account, $parent, (string) $label->name);

        if (null === $target) {
            $target            = new Label();
            $target->owner     = $account;
            $target->parent    = $parent;
            $target->name      = $label->name;
            $target->color     = $label->color;
            $target->isVisible = $label->isVisible;

            $this->em->persist($target);
        }

        $binding = $label->bindingFor($account);

        if (null !== $binding && null === $target->bindingFor($account)) {
            $label->removeBinding($binding);
            $binding->label = $target;
        }

        $this->em->flush();

        $this->labels->moveAccountMessagesAndThreads($account, $label, $target);

        if (null !== $binding && $binding->label !== $target) {
            // The mailbox already had a label by this name, bound here: the
            // owner's binding has nothing left to stand for on this mailbox.
            $label->removeBinding($binding);
            $this->em->remove($binding);
        }

        $this->changes->labelChanged($target);
        $this->carryPersonalSettings($label, $target, $account, $owner);
    }

    private function carryPersonalSettings(Label $from, Label $to, Account $account, ?User $owner): void
    {
        foreach ($this->rules->findBy(['account' => $account]) as $rule) {
            $actions = $rule->actions;
            $changed = false;

            foreach ($actions as $index => $action) {
                if (true === is_array($action) && ($action['labelId'] ?? null) === $from->id) {
                    $actions[$index]['labelId'] = $to->id;
                    $changed                    = true;
                }
            }

            if (true === $changed) {
                $rule->actions = $actions;
            }
        }

        if (null !== $owner && true === $owner->notifiesFor(NotifyScope::label((int) $from->id))) {
            $owner->notifyScopes = [...$owner->notifyScopes, NotifyScope::label((int) $to->id)];
        }
    }

    /** Whether this label and everything under it are on this account alone, or on none. */
    private function onlyOn(Label $label, Account $account): bool
    {
        foreach ($label->bindings as $binding) {
            if ($binding->account !== $account) {
                return false;
            }
        }

        foreach ($label->children as $child) {
            if (false === $this->onlyOn($child, $account)) {
                return false;
            }
        }

        return true;
    }
}

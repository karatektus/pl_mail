<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Domain\DTO\Push\NotifyScope;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Rule\MailboxRules;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A mailbox's labels become its own (#1014, #1347).
 *
 * A mailbox's folders and tags used to be its owner's labels: one "Receipts"
 * across all of a person's accounts. Shared, they would have stayed the
 * owner's — members could see them but nothing they did with them would be
 * the mailbox's, and they would go with the owner. So they moved to the
 * mailbox on its first access row. Since #1347 every mailbox owns its labels,
 * shared or not, and where a person sees them no longer hangs on who owns
 * them: a new account is adopted when it is added (AccountCreator,
 * OAuthAccountLinker), the ones from before by MailboxLabelsUpgradeTask, and
 * the calls on sharing find the work done. The move:
 *
 *   - a label on this mailbox alone, and everything under it, moves as it is:
 *     same id, same binding, the mail keeps it;
 *   - a label the owner also has on other accounts is split, the way #690's
 *     rename for one account splits it: the mailbox gets a label of its own by
 *     that name, this mailbox's binding and mail move to it, and the owner's
 *     other accounts keep theirs.
 *
 * A notification switch for a split label is turned on for the new one too,
 * as LabelSplitter does. The owner's rules that reached the mailbox become
 * its own, pointed at its labels: see MailboxRules (#1016).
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
        private MailboxRules           $rules,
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

        /** @var array<int, int> $map the owner's label id => the mailbox's */
        $map = [];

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

            $map[(int) $label->id] = $this->split($label, $account, $parent, $owner);
        }

        $account->ownsLabels = true;

        $this->em->flush();

        // The rules go with the labels (#1016): only the mailbox's run on its
        // mail from here on.
        $this->rules->adopt($account, $map);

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
     *
     * @return int the mailbox's label id, for the rules that named the owner's
     */
    private function split(Label $label, Account $account, ?Label $parent, ?User $owner): int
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
        $this->carryNotifications($label, $target, $owner);

        return (int) $target->id;
    }

    /** A notification switch for the owner's label is turned on for the mailbox's too. */
    private function carryNotifications(Label $from, Label $to, ?User $owner): void
    {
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

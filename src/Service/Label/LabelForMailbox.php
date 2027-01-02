<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Domain\Helper\LabelPathKey;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Which label a mailbox's mail gets when somebody picks one from the merged
 * label list (#1347).
 *
 * A row of the list is several labels, one per mailbox, and a label fits one
 * mailbox's mail only (LabelFit). Picking "Invoices" for mail of two mailboxes
 * means each mailbox's own "Invoices": the one it has with that path, case and
 * Unicode form aside, or — for "Label as" — one made there now, with the
 * picked label's name and colour, and its parents the same way. A label of
 * the person's that is on no mailbox yet (made from LABELS' "+") is resolved
 * the same way on first use, and stays the person's: it keeps its place in
 * their list and the rules that name it.
 *
 * A folder is never made here: moving mail takes the path that is there
 * (existing()), and a mailbox without it refuses, as before.
 */
final class LabelForMailbox implements ResetInterface
{
    /** @var array<string, list<Label>> owner key => that owner's custom labels */
    private array $owned = [];

    public function __construct(
        private readonly LabelRepository          $labels,
        private readonly EntityManagerInterface   $em,
        private readonly LabelStructurePropagator $structure,
    ) {
    }

    public function reset(): void
    {
        $this->owned = [];
    }

    /**
     * The mailbox's label for the path of $label, made if it has none.
     * Flushes what it makes; system labels are returned as they are.
     *
     * Made only in a mailbox that owns its labels, as every one does after
     * the upgrade (MailboxLabelsUpgradeTask). One that does not yet takes its
     * owner's labels, and a label of a person is not made for them by
     * somebody else: null, and the mail is refused as before (#1014).
     */
    public function forLabelling(Label $label, Account $account): ?Label
    {
        $found = $this->find($label, $account);

        if (null !== $found || false === $account->ownsLabels) {
            return $found;
        }

        return $this->make($label, $account);
    }

    /**
     * The mailbox's label for the path of $label, or null where it has none:
     * what mail is moved to, and what a label taken off takes off.
     */
    public function existing(Label $label, Account $account): ?Label
    {
        return $this->find($label, $account);
    }

    private function find(Label $label, Account $account): ?Label
    {
        if (null !== $label->role || true === LabelFit::fits($label, $account)) {
            return $label;
        }

        $key = LabelPathKey::of($label->fullName);

        foreach ($this->ownedBy(self::ownerFor($account)) as $candidate) {
            if (LabelPathKey::of($candidate->fullName) === $key) {
                return $candidate;
            }
        }

        return null;
    }

    private function make(Label $label, Account $account): Label
    {
        $parent = null === $label->parent ? null : ($this->find($label->parent, $account) ?? $this->make($label->parent, $account));

        $made            = new Label();
        $made->owner     = self::ownerFor($account);
        $made->name      = $label->name;
        $made->color     = $label->color;
        $made->parent    = $parent;
        $made->isVisible = true;

        $this->em->persist($made);
        $this->em->flush();

        $this->structure->created($made);

        $this->owned[self::keyOf($made->owner)][] = $made;

        return $made;
    }

    /** Whose labels go on the mailbox's mail: its own once it owns them, else its owner's. */
    private static function ownerFor(Account $account): User|Account
    {
        return true === $account->ownsLabels || null === $account->usr ? $account : $account->usr;
    }

    /** @return list<Label> */
    private function ownedBy(User|Account $owner): array
    {
        return $this->owned[self::keyOf($owner)] ??= $this->labels->findCustomOfOwner($owner);
    }

    private static function keyOf(User|Account|null $owner): string
    {
        return ($owner instanceof Account ? 'a' : 'u') . (int) $owner?->id;
    }
}

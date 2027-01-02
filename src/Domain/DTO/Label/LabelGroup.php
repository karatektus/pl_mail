<?php

declare(strict_types=1);

namespace App\Domain\DTO\Label;

use App\Domain\Helper\LabelPathKey;
use App\Entity\Label\Label;

/**
 * One row of the merged label list (#1347): every label the reader sees that
 * has the same path, whichever mailbox or person owns each.
 *
 * Nothing is stored for it. A label belongs to its mailbox; the row is how
 * one person's sidebar shows the labels of the mailboxes in their inbox, and
 * LabelGroups builds it again on every request. Opening it lists the mail of
 * every member; its number is theirs added up, which counts no conversation
 * twice because a conversation belongs to one account and each member label
 * to one owner.
 *
 * Not readonly: the tree is put together after the groups exist, a child
 * pointing at its parent and the parent listing its children.
 */
final class LabelGroup
{
    public ?self $parent = null;

    /** @var list<self> */
    public private(set) array $children = [];

    /** The reader's own colour for the row (User::labelRow()), over the first member's. */
    public ?string $readerColor = null;

    /** Whether the reader hid the row from their list (User::labelRow()). */
    public bool $readerHidden = false;

    /**
     * @param string            $key     LabelPathKey of the path, with a suffix when one owner has two labels it cannot tell apart
     * @param non-empty-list<Label> $members the reader's own label first, then the mailboxes' in the reader's order
     */
    public function __construct(
        public readonly string $key,
        public readonly array  $members,
    ) {
    }

    /** The name shown: the first member's, so the reader's own spelling wins over a mailbox's. */
    public string $name {
        get => (string) $this->members[0]->name;
    }

    /** The path the row opens, in the first member's spelling. */
    public string $path {
        get => $this->members[0]->fullName;
    }

    /** The reader's colour for the row, else the first member's. */
    public ?string $color {
        get => $this->readerColor ?? $this->members[0]->color;
    }

    /**
     * What the reader's own look for the row is kept under: the path, case
     * and Unicode form aside, without the suffix of a split row — both
     * spellings and every mailbox's row kept apart share one look.
     */
    public string $pathKey {
        get => LabelPathKey::of($this->members[0]->fullName);
    }

    public int $depth {
        get => null === $this->parent ? 0 : $this->parent->depth + 1;
    }

    /** @var list<int> the members' label ids, for the list and the counts */
    public array $ids {
        get => array_map(static fn (Label $label): int => (int) $label->id, $this->members);
    }

    public function addChild(self $child): void
    {
        $child->parent    = $this;
        $this->children[] = $child;
    }

    /** Whether this label is one of the row's. */
    public function has(Label $label): bool
    {
        return true === in_array($label, $this->members, true);
    }
}

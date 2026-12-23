<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Label\AccountFolderTree;
use App\Service\Label\LabelKinds;
use App\Service\Mail\SidebarCounts;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `move_labels(labels, account?)` and `tag_labels(labels, account?)`: the
 * labels the "Move to" and "Label as" pickers offer — places and tags, per
 * account where the picker is for one conversation (LabelKinds).
 *
 * `is_place(label, account)` for the folder rows under an account, and
 * `in_labels(label)` for the sidebar's LABELS section, which holds the tags.
 *
 * `account_folder_tree(account, labels)` for the folder rows under an account,
 * nested the way the server nests them (AccountFolderTree).
 *
 * `accounts_hiding_labels(labels, account?)`: the Gmail accounts whose labels
 * "Move to" leaves out, for the line that says so (#1158).
 *
 * `picker_labels(account)`: the labels the two pickers start from for mail of
 * that account — the reader's own, or a shared mailbox's own once it owns its
 * labels (#1014), whoever is reading.
 */
final class LabelKindsExtension extends AbstractExtension
{
    public function __construct(
        private readonly LabelKinds        $kinds,
        private readonly Security          $security,
        private readonly AccountFolderTree $folderTree,
        private readonly SidebarCounts     $sidebar,
        private readonly LabelRepository   $labels,
    ) {
    }

    /** @var array<int, list<Label>> mailbox labels by account id, for one render */
    private array $mailboxLabels = [];

    public function getFunctions(): array
    {
        return [
            new TwigFunction('move_labels', $this->places(...)),
            new TwigFunction('accounts_hiding_labels', $this->accountsHidingLabels(...)),
            new TwigFunction('tag_labels', $this->tags(...)),
            new TwigFunction('is_place', $this->kinds->isPlaceOn(...)),
            new TwigFunction('in_labels', $this->inLabels(...)),
            new TwigFunction('label_tree_unread', $this->treeUnread(...)),
            new TwigFunction('account_folder_tree', $this->folderTree->of(...)),
            new TwigFunction('picker_labels', $this->pickerLabels(...)),
        ];
    }

    /** @return list<Label> */
    public function pickerLabels(Account $account): array
    {
        if (false === $account->ownsLabels) {
            return array_values($this->sidebar->flattenedUserLabels());
        }

        return $this->mailboxLabels[(int) $account->id] ??= array_values(array_filter(
            $this->labels->findForAccountTreeOrdered($account),
            static fn (Label $label): bool => true === $label->isVisible,
        ));
    }

    /**
     * @param Label[] $labels
     *
     * @return Label[]
     */
    public function places(array $labels, ?Account $account = null): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->kinds->places($labels, $user, $account) : [];
    }

    /**
     * @param Label[] $labels
     *
     * @return Label[]
     */
    public function tags(array $labels, ?Account $account = null): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->kinds->tags($labels, $user, $account) : [];
    }

    /**
     * @param Label[] $labels
     *
     * @return list<Account>
     */
    public function accountsHidingLabels(array $labels, ?Account $account = null): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->kinds->accountsHidingLabels($labels, $user, $account) : [];
    }

    /** A collapsed parent label's number (#807); see SidebarCounts::forLabelTree(). */
    public function treeUnread(Label $label): int
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->sidebar->forLabelTree($label, $this->kinds->treeIds($label, $user)) : 0;
    }

    public function inLabels(Label $label): bool
    {
        $user = $this->security->getUser();

        return $user instanceof User && $this->kinds->inLabels($label, $user);
    }
}

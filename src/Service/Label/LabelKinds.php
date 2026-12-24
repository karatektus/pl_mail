<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Mail\SidebarCounts;
use App\Service\Mail\UserAccounts;

/**
 * Which labels the "Move to" picker offers and which the "Label as" picker
 * offers (#221 step 3).
 *
 * A folder is a place and a label is a tag, and which one a label is depends
 * on the account: "Work" can be a folder on a plain IMAP account and a Gmail
 * label beside it. So each picker is asked per account:
 *
 *  - plain IMAP: a place where the label has a folder there, a tag where it
 *    has none (a keyword, or plMail's alone). With "Folders in Labels" a
 *    folder is a tag too, put on as a copy into it (#693);
 *  - Microsoft: a place where it has an Outlook folder, a category otherwise;
 *  - Gmail: every label is a tag. "Move to" offers the system places only,
 *    unless the account says otherwise (Account::$gmailMoveOffersLabels),
 *    and then a label there is moved to the way Gmail does it — labelled,
 *    and out of the inbox;
 *  - JMAP: a mailbox there is both — mail can sit in several at once, and
 *    a move replaces them — so every label is in both pickers;
 *  - POP3: nothing on the server to move to; every label is a tag.
 *
 * With no account — the list, whose selection can span several — a label is
 * offered where it is that kind on ANY of the user's accounts, and
 * MoveToService does the right thing for each message's own account.
 *
 * Which labels are folders where comes from the sidebar's one read of the
 * user's folder bindings, and the accounts from UserAccounts, rather than off
 * each label's bindings and the user's accounts: those are lazy collections,
 * and the pickers are on every list page (ThreadListQueryBudgetTest).
 */
final readonly class LabelKinds
{
    public function __construct(
        private SidebarCounts $sidebar,
        private UserAccounts  $accounts,
    ) {
    }

    public function isPlaceOn(Label $label, Account $account): bool
    {
        if (true === $account->isJmap()) {
            return true;
        }

        if (true === $account->isGmail()) {
            return true === $account->gmailMoveOffersLabels;
        }

        return $this->sidebar->isFolderOn($label, $account);
    }

    public function isTagOn(Label $label, Account $account): bool
    {
        if (true === $account->isJmap() || true === $account->isGmail()) {
            return true;
        }

        return false === $this->sidebar->isFolderOn($label, $account);
    }

    /**
     * Whether the sidebar's LABELS section lists this label: a tag on any of
     * the user's accounts, or the parent of one that is — or every label,
     * where the user has folders listed there too (User::$foldersInLabels).
     * A folder that is a tag nowhere is listed under its account instead.
     *
     * For a label that is a folder on some account, "a tag on another account"
     * means used as one there (SidebarCounts::isTagInUseOn()), not merely
     * allowed to be (isTagOn()). isTagOn() is true on every account where the
     * label has no folder, so with two accounts every folder of the first was
     * a "tag" on the second and was listed under LABELS, where its Delete
     * offered to delete the folder (#221, Adrian's report on v0.4.1). A label
     * can still be a folder on one account and a tag on another; it is listed
     * here once it has been put on the other account's mail.
     *
     * With labels listed by account (User::$labelsByAccount, #690), every
     * label that is on an account is listed under that account, so LABELS
     * keeps only the ones on no account — made in plMail and not used yet —
     * and their parents. Without this they would be nowhere in the sidebar.
     */
    public function inLabels(Label $label, User $user): bool
    {
        if (true === $user->labelsByAccount) {
            return $this->onNoAccount($label);
        }

        if (true === $user->foldersInLabels) {
            return true;
        }

        $folderSomewhere = $this->sidebar->isFolderAnywhere($label);

        foreach ($this->accounts->all($user) as $account) {
            if (false === $this->isTagOn($label, $account)) {
                continue;
            }

            if (false === $folderSomewhere || true === $this->sidebar->isTagInUseOn($label, $account)) {
                return true;
            }
        }

        foreach ($this->sidebar->visibleChildrenOf($label) as $child) {
            if (true === $this->inLabels($child, $user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The label and every label the sidebar draws under it in LABELS — the
     * same children, filtered the same way, as _sidebar.html.twig's
     * label_node — for the number a collapsed parent shows (#807).
     *
     * @return non-empty-list<int>
     */
    public function treeIds(Label $label, User $user): array
    {
        $ids = [(int) $label->id];

        foreach ($this->sidebar->visibleChildrenOf($label) as $child) {
            if (true === $this->inLabels($child, $user)) {
                array_push($ids, ...$this->treeIds($child, $user));
            }
        }

        return $ids;
    }

    /**
     * @param Label[] $labels
     *
     * @return Label[]
     */
    public function places(array $labels, User $user, ?Account $account = null): array
    {
        return $this->keep($labels, $user, $account, $this->isPlaceOn(...));
    }

    /**
     * The Gmail accounts whose labels "Move to" leaves out because "Move to
     * offers labels" is off, for the line the picker ends with (#1158).
     *
     * Only an account that has labels in use, or the line would be about
     * nothing, and only the user's own: the switch of a shared mailbox is its
     * owner's to turn.
     *
     * @param Label[] $labels what the picker starts from, before places()
     *
     * @return list<Account>
     */
    public function accountsHidingLabels(array $labels, User $user, ?Account $account = null): array
    {
        $hiding = [];

        foreach (null !== $account ? [$account] : $this->accounts->all($user) as $candidate) {
            if (false === $candidate->isGmail() || true === $candidate->gmailMoveOffersLabels || $user !== $candidate->usr) {
                continue;
            }

            foreach ($labels as $label) {
                if (true === $this->sidebar->isTagInUseOn($label, $candidate)) {
                    $hiding[] = $candidate;

                    break;
                }
            }
        }

        return $hiding;
    }

    /**
     * @param Label[] $labels
     *
     * @return Label[]
     */
    public function tags(array $labels, User $user, ?Account $account = null): array
    {
        // Folders listed under LABELS are labels to the user, and "Label as"
        // offers them too (#693): on a plain IMAP account, labelling mail
        // with one copies it into that folder and leaves it where it was
        // (LabelChangePropagator::dispatchCopies()).
        $copies = true === $user->foldersInLabels;

        if (null !== $account) {
            return $this->keep($labels, $user, $account, fn (Label $label, Account $candidate): bool => true === $this->isTagOn($label, $candidate)
                || (true === $copies && true === $this->isCopyTargetOn($label, $candidate)));
        }

        // With no account, the same rule as LABELS (inLabels()): a folder of
        // one account is offered as a tag only where it is in use as one, or
        // bulk "Label as" listed every folder of every other account (#221).
        // The picker of one message still offers it on its account, which is
        // where it starts being a tag there.
        return $this->keep($labels, $user, null, fn (Label $label, Account $candidate): bool => (true === $this->isTagOn($label, $candidate)
            && (false === $this->sidebar->isFolderAnywhere($label) || true === $this->sidebar->isTagInUseOn($label, $candidate)))
            || (true === $copies && true === $this->isCopyTargetOn($label, $candidate)));
    }

    /**
     * Whether putting this label on mail of the account copies the mail into
     * a folder: a plain IMAP account where the label is a folder (#693).
     */
    public function isCopyTargetOn(Label $label, Account $account): bool
    {
        return true === $account->isPlainImap() && true === $this->sidebar->isFolderOn($label, $account);
    }

    /**
     * A label that is on no account, or the parent of one: what LABELS holds
     * while labels are listed by account.
     */
    private function onNoAccount(Label $label): bool
    {
        if (false === $this->sidebar->isOnAnyAccount($label)) {
            return true;
        }

        foreach ($this->sidebar->visibleChildrenOf($label) as $child) {
            if (true === $this->onNoAccount($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Label[]                         $labels
     * @param callable(Label, Account): bool  $is
     *
     * @return Label[]
     */
    private function keep(array $labels, User $user, ?Account $account, callable $is): array
    {
        $accounts = null !== $account ? [$account] : $this->accounts->all($user);

        return array_values(array_filter(
            $labels,
            static function (Label $label) use ($accounts, $is): bool {
                foreach ($accounts as $candidate) {
                    if (true === $is($label, $candidate)) {
                        return true;
                    }
                }

                return false;
            },
        ));
    }
}

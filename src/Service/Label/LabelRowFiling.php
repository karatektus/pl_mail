<?php

declare(strict_types=1);

namespace App\Service\Label;

use App\Domain\Exception\LabelRowFilingRefused;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Service\Mail\MoveToService;
use App\Service\Mail\ThreadStatusUpdater;

/**
 * Label as, and Move to, a label row across mailboxes (#1347): what the web's
 * bulk actions and JMAP's LabelGroup/apply both do.
 *
 * A row is one path; each mailbox files under its own label with it
 * (LabelForMailbox). Labelling makes the label where the mailbox owns its
 * labels. Moving makes it too where moving is labelling (Gmail, JMAP, POP3),
 * but on a plain IMAP or Outlook mailbox it is a folder on the mail server,
 * which other mail apps see, so the caller asks first (foldersNeeded()) and
 * says what the person answered.
 */
final readonly class LabelRowFiling
{
    public function __construct(
        private LabelForMailbox     $labels,
        private LabelFolderMaker    $folderMaker,
        private ThreadStatusUpdater $status,
        private MoveToService       $moveTo,
    ) {
    }

    /**
     * Puts each mailbox's own label of the row on its mail, or takes it off.
     * A mailbox with no such label is left alone when taking off, and given
     * one when putting on, where it owns its labels.
     *
     * @param array<int, non-empty-list<Message>> $byAccount
     *
     * @throws LabelRowFilingRefused when a mailbox can have no such label
     */
    public function label(array $byAccount, Label $label, bool $attach): void
    {
        if ($attach) {
            foreach ($byAccount as $messages) {
                if (null !== $messages[0]->account && null === $this->labels->forLabelling($label, $messages[0]->account)) {
                    throw new LabelRowFilingRefused(LabelRowFilingRefused::NOT_OWN, $messages[0]->account);
                }
            }
        }

        foreach ($byAccount as $messages) {
            $own = null === $messages[0]->account ? null : ($attach
                ? $this->labels->forLabelling($label, $messages[0]->account)
                : $this->labels->existing($label, $messages[0]->account));

            if (null !== $own) {
                $this->status->applyLabel($messages, $own, $attach, asCopy: true);
            }
        }
    }

    /**
     * The mailboxes a move to the row would make a folder on: plain IMAP and
     * Outlook ones with no label of its path. Empty for a system label.
     *
     * @param array<int, non-empty-list<Message>> $byAccount
     *
     * @return array<int, Account> by id
     */
    public function foldersNeeded(Label $target, array $byAccount): array
    {
        $folders = [];

        foreach ($byAccount as $messages) {
            $account = $messages[0]->account;

            if (null === $target->role && null !== $account && null === $this->labels->existing($target, $account)
                && (true === $account->isPlainImap() || true === $account->isMicrosoft())) {
                $folders[(int) $account->id] = $account;
            }
        }

        return $folders;
    }

    /**
     * Makes what a move to the row needs: the label where moving is
     * labelling, and the folders when the person said yes.
     *
     * @param array<int, non-empty-list<Message>> $byAccount
     *
     * @return list<int> the mailboxes left out: those that would have needed
     *                   a folder, when the person said no
     *
     * @throws LabelRowFilingRefused
     */
    public function prepareMove(Label $target, array $byAccount, bool $makeFolders): array
    {
        if (null !== $target->role) {
            return [];
        }

        $folders = $this->foldersNeeded($target, $byAccount);

        foreach ($byAccount as $messages) {
            $account = $messages[0]->account;

            if (null === $account || true === isset($folders[(int) $account->id]) || null !== $this->labels->existing($target, $account)) {
                continue;
            }

            if (null === $this->labels->forLabelling($target, $account)) {
                throw new LabelRowFilingRefused(LabelRowFilingRefused::NOT_OWN, $account);
            }
        }

        if (false === $makeFolders) {
            return array_keys($folders);
        }

        foreach ($folders as $account) {
            $own = $this->labels->forLabelling($target, $account);

            if (null === $own) {
                throw new LabelRowFilingRefused(LabelRowFilingRefused::NOT_OWN, $account);
            }

            try {
                $this->folderMaker->make($own, $account);
            } catch (\Throwable $e) {
                throw new LabelRowFilingRefused(LabelRowFilingRefused::FOLDER_NOT_MADE, $account, $e);
            }
        }

        return [];
    }

    /**
     * Moves each row to its own mailbox's label of the target, taking off what
     * the list it was moved from stands for (MoveToService::plan()). Rows of
     * a mailbox left out, or with no such label, stay where they are.
     *
     * @param list<Message>|list<MessageThread> $rows
     * @param list<int>                         $skipped mailbox ids
     *
     * @return bool whether anything moved
     */
    public function move(User $user, Label $target, array $rows, array $skipped, string $scope, string $value): bool
    {
        $byTarget = [];

        foreach ($rows as $row) {
            if (null === $row->account || true === in_array((int) $row->account->id, $skipped, true)) {
                continue;
            }

            $own = null === $target->role ? $this->labels->existing($target, $row->account) : $target;

            if (null !== $own) {
                $byTarget[(int) $own->id][0]   = $this->moveTo->plan($user, $own, $scope, $value);
                $byTarget[(int) $own->id][1][] = $row;
            }
        }

        $byTarget = array_filter($byTarget, static fn (array $group): bool => false === $group[0]->isNoop);

        foreach ($byTarget as [$move, $moved]) {
            $moved[0] instanceof Message
                ? $this->moveTo->moveEmails($moved, $move)
                : $this->moveTo->move($moved, $move);
        }

        return [] !== $byTarget;
    }
}

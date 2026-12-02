<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Mail\Mailbox;
use App\Repository\Mail\Message\MessageImapRepository;
use Psr\Log\LoggerInterface;

/**
 * Mail the server lists and plMail does not have, below the mark that says a
 * folder has been read (#845).
 *
 * Incremental sync asks for `lastSeenUid+1:*` and never looks below. So
 * anything plMail dropped from below the mark stayed dropped, however plainly
 * the server went on listing it: a location forgotten on one wrong listing, a
 * message passed over because of a bug since fixed. That is what made
 * believing the server dangerous, and why the sweep used to refuse a listing
 * that lost most of a folder, for good. A sweep has the whole list in hand, so
 * it is read in both directions: what is gone, and here, what is missing.
 *
 * Nothing is fetched here. The folder's history import is opened again
 * (Mailbox::$importFloorUid), which attaches copies of stored mail without
 * downloading them and fetches the rest a page at a time on its own queue.
 *
 * ## What is not recovered
 *
 *   - mail purged here and not yet gone from the server (PurgedCopies);
 *   - mail flagged \Deleted. Without UIDPLUS a move or a discarded draft
 *     leaves the old copy on the server with that flag and nothing stored for
 *     it, and recovering it would undo what the user did. A UID listed without
 *     its flags is left alone for the same reason;
 *   - a UID missing for the first time. A draft discarded a moment ago is gone
 *     here while the job that deletes it on the server is still queued, so a
 *     UID has to be missing from two sweeps;
 *   - a UID that was asked for and still is not stored. See
 *     Mailbox::$unstoredUids.
 */
final readonly class ImapMailRecovery
{
    public function __construct(
        private MessageImapRepository $messageImapRepository,
        private PurgedCopies          $purgedCopies,
        private LoggerInterface       $logger,
    ) {
    }

    /**
     * Note what is missing, and open the import for what was missing last
     * time too. Not flushed; the sweep flushes.
     *
     * @param array<int,true>         $listed
     * @param array<int,list<string>> $flags
     */
    public function plan(Mailbox $mailbox, array $listed, array $flags): void
    {
        // Not planned, or still being read: what is missing is on its way.
        if (true === $mailbox->isImporting()) {
            return;
        }

        $known = array_fill_keys([
            ...array_map('intval', $this->messageImapRepository->findSyncedUids($mailbox)),
            ...$this->purgedCopies->uidsIn($mailbox),
        ], true);

        $unstored = [];
        $due      = [];

        foreach (array_keys($listed) as $uid) {
            if ($uid > ($mailbox->lastSeenUid ?? 0) || true === isset($known[$uid]) || false === isset($flags[$uid])) {
                continue;
            }

            if (true === in_array(MessageFlag::DELETED->value, MessageFlag::canonicalList($flags[$uid]), true)) {
                continue;
            }

            $before         = $mailbox->unstoredUids[$uid] ?? null;
            $unstored[$uid] = null !== $before;

            if (false === $before) {
                $due[] = $uid;
            }
        }

        $mailbox->unstoredUids = $unstored;

        if ([] === $due) {
            return;
        }

        $mailbox->importFloorUid     = max($due) + 1;
        $mailbox->importTotal        = null;
        $mailbox->importRemaining    = null;
        $mailbox->importPageAttempts = 0;
        $mailbox->recoversMail       = true;

        $this->logger->info('Fetching mail the server lists and plMail does not have', [
            'mailbox' => $mailbox->fullPath,
            'missing' => count($due),
        ]);
    }
}

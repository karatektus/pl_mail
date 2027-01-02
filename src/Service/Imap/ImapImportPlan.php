<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Mail\Mailbox;
use App\Infrastructure\ImapClient\ImapSession;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The moment a folder is first met: where new mail begins, and where its
 * history is to be read from.
 *
 * A folder used to have one marker, lastSeenUid, and a first sync was that
 * marker walking up from nothing — the whole folder, oldest first, in one job.
 * Here the two jobs that was doing are pulled apart (see
 * Mailbox::$importFloorUid):
 *
 *   - lastSeenUid goes straight to the TOP of the folder. From this instant a
 *     poll or an IDLE notice brings in new mail and only new mail, whatever
 *     state the history is in.
 *   - importFloorUid starts one above it, so the history below is everything
 *     the folder holds, and ImapMailboxImporter brings it in from the top
 *     down, a page at a time, on its own queue.
 *
 * Deliberately a class of its own and not a method of the importer: it is
 * called from MessageSyncer, which the importer in turn depends on, and a
 * constructor cannot be owed to itself.
 *
 * "The top" is UIDNEXT minus one, read off an EXAMINE. A server that does not
 * say what its next UID will be has not given enough to plan with, and the
 * folder is left unplanned: the sync then reads it the old way, bottom up,
 * which is slow and correct. The importer tries a few times more and then
 * plans it from the mark the sync has reached (fromTheMark()), so that it
 * does not stay on the importer's list for good (#1369).
 */
final readonly class ImapImportPlan
{
    public function __construct(
        private EntityManagerInterface $em,
        private LoggerInterface        $logger,
    ) {}

    /** @return bool whether the folder is planned now */
    public function begin(Mailbox $mailbox, ImapSession $session): bool
    {
        $top = $this->highestUid($mailbox, $session);

        if (null === $top) {
            return false;
        }

        // Never down. A folder half-read by the old oldest-first pass has a
        // mark in its middle; everything between there and the top is simply
        // history now, and the importer skips what is already stored.
        $mailbox->lastSeenUid = max($mailbox->lastSeenUid ?? 0, $top);

        // An empty folder has no history, and saying so here is what keeps it
        // off the importer's list.
        $mailbox->importFloorUid     = 0 < $top ? $top + 1 : 0;
        $mailbox->importTotal        = null;
        $mailbox->importRemaining    = null;
        $mailbox->importPageAttempts = 0;
        $mailbox->dropRecovery();

        $this->em->flush();

        $this->logger->info('Planned a folder\'s import: new mail from the top, history below it', [
            'mailboxId' => $mailbox->id,
            'mailbox'   => $mailbox->fullPath,
            'top'       => $top,
        ]);

        return true;
    }

    /**
     * Plan the folder from the mark for new mail, for a server that never
     * says where its top is.
     *
     * The history is then everything below lastSeenUid, which is what the
     * importer's search needs and all it needs: it asks which UIDs exist below
     * the floor, not where the folder ends. On a folder nobody has read the
     * mark is 0 and the floor 1, which has nothing below it, and the sync
     * reads the folder whole, bottom up. On a folder planned again with its
     * mark where it was — a mirror folder re-read for forgotten copies, see
     * AccountFoldersController — the importer still brings in what is missing
     * below it. A floor of 0 there would have given those up without a word.
     */
    public function fromTheMark(Mailbox $mailbox): void
    {
        $mailbox->importFloorUid     = ($mailbox->lastSeenUid ?? 0) + 1;
        $mailbox->importTotal        = null;
        $mailbox->importRemaining    = null;
        $mailbox->importPageAttempts = 0;
        $mailbox->dropRecovery();

        $this->em->flush();

        $this->logger->warning('Import planned from the mark: the server does not say where the folder ends', [
            'mailboxId'   => $mailbox->id,
            'mailbox'     => $mailbox->fullPath,
            'lastSeenUid' => $mailbox->lastSeenUid,
        ]);
    }

    private function highestUid(Mailbox $mailbox, ImapSession $session): ?int
    {
        $path = $mailbox->serverPath();

        try {
            $examined = $session->examine($path);
        } catch (Throwable $e) {
            $this->logger->info('Import not planned: the folder could not be examined', [
                'mailbox' => $path,
                'error'   => $e->getMessage(),
            ]);

            return null;
        }

        if (null === $examined->uidNext) {
            $this->logger->info('Import not planned: no UIDNEXT in the EXAMINE response', [
                'mailbox' => $path,
            ]);

            return null;
        }

        return max(0, $examined->uidNext - 1);
    }
}

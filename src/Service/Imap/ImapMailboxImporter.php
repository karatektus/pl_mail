<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Mail\Mailbox;
use App\Infrastructure\ImapClient\Exception\ImapCommandException;
use App\Infrastructure\ImapClient\ImapSession;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\Message\MessageImapRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * One page of a folder's history: the newest messages it holds that are not
 * here yet.
 *
 * A first import used to be the sync itself, reading a folder from UID 1 to
 * its end in one job — oldest mail first, today's last, and every other folder
 * and account waiting behind it (#42). This is what replaced that. The sync
 * puts its mark at the top of the folder and stops (ImapImportPlan); what is
 * below is brought in here, from the top down, PAGE_SIZE messages at a call,
 * and MailImporter decides whose page is next.
 *
 * ## What a page is
 *
 * Not a range. UIDs have holes, and a range of fifty UIDs is anything from
 * fifty messages to none. The server is asked which UIDs exist below the
 * floor — one SEARCH, a few bytes a message — the ones already stored are
 * taken out, and the highest PAGE_SIZE of the rest are fetched by name.
 * "Already stored" matters more than it looks: Gmail over IMAP shows every
 * message in All Mail as well as its folder, a folder half-read by the old
 * oldest-first pass is planned again from the top, and in both cases the
 * messages that are here are never downloaded a second time to find that out.
 *
 * ## When a message will not store
 *
 * The floor does not move past a page that held something back, so the next
 * page is the same messages again — minus the ones that did store, which are
 * no longer missing. After MAX_PAGE_ATTEMPTS of that the floor moves anyway
 * and the page's leftovers are logged and given up: the alternative is a
 * folder whose history stops for good at one message the parser dislikes.
 *
 * Counted by the page and not by the message — see
 * Mailbox::$importPageAttempts for why the ledger new mail uses cannot be
 * shared.
 */
final readonly class ImapMailboxImporter
{
    /** Messages to a page. MessageSyncer writes a page in one transaction. */
    public const int PAGE_SIZE = 50;

    /** Tries at a page that keeps holding something back, or at a plan, before it is passed. */
    public const int MAX_PAGE_ATTEMPTS = 5;

    public function __construct(
        private MessageSyncer          $messageSyncer,
        private ImapImportPlan         $plan,
        private ImapPagedFetch         $pagedFetch,
        private ImapCopies             $copies,
        private PurgedCopies           $purgedCopies,
        private MailboxRepository      $mailboxes,
        private MessageRepository      $messages,
        private MessageImapRepository $messageImapRepository,
        private EntityManagerInterface $em,
        private LoggerInterface        $logger,
    ) {}

    /**
     * Bring in the next page of this folder.
     *
     * @return ImapImportOutcome what became of it; the caller schedules what
     *                           follows
     */
    public function importPage(int $mailboxId, ImapSession $session): ImapImportOutcome
    {
        $mailbox = $this->mailboxes->find($mailboxId);

        if (null === $mailbox || false === $mailbox->isImporting()) {
            return ImapImportOutcome::Finished;
        }

        // Met here before any sync got to it — a folder created a moment ago.
        if (null === $mailbox->importFloorUid && false === $this->plan->begin($mailbox, $session)) {
            return $this->withoutPlan($mailbox);
        }

        $floor = (int) $mailbox->importFloorUid;

        if (0 === $floor) {
            return ImapImportOutcome::Finished;
        }

        // Nothing is below UID 1, and asking would be `UID SEARCH UID 1:0`:
        // UID 0 does not exist, and Dovecot answers BAD "Invalid UID
        // messageset" instead of an empty list. Caught below as a refusal,
        // that left the folder waiting and asked again every minute, for good,
        // on an empty Hetzner INBOX.
        if (1 === $floor) {
            $this->finish($mailbox);

            return ImapImportOutcome::Finished;
        }

        $path = $mailbox->serverPath();

        try {
            $missing = $this->missingBelow($mailbox, $session, $path, $floor);
        } catch (ImapCommandException $refused) {
            // Any refusal, not only a folder that has gone: a missing folder
            // is one cause, a search the server will not take another.
            $this->logger->warning('Import: the server refused the search for older mail; nothing imported', [
                'mailboxId' => $mailboxId,
                'mailbox'   => $path,
                'floor'     => $floor,
                'error'     => $refused->getMessage(),
            ]);

            return ImapImportOutcome::Waiting;
        }

        // Written at once: storing a page clears the entity manager, and a
        // total set on this object and flushed "later" would be set on nothing.
        if (null === $mailbox->importTotal) {
            $mailbox->importTotal     = count($missing);
            $mailbox->importRemaining = count($missing);

            $this->em->flush();
        }

        if ([] === $missing) {
            $this->finish($mailbox);

            return ImapImportOutcome::Finished;
        }

        $page       = array_slice($missing, 0, self::PAGE_SIZE);
        $lowestHeld = null;

        // A UID the server listed and then returned nothing for comes back
        // as unreadable, like one that will not parse, and is held and in
        // the end passed over by the attempts counted below. iCloud lists a
        // message in SEARCH that it has hidden from FETCH, most likely one
        // deleted and not yet expunged (#96); that used to stop the import at
        // 486 of 487 for good. A dropped connection or a refused FETCH is
        // thrown, and says nothing about the messages.
        // Copies of mail already here — All Mail's, most of all — become
        // locations of it and are not downloaded (#415).
        [$attached, $identities] = $this->copies->attachKnownCopies($mailbox, $session, $page);
        $toFetch                 = array_values(array_diff($page, $attached));

        foreach ($this->pagedFetch->pages($session, $path, $toFetch, self::PAGE_SIZE) as [$batch, $unreadable]) {
            // Found again for each: storing a page clears the entity manager.
            $current = $this->mailboxes->find($mailboxId);

            if (null === $current) {
                return ImapImportOutcome::Finished;
            }

            $held = $this->messageSyncer->storeImportPage($current, $session, $batch, $unreadable, $identities);

            if (null !== $held) {
                $lowestHeld = null === $lowestHeld ? $held : min($lowestHeld, $held);
            }
        }

        $mailbox = $this->mailboxes->find($mailboxId);

        if (null === $mailbox) {
            return ImapImportOutcome::Finished;
        }

        $outcome = $this->settle($mailbox, $page, count($missing), $lowestHeld, $path);

        $mailbox->unreadMessages = $this->messages->countUnseenForMailbox($mailbox);
        $mailbox->totalMessages  = $this->messages->countTotalForMailbox($mailbox);

        $this->em->flush();

        return $outcome;
    }

    /**
     * The UIDs the server holds below the floor that are not stored here,
     * highest first.
     *
     * @return list<int>
     */
    private function missingBelow(Mailbox $mailbox, ImapSession $session, string $path, int $floor): array
    {
        $onServer = ImapUidSearch::range($session, $path, sprintf('1:%d', $floor - 1));

        // `1:n` on a folder whose highest UID is below n answers with that
        // highest one, the way `*` does. Anything at or above the floor has
        // been dealt with and is not history.
        $onServer = array_filter($onServer, static fn (int $uid): bool => $uid < $floor);

        // Purged here and not yet confirmed gone on the server count as
        // stored: importing them would bring back mail deleted forever (#427).
        $stored  = array_flip([
            ...array_map('intval', $this->messageImapRepository->findSyncedUids($mailbox, 0)),
            ...$this->purgedCopies->uidsIn($mailbox),
        ]);
        $missing = array_values(array_filter($onServer, static fn (int $uid): bool => false === isset($stored[$uid])));

        // A recovery fetches what the sweeps found missing and nothing else:
        // the rest may be mail on its way out (ImapMailRecovery).
        if (true === $mailbox->recoversMail) {
            $missing = array_filter($missing, static fn (int $uid): bool => $mailbox->unstoredUids[$uid] ?? false);
        }

        rsort($missing);

        return $missing;
    }

    /**
     * Move the floor, or count another try at a page that held something back.
     *
     * @param list<int> $page
     */
    private function settle(Mailbox $mailbox, array $page, int $missing, ?int $lowestHeld, string $path): ImapImportOutcome
    {
        if (null !== $lowestHeld && ++$mailbox->importPageAttempts < self::MAX_PAGE_ATTEMPTS) {
            // The floor stays. What did store is no longer missing, so the
            // next page is the leftovers and whatever is next below them.
            return ImapImportOutcome::Retry;
        }

        if (null !== $lowestHeld) {
            $this->logger->error('Import: messages that would not store are being passed over for good', [
                'mailboxId' => $mailbox->id,
                'mailbox'   => $path,
                'from'      => min($page),
                'to'        => max($page),
                'attempts'  => $mailbox->importPageAttempts,
            ]);
        }

        $mailbox->importPageAttempts = 0;
        $mailbox->importFloorUid     = min($page);
        $mailbox->importRemaining    = max(0, $missing - count($page));

        if (0 === $mailbox->importRemaining) {
            $this->finish($mailbox);

            return ImapImportOutcome::Finished;
        }

        return ImapImportOutcome::More;
    }

    /**
     * Count another try at planning, or stop asking for a plan.
     *
     * Nothing is lost by stopping. lastSeenUid was never put at the top of the
     * folder, so the ordinary sync reads all of it from the bottom up, now or
     * whenever the server lets it be opened. Without a limit the folder stayed
     * on the importer's list and was asked again every minute, for good (#1369).
     */
    private function withoutPlan(Mailbox $mailbox): ImapImportOutcome
    {
        if (++$mailbox->importPageAttempts < self::MAX_PAGE_ATTEMPTS) {
            $this->em->flush();

            return ImapImportOutcome::Waiting;
        }

        $this->logger->warning('Import: the folder could not be planned; the sync reads it instead', [
            'mailboxId' => $mailbox->id,
            'mailbox'   => $mailbox->serverPath(),
            'attempts'  => $mailbox->importPageAttempts,
        ]);

        $this->finish($mailbox);

        return ImapImportOutcome::Finished;
    }

    private function finish(Mailbox $mailbox): void
    {
        $mailbox->importFloorUid     = 0;
        $mailbox->importRemaining    = 0;
        $mailbox->importPageAttempts = 0;
        $mailbox->recoversMail       = false;

        $this->em->flush();

        $this->logger->info('Import: folder finished', [
            'mailboxId' => $mailbox->id,
            'mailbox'   => $mailbox->fullPath,
            'messages'  => $mailbox->importTotal,
        ]);
    }
}

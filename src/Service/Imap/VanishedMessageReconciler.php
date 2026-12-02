<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Infrastructure\Messaging\Message\FoldCopiesMessage;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\Message\MessageImapRepository;
use App\Service\Mail\MessageEraser;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Infrastructure\ImapClient\ImapSession;

/**
 * Mail that left the server, and what plMail is allowed to conclude from that.
 *
 * v0.0.25 made a message that moves stay one message. It could not make a
 * message that is deleted stop existing, and said so: there is no vanished-UID
 * detection anywhere in the syncer, because `lastSeenUid+1:*` never looks at an
 * old UID again. A remote move healed only as a side effect of collapsing
 * duplicates — bounded, and needing a Message-ID and a second row. A remote
 * delete produced neither, so it was never reflected at all. Mail the user
 * deleted in Roundcube last month is still in plMail today.
 *
 * ## The rule
 *
 * Absence from one folder's listing is evidence. It is not proof of anything,
 * because a message missing from INBOX is equally consistent with three
 * different events, and from INBOX they are indistinguishable:
 *
 *   - it was deleted;
 *   - it was moved to a folder this cycle has not reached yet;
 *   - the listing was wrong, because the connection wobbled or the server
 *     answered a question about a folder it had just rebuilt.
 *
 * So a sweep never deletes. It writes down that the row went missing and when —
 * Message::$vanishedAt — and leaves the row's address alone, which is what lets
 * the existing v0.0.25 machinery keep working on it: if the message turns up in
 * another folder, that folder's sync meets it as a duplicate Message-ID, probes
 * the source with ImapUidPresence, finds it gone, and relocates the row. The
 * move repairs itself through the path that already existed, and relocateTo()
 * clears the mark on the way past.
 *
 * Deletion is what is left when that does not happen, and it takes two further
 * conditions, neither of which any single listing can satisfy:
 *
 *   1. **Coverage.** Every sync-enabled folder in the account has been listed
 *      in full since the instant the row vanished, and none of them produced
 *      it. That is what MailboxRepository::earliestSweepAcross() computes, and
 *      why it answers null — refusing to reap anything — while even one folder
 *      has never been swept.
 *
 *   2. **Confirmation.** One last tri-state probe of the row's own address,
 *      through the same ImapUidPresence the move reconciliation uses. Present
 *      clears the mark; "could not tell" changes nothing; only an explicit
 *      "not there" from the server erases mail. A sweep that went wrong is
 *      undone here rather than acted on.
 *
 * ## A folder that loses most of its mail
 *
 * Is believed, like one that loses a single message. It used to be refused,
 * above a hundred rows and half the folder, on the theory that a server which
 * lists empty has lost its index. What the refusal met in practice was people:
 * a bin emptied elsewhere (#756), a folder moved elsewhere (#845), and since
 * it never ended, coverage was withheld from the whole account for good. Size
 * does not tell a purge from an accident, and there are better answers to each
 * part of the accident: ImapFolderListing refuses an answer shorter than the
 * folder says it is, the coverage and confirmation above stand between a row
 * and its erasure, and what was dropped wrongly is fetched again once the
 * server lists it (ImapMailRecovery).
 *
 * ## UIDVALIDITY
 *
 * A changed UIDVALIDITY says every UID stored for this folder now addresses
 * either nothing or somebody else's mail. It says nothing whatsoever about the
 * mail, which the server may still have all of. So it is not a deletion event
 * and must never become one: the rows are *unlocated* — stripped of the UIDs
 * that stopped meaning anything, left in the folder they are in — and the
 * high-water mark is reset so the next sync walks the folder from the start and
 * SentCopyReconciler::claim() re-matches each row by the Message-ID that
 * survived. A rebuild costs one full re-read, and no mail.
 *
 * The vanish marks are cleared in the same breath, and that is not tidiness. A
 * marked row is a candidate for erasure, and after an invalidation none of them
 * has an address left to confirm against, so leaving the marks on would hand
 * the reaper a folder's worth of rows it could only ever answer "cannot tell"
 * about. Rows the re-read fails to re-match stay in place, unlocated: dead
 * weight rather than lost mail, and `app:reset` is the cure.
 */
final readonly class VanishedMessageReconciler
{
    /**
     * How long a folder's full listing stays fresh enough not to redo.
     *
     * The listing is two round trips and a few hundred kilobytes for a large
     * folder, which is far too much for the poll loop and nothing at all on
     * this clock. It also sets the floor on how quickly a remote deletion shows
     * up locally, which is the trade being made: a quarter of an hour.
     */
    public const int SWEEP_INTERVAL_MINUTES = 15;

    /**
     * How many vanished rows one reap will ask the server to confirm.
     *
     * Each is a round trip, and unlike the sweep this one deletes, so it drains
     * rather than sprints: an account that lost a thousand messages to a
     * mailbox clean-out catches up over several polls instead of turning one
     * into a probing run.
     */
    private const int REAP_BATCH = 200;

    /** Messages loaded at once when their copies in a folder are forgotten. */
    private const int FORGET_BATCH = 200;

    public function __construct(
        private ImapFolderListing      $listing,
        private MessageRepository      $messages,
        private MessageImapRepository $messageImapRepository,
        private MailboxRepository      $mailboxes,
        private MessageEraser          $eraser,
        private ImapFlagReconciler     $flags,
        private ImapCopies             $copies,
        private ImapMailRecovery       $recovery,
        private MessageBusInterface    $bus,
        private EntityManagerInterface $em,
        private LoggerInterface        $logger,
    ) {
    }

    /**
     * Compare one folder against the server and write down what is missing.
     *
     * Deletes nothing, ever. See the class docblock.
     *
     * @return bool whether the folder was actually listed and compared
     */
    public function sweep(Mailbox $mailbox, ImapSession $session, ?DateTimeImmutable $now = null): bool
    {
        $now = $now ?? new DateTimeImmutable();

        if (false === $this->isDueForSweep($mailbox, $now)) {
            return false;
        }

        $listing = $this->listing->read($session, $mailbox);

        if (null === $listing) {
            // No answer is not an answer. sweptAt stays where it was, so this
            // folder goes on withholding coverage until it can be read.
            return false;
        }

        return $this->apply($mailbox, $listing, $now);
    }

    /**
     * What a folder listing means, separated from the business of obtaining
     * one.
     *
     * Public because this is where every rule in the class docblock actually
     * lives, and a rule about when mail may be deleted has to be testable
     * against a stated server rather than a real one — the same split
     * MovedMessageReconciliationTest works through, where the test supplies the
     * answer the probe would have given.
     *
     * @param array{uidValidity: int, uids: array<int,true>, flags?: array<int,list<string>>, sizes?: array<int,int>, readAt?: DateTimeImmutable} $listing
     *
     * @return bool whether the listing was believed and acted on
     */
    public function apply(Mailbox $mailbox, array $listing, ?DateTimeImmutable $now = null): bool
    {
        $now = $now ?? new DateTimeImmutable();

        if (true === $this->isRebuilt($mailbox, $listing['uidValidity'])) {
            $this->invalidate($mailbox, $listing['uidValidity']);

            return false;
        }

        $located = $this->messageImapRepository->findMessageIdsByUid($mailbox);

        /** @var array<int, list<int>> $gone message id => its UIDs the listing does not have */
        $gone     = [];
        $returned = [];

        foreach ($located as $uid => $messageId) {
            if (true === isset($listing['uids'][$uid])) {
                $returned[$messageId] = $messageId;

                continue;
            }

            $gone[$messageId][] = $uid;
        }

        $vanished = array_keys(array_diff_key($gone, $returned));
        $returned = array_values($returned);

        // A copy gone from this folder while the server still keeps the email
        // somewhere else is a lost location, not a lost email (#415): there is
        // nothing to wait for, and nothing to delete. So is one of two copies
        // in this very folder. Only the email's last copy goes on to the
        // vanish marks below and the coverage they wait for.
        $elsewhere = $this->messageImapRepository->findIdsKeptElsewhere($vanished, $mailbox);
        $forgotten = [...$elsewhere, ...array_values(array_intersect(array_keys($gone), $returned))];

        // Found a batch at a time: a folder moved elsewhere in bulk names
        // every message it had.
        foreach (array_chunk($forgotten, self::FORGET_BATCH) as $batch) {
            foreach ($this->messages->findBy(['id' => $batch]) as $email) {
                $this->copies->forget($email, $mailbox, $gone[(int) $email->id]);
            }
        }

        $vanished = array_values(array_diff($vanished, $elsewhere));

        $marked  = $this->messageImapRepository->markVanished($vanished, $now);
        $cleared = $this->messageImapRepository->clearVanished($returned);

        // The other half of what this listing said. A message's presence and
        // its flags came back in one `UID FETCH 1:* (FLAGS)` — see
        // ImapFolderListing for why they are one command — so they are believed
        // together or not at all, and every path above that refuses this
        // listing refuses its flags with it.
        $this->flags->reconcile(
            $mailbox,
            $listing['flags'] ?? [],
            $listing['readAt'] ?? $now,
        );

        // Mail stored before #415 has no size, and so is never recognised
        // when a copy of it turns up in another folder. The listing knows it.
        $this->messageImapRepository->backfillSizes($mailbox, $listing['sizes'] ?? []);

        // And with their size known, copies of one email stored as separate
        // messages before #415 are recognisable: folded in a job of its own,
        // a bounded number per sweep, until there are none (#414).
        $this->bus->dispatch(new FoldCopiesMessage((int) $mailbox->id));

        $mailbox->uidValidity = $listing['uidValidity'];
        $mailbox->sweptAt     = $now;

        // The listing read the other way: what is in it and not here.
        $this->recovery->plan($mailbox, $listing['uids'], $listing['flags'] ?? []);

        // The sweep owns this flush. MessageSyncer clears the entity manager
        // between batches of the incremental pass that follows, and a mailbox
        // carrying unflushed changes into that would simply lose them.
        $this->em->flush();

        if ($marked > 0 || $cleared > 0) {
            $this->logger->info('Folder listing compared against local rows', [
                'mailbox'  => $mailbox->fullPath,
                'onServer' => count($listing['uids']),
                'local'    => count($located),
                'vanished' => $marked,
                'returned' => $cleared,
            ]);
        }

        return true;
    }

    /**
     * Erase the rows that stayed missing everywhere, and only those.
     *
     * @param (callable(Mailbox, int): ?bool)|null $stillExists  the tri-state
     *        probe. Null — no way to ask — reaps nothing, because the last word
     *        before a delete has to be the server's.
     *
     * @return int how many rows were erased
     */
    public function reap(Account $account, ?callable $stillExists): int
    {
        if (null === $stillExists) {
            return 0;
        }

        $cutoff = $this->mailboxes->earliestSweepAcross($account);

        if (null === $cutoff) {
            // At least one folder has never been listed, so the account has no
            // moment at which "nowhere has it" is a true statement yet.
            return 0;
        }

        $candidates = $this->messageImapRepository->findReapable($account, $cutoff, self::REAP_BATCH);

        if (0 === count($candidates)) {
            return 0;
        }

        $erased    = 0;
        $recovered = 0;

        foreach ($candidates as $candidate) {
            $mailbox = $candidate->mailbox;
            $uid     = $candidate->imapUid;

            if (null === $mailbox || null === $uid) {
                // Unlocated: a UIDVALIDITY rebuild, or a row waiting for the
                // copy of itself the server has not filed yet. There is no
                // address to confirm, so there is nothing to conclude.
                continue;
            }

            $present = $stillExists($mailbox, $uid);

            if (true === $present) {
                // The sweep was wrong, or the mail came back. Either way the
                // server has it, and that outranks anything written down here.
                $candidate->vanishedAt = null;
                ++$recovered;

                continue;
            }

            if (null === $present) {
                continue;
            }

            $this->eraser->erase($candidate);
            ++$erased;
        }

        $this->em->flush();

        if ($erased > 0 || $recovered > 0) {
            $this->logger->info('Reconciled messages the server no longer has', [
                'account'   => $account->id,
                'erased'    => $erased,
                'recovered' => $recovered,
            ]);
        }

        return $erased;
    }

    /**
     * Whether this folder is far enough past its last full listing to be worth
     * listing again.
     *
     * Public because it is the cost control, and a cost control nobody can
     * assert on is one that quietly stops working. It is also the floor on how
     * quickly a remote deletion can show up locally, which makes it a stated
     * behaviour rather than an implementation detail.
     */
    public function isDueForSweep(Mailbox $mailbox, ?DateTimeImmutable $now = null): bool
    {
        $now     = $now ?? new DateTimeImmutable();
        $sweptAt = $mailbox->sweptAt;

        if (null === $sweptAt) {
            return true;
        }

        return $sweptAt < $now->modify('-' . self::SWEEP_INTERVAL_MINUTES . ' minutes');
    }

    /**
     * A UIDVALIDITY we have seen before and that has changed. An unknown one is
     * not a change — there is nothing to have changed from — and adopting it
     * silently is safe because a sweep erases nothing: stored UIDs that really
     * do belong to an older validity read as missing, and mail the folder still
     * holds comes in again under its new ones (ImapMailRecovery).
     */
    private function isRebuilt(Mailbox $mailbox, int $uidValidity): bool
    {
        $known = $mailbox->uidValidity;

        return null !== $known && $known !== $uidValidity;
    }

    private function invalidate(Mailbox $mailbox, int $uidValidity): void
    {
        $unlocated = $this->messageImapRepository->unlocateAll($mailbox);

        $mailbox->uidValidity = $uidValidity;
        $mailbox->lastSeenUid = 0;
        $mailbox->sweptAt     = null;
        // Unplanned, so the re-read is planned like a first one: new mail from
        // the top at once, the rest a page at a time on the import queue,
        // instead of the whole folder bottom-up in the job that noticed. Each
        // row is still re-matched by its Message-ID as its page comes in.
        $mailbox->importFloorUid = null;
        $mailbox->dropRecovery();

        $this->em->flush();

        $this->logger->warning('Folder was rebuilt on the server; every stored UID for it is void', [
            'mailbox'     => $mailbox->fullPath,
            'uidValidity' => $uidValidity,
            'unlocated'   => $unlocated,
        ]);
    }
}

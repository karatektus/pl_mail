<?php

declare(strict_types=1);

namespace App\Service\Imap;

use App\Domain\Enum\Mail\MailboxSpecialUse;
use App\Domain\Helper\MessageIdHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\Message\MessageImapRepository;
use App\Service\Label\LabelChangePropagator;
use Psr\Log\LoggerInterface;

/**
 * One message, one row — however many stores hold a copy of it.
 *
 * A message this installation sends exists in up to three places at once: the
 * row the composer wrote, the copy we APPEND into the IMAP Sent folder, and
 * whatever the provider files on its own account. Rows, though, were keyed on
 * where the server happened to put a copy — mailbox plus IMAP UID — and the
 * locally-composed row had no server location at all. So the Sent copy came
 * back on the next sync as an unrecognised UID, was inserted as a second row,
 * and the threader dutifully filed it next to the original: the reply you had
 * just written appeared twice in its own conversation, and the thread counted
 * one message more than it held.
 *
 * The identity a message actually keeps across all three stores is its RFC 5322
 * Message-ID, so that is what this reconciles on. MessageSendService mints one
 * before the mail leaves and writes it to the row and to the MIME, which is
 * what makes the copies recognisable at all — see its stampMessageId().
 *
 * Scope is the whole design here. Message-ID is matched within one account, and
 * never together with subject, body or sender as a fallback: two genuinely
 * distinct messages that happen to read alike keep their own rows, because they
 * keep their own ids.
 *
 * Moves are not this class's any more (#434). Since #415 a copy keeps its
 * address until the server reports the new one, and a copy that turns up in
 * another folder is recognised by ImapCopies — by the server's id, or by
 * Message-ID and size — before anything is downloaded.
 */
final readonly class SentCopyReconciler
{
    public function __construct(
        private MessageImapRepository $messageImapRepository,
        private StateManager          $stateManager,
        private LoggerInterface       $logger,
        private LabelChangePropagator $propagator,
    ) {
    }

    /**
     * The row that already stands for this Message-ID in this folder, or null
     * if the syncer should go ahead and build a new one.
     *
     * A returned row has been given the folder and UID the server just reported
     * where it did not have them, and needs nothing else: it has already been
     * through PostIngestPipeline once. Running it again would record a second
     * `created` for an id JMAP clients hold and re-apply the user's rules to
     * mail they may since have filed by hand — the same reasoning that keeps
     * the Gmailify claim out of the pipeline.
     *
     * Two shapes of row can be claimed: a copy already filed in this very
     * folder (Sent only), which gains this one as another location, and a copy
     * the account holds with no server address at all.
     */
    public function claim(Mailbox $mailbox, string $rfcMessageId, int $uid): ?Message
    {
        $rfcMessageId = MessageIdHelper::normalise($rfcMessageId);

        if ('' === $rfcMessageId) {
            return null;
        }

        $account = $mailbox->account;

        if (null === $account) {
            return null;
        }

        // Second server-side copy of a message already filed here — our APPEND
        // plus a provider that saves its own Sent copy of everything it
        // relays. Both are the same mail, one message with two copies. The
        // provider's copy can differ in size from ours, which is why ImapCopies
        // does not recognise it and this does.
        //
        // Only in Sent, where "two copies in one folder" means that and only
        // that. Elsewhere a repeated Message-ID is somebody else's doing — a
        // list that resent, a server that redelivered — and folding those
        // together would be this class quietly deciding what counts as the
        // same incoming mail, which is not its job.
        if (MailboxSpecialUse::SENT === $mailbox->specialUse) {
            $sameFolder = $this->messageImapRepository->findInMailboxByMessageId($mailbox, $rfcMessageId);

            if (null !== $sameFolder) {
                $sameFolder->addLocation($mailbox, $uid);
                $this->followToTheBin($sameFolder, $mailbox, $uid);

                return $sameFolder;
            }
        }

        // A row the send path filed and is waiting for its Sent copy is only
        // the Sent folder's to claim. Elsewhere the same Message-ID is the
        // copy you Cc'd to yourself, which is a message of its own.
        $claimable = $this->messageImapRepository->findUnlocatedByMessageId(
            $account,
            $rfcMessageId,
            MailboxSpecialUse::SENT === $mailbox->specialUse,
        );

        if (null === $claimable) {
            return null;
        }

        $this->takeOver($claimable, $mailbox, $account, $uid);
        $this->followToTheBin($claimable, $mailbox, $uid);

        return $claimable;
    }

    /**
     * The row that already stands for a message with no Message-ID, matched
     * by MessageSyncer::fingerprintOf(), or null to let the syncer insert.
     *
     * Only for rows with no server address and no Message-ID — the shape a
     * protocol switch leaves (#289): mail POP3 fetched, which IMAP now finds
     * again under a UID. Without it every such message came back as a second
     * row. claim() cannot help: it matches on the id these messages lack.
     * Taking the row over gives it the UID, which also takes it out of the
     * candidates, so two look-alike messages fill two rows rather than one.
     *
     * @param array{from: string, subject: string, date: \DateTimeImmutable} $fingerprint
     */
    public function claimByFingerprint(Mailbox $mailbox, array $fingerprint, int $uid): ?Message
    {
        $account = $mailbox->account;

        if (null === $account) {
            return null;
        }

        $claimable = $this->messageImapRepository->findAdoptable($account, '', $fingerprint, notInPop3Ledger: false);

        if (null === $claimable) {
            return null;
        }

        $this->logger->info('Reconciled a message without a Message-ID onto the row it already had', [
            'mailbox' => $mailbox->fullPath,
            'uid'     => $uid,
            'row'     => $claimable->id,
        ]);

        return $this->takeOver($claimable, $mailbox, $account, $uid);
    }

    /**
     * A Sent copy found for mail already in the bin goes to the bin too (#1353).
     *
     * The row the composer writes has no server address until the Sent
     * folder's next sync finds our APPEND, and a conversation deleted in that
     * window — answer, then delete it, the usual way to be done with one —
     * moved everything on the server but the reply: trash() moves the copy a
     * row points at, and this row pointed at none. plMail hid it, since the
     * row wears Trash; the server kept it in Sent, and so did every other
     * client and the next device to sync the account. The same goes for the
     * second Sent copy a provider files of everything it relays, which can
     * turn up after the first one has been moved.
     *
     * Only for the Trash label on the row, which is what the person did; a
     * copy that merely sits beside binned mail in a conversation is not
     * theirs to throw away here.
     */
    private function followToTheBin(Message $message, Mailbox $mailbox, int $uid): void
    {
        if (MailboxSpecialUse::SENT !== $mailbox->specialUse || false === $message->isInTrash()) {
            return;
        }

        $this->propagator->trashCopyOnImap($message, $mailbox, $uid);

        $this->logger->info('Sent copy of mail already in the bin found; moving it to the bin', [
            'mailbox' => $mailbox->fullPath,
            'uid'     => $uid,
            'row'     => $message->id,
        ]);
    }

    /**
     * Give an address-less row the folder and UID the server just reported,
     * with the folder's label, and tell JMAP clients its mailboxes changed.
     */
    private function takeOver(Message $claimable, Mailbox $mailbox, Account $account, int $uid): Message
    {
        $claimable->locate($mailbox, $uid);

        $mailboxLabel = $mailbox->label;

        if (null !== $mailboxLabel) {
            $claimable->addLabel($mailboxLabel);
            $claimable->thread?->addLabel($mailboxLabel);

            // Nothing was created, but mailboxIds changed: EmailMapper reads
            // those off the labels, so a client that is following this id has
            // to be told the message now lives in a folder it did not before.
            $this->stateManager->recordUpdated(
                (int) $account->id,
                JmapObjectType::Email,
                (string) $claimable->id,
            );

            $claimedThread = $claimable->thread;

            if (null !== $claimedThread) {
                $this->stateManager->recordThreadsTouched(
                    (int) $account->id,
                    [(int) $claimedThread->id],
                );
            }
        }

        return $claimable;
    }
}

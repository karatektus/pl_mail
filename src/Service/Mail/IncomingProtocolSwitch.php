<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Account\IncomingProtocol;
use App\Entity\Mail\Account;
use App\Repository\Label\LabelBinding\LabelBindingRepository;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Repository\Mail\Message\MessageJmapRepository;
use App\Repository\Mail\Message\MessageImapRepository;
use App\Repository\Mail\Pop3Uidl\Pop3UidlRepository;
use Psr\Log\LoggerInterface;

/**
 * An account that changes how its incoming mail is read — IMAP, POP3 or JMAP,
 * from any to any — keeping the mail it has (#289, #27).
 *
 * The mail on the server does not change when the protocol does; only the
 * names the server gives it do. An IMAP UID means nothing to a POP3 session
 * and a UIDL nothing to an IMAP one, so a switch keeps every row and drops
 * every server address, exactly as a UIDVALIDITY change does
 * (VanishedMessageReconciler::invalidate()). What the next sync then does with
 * the rows it finds is the same in both directions — it recognises them by
 * Message-ID instead of storing them a second time:
 *
 *  - To POP3: the account is flagged as adopting (Account::$pop3Adopting), and
 *    its first POP3 pass records a message the account already holds as
 *    stored rather than fetching it. The IMAP INBOX row is
 *    the mailbox POP3 files into from then on. Folders other than the inbox
 *    keep their mail and simply stop syncing: POP3 has no folders to sync
 *    them from.
 *  - To IMAP: every folder is unplanned, so it is read like a first one, and
 *    SentCopyReconciler::claim() matches each message to the address-less
 *    row the account already holds for it — the same path a UIDVALIDITY
 *    rebuild takes — or claimByFingerprint() when it has no Message-ID. Mail POP3 deleted from the server stays here, with no
 *    address, which is where it was all along.
 *
 * Mail with no Message-ID is recognised by its sender, subject and Date
 * header instead (MessageSyncer::fingerprintOf()). Only a message with
 * neither a Message-ID nor a Date header cannot be recognised; it is stored
 * a second time, which is a duplicate and never a loss.
 *
 * Dropping the addresses is also what keeps the old protocol from being used
 * by anything still queued: flag changes, moves and purges all act on rows
 * with an IMAP UID, and after a switch to POP3 there are none.
 */
final readonly class IncomingProtocolSwitch
{
    public function __construct(
        private MailboxRepository      $mailboxes,
        private MessageImapRepository $messageImapRepository,
        private MessageJmapRepository $messageJmapRepository,
        private Pop3UidlRepository     $uidls,
        private LoggerInterface        $logger,
        private LabelBindingRepository $bindings
    ) {
    }

    /**
     * Bring the account's sync state in line with the protocol it now has.
     *
     * Called with the protocol it had before the change; does nothing when
     * that is the one it still has. The caller flushes.
     */
    public function switched(Account $account, IncomingProtocol $from): void
    {
        $to = $account->incomingProtocol;

        if ($from === $to || true === $account->isGmail() || true === $account->isMicrosoft()) {
            return;
        }

        $unlocated = 0;

        foreach ($this->mailboxes->findBy(['account' => $account]) as $mailbox) {
            $unlocated += $this->messageImapRepository->unlocateAll($mailbox);

            $mailbox->uidValidity       = null;
            $mailbox->lastSeenUid       = 0;
            $mailbox->sweptAt           = null;
            $mailbox->failedUid         = null;
            $mailbox->failedUidAttempts = 0;

            // To IMAP: unplanned, so each folder is read like a first one and
            // its rows are matched as their pages come in. To POP3 or JMAP:
            // finished, because there is no IMAP import left to do and the
            // tracker would otherwise show one running for ever.
            $mailbox->importFloorUid = $to->isImap() ? null : 0;
            $mailbox->dropRecovery();
        }

        // UIDLs belong to the POP3 server's view of the mailbox, which a
        // switch in either direction makes stale.
        $this->uidls->forget($account);

        $account->pop3Adopting = $to->isPop3();

        $this->switchedJmap($account, $from, $to);

        $this->logger->info('Account changed incoming protocol; server addresses dropped, mail kept', [
            'accountId' => $account->id,
            'from'      => $from->value,
            'to'        => $to->value,
            'unlocated' => $unlocated,
        ]);
    }

    /**
     * The JMAP half of a switch, in either direction.
     *
     * To JMAP: every sync state is dropped so the first JMAP sync plans an
     * import, and that import recognises the rows the account already holds by
     * Message-ID and gives them their JMAP ids instead of storing them again —
     * see JmapEmailSyncer::store(). Push is turned on, as for a JMAP account
     * created new: its server pushes over the session the account already has.
     *
     * From JMAP: the Email ids and the remote mailbox ids go, for the reason
     * unlocateAll() drops UIDs — they name nothing to the new protocol, and
     * anything still queued for them must find nothing to act on — and so do
     * the JMAP states, the import plan and the webhook. The webhook is only
     * forgotten here, not destroyed on the server: that is a call to a server
     * the account has just stopped using, and an unrenewed subscription
     * expires by itself. Push goes off, because IMAP's equivalent is IDLE per
     * folder, which this switch does not govern.
     */
    private function switchedJmap(Account $account, IncomingProtocol $from, IncomingProtocol $to): void
    {
        if (false === $from->isJmap() && false === $to->isJmap()) {
            return;
        }

        foreach (['Email', 'Mailbox'] as $type) {
            $account->rememberJmapState($type, null);
        }

        $account->jmapImport           = null;
        $account->jmapPushSubscription = null;

        if (true === $to->isJmap()) {
            $account->pushEnabled = true;

            return;
        }

        $this->messageJmapRepository->forgetJmapIds($account);
        $this->bindings->forgetJmapMailboxIds($account);

        $account->pushEnabled = false;
    }
}

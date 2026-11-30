<?php

declare(strict_types=1);

namespace App\Service\Gmail;

use App\Domain\Enum\Mail\GmailSkipReason;
use App\Entity\Mail\Account;
use App\Entity\Mail\GmailSkippedMessage;
use App\Entity\Mail\Message;
use App\Repository\Calendar\EventProposal\EventProposalRepository;
use App\Repository\Calendar\EventSourceLink\EventSourceLinkRepository;
use App\Repository\Insight\InsightReport\InsightReportRepository;
use App\Repository\Insight\MailInsight\MailInsightRepository;
use App\Repository\Mail\GmailSkippedMessage\GmailSkippedMessageRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Imap\MessageThreader;
use App\Service\Mail\MessageCategorizer;
use App\Service\Mail\MessageEraser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Merge one message a Gmail account and the account it collects for both list.
 *
 * Until the two are linked each stores its own copy (#842). Linking them
 * decides where new mail goes; this is for what is doubled already.
 *
 * ── Which rows are one message ───────────────────────────────────────────────
 * The ones the sync would have merged had the link been there when they came
 * in (SyncGmailMessageBatchHandler): received mail that GmailAddressFilter
 * gives to the collected account, or to nobody. Mail that names the Gmail
 * account as well stays on both, as it does when it arrives. What the Gmail
 * account sent stays its own, and so does a message one account wrote to the
 * other: there the two rows are what was sent and what was received.
 *
 * ── Which row stays ──────────────────────────────────────────────────────────
 * The collected account's, which its own server decides about. It takes the
 * Gmail id and labels (attach()) and whatever points at the
 * other row, which is erased here only: Gmail keeps its message.
 *
 * One of another Gmail account has an id of its own and cannot take a second.
 * The message is written down as held elsewhere, as the sync does, so the next
 * listing does not fetch it again.
 */
readonly class GmailTwinMerger
{
    public function __construct(
        private MessageRepository             $messages,
        private GmailSkippedMessageRepository $skipped,
        private MailInsightRepository         $insights,
        private InsightReportRepository       $insightReports,
        private EventSourceLinkRepository     $eventSourceLinks,
        private EventProposalRepository       $eventProposals,
        private GmailAddressFilter            $addresses,
        private GmailifyLinks                 $links,
        private GmailMessageBuilder           $messageBuilder,
        private MessageCategorizer            $categorizer,
        private MessageThreader               $threader,
        private MessageEraser                 $eraser,
        private EntityManagerInterface        $em,
    ) {}

    /** @return bool whether the two became one */
    public function merge(int $gmailRowId, Account $carrier, Account $account): bool
    {
        $gmailRow = $this->messages->find($gmailRowId);

        if (null === $gmailRow || false === $this->isCollected($gmailRow, $carrier, $account)) {
            return false;
        }

        $kept = $this->ownCopy($gmailRow, $account);

        if (null === $kept) {
            return false;
        }

        $gmailId  = (string) $gmailRow->gmailId;
        $labelIds = array_values($gmailRow->gmailLabelIds ?? []);

        $this->movePointers($gmailRow, $kept);

        // A path the row that stays names too is not the other's to delete.
        if (null !== $gmailRow->rawPath && $gmailRow->rawPath === $kept->rawPath) {
            $gmailRow->rawPath = null;
        }

        $this->eraser->erase($gmailRow);

        if (true === $account->isGmail()) {
            if ([] === $this->skipped->findGmailIdsAmong($carrier, [$gmailId])) {
                $this->em->persist(new GmailSkippedMessage($carrier, $gmailId, GmailSkipReason::HeldElsewhere, $labelIds));
            }
        } else {
            $this->attach($kept, $carrier, $gmailId, $labelIds);
        }

        // Each on its own: the next message may be in the same conversation,
        // and reads its thread as this one left it.
        $this->em->flush();

        return true;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /** The sync's rule, put to a row that is already stored. */
    private function isCollected(Message $gmailRow, Account $carrier, Account $account): bool
    {
        $labelIds = $gmailRow->gmailLabelIds ?? [];

        if (true === in_array('SENT', $labelIds, true) || true === in_array('DRAFT', $labelIds, true)) {
            return false;
        }

        $headers = [];

        // A header that came more than once is stored as a list.
        foreach (['delivered-to', 'to', 'cc'] as $name) {
            $headers[$name] = implode(', ', (array) ($gmailRow->headers[$name] ?? ''));
        }

        $owner = $this->addresses->resolveReceivedAccount($headers, $carrier, $this->addresses->siblingMap($carrier, [$account]));

        return null === $owner || $owner === $account;
    }

    private function ownCopy(Message $gmailRow, Account $account): ?Message
    {
        $own = $this->addresses->ownAddresses($account);

        foreach ($this->messages->findBy(['account' => $account, 'messageId' => $gmailRow->messageId], ['id' => 'ASC']) as $copy) {
            if (true === in_array($this->addresses->normalise((string) $copy->fromAddress), $own, true)) {
                continue;
            }

            if (true === $account->isGmail() || null === $copy->gmailId || '' === $copy->gmailId) {
                return $copy;
            }
        }

        return null;
    }

    /**
     * Give a copy the Gmail id, labels and carrier,
     * and the inbox category those labels decide. Its own server keeps
     * deciding where it is and whether it is read.
     *
     * What SyncGmailMessageBatchHandler::enrichExisting() does when a message
     * arrives, for one stored on both accounts before they were linked.
     *
     * Not flushed; the caller flushes.
     *
     * @param list<string> $labelIds
     */
    private function attach(Message $row, Account $carrier, string $gmailId, array $labelIds): void
    {
        $row->gmailId             = $gmailId;
        $row->gmailCarrierAccount = $carrier;
        $row->gmailLabelIds       = $labelIds;

        $this->messageBuilder->applyTranslatedLabels($row, $labelIds, $row->account, $carrier, true);

        // No correspondents, for enrichExisting()'s reason: with Gmail's labels
        // on the row the categorizer reads those.
        $row->category = $this->categorizer->categorize($row, [], $row->account->usr->categorySorting);

        if (null !== $row->thread) {
            $this->threader->refreshCategory($row, $row->thread);
        }

        $this->links->touched($row);
    }

    private function movePointers(Message $gmailRow, Message $kept): void
    {
        $this->eventSourceLinks->moveToMessage((int) $gmailRow->id, (int) $kept->id);
        $this->eventProposals->moveToMessage((int) $gmailRow->id, (int) $kept->id);
        $this->insightReports->moveToMessage((int) $gmailRow->id, (int) $kept->id);

        // An insight is one per account and thing. Where the account has one
        // for the same thing already, the Gmail account's keeps its card and
        // only loses its link to the mail.
        foreach ($this->insights->findBy(['message' => $gmailRow]) as $insight) {
            if (null !== $this->insights->findOneBy(['account' => $kept->account, 'dedupeKey' => $insight->dedupeKey])) {
                $insight->message = null;

                continue;
            }

            $insight->message = $kept;
            $insight->thread  = $kept->thread;
            $insight->account = $kept->account;
        }
    }
}

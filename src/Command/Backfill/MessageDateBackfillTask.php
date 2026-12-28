<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Domain\Helper\MailDateHelper;
use App\Domain\Helper\MessageParser;
use App\Domain\Helper\RawMessageStorage;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Infrastructure\ImapClient\ImapSession;
use App\Repository\Mail\Message\MessageBackfillRepository;
use App\Service\Imap\ImapConnector;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Dates stored mail again whose Date header was missing or unusual (#1320).
 *
 * Before MailDateHelper, a message without a readable Date was filed under
 * the moment the sync fetched it, and one in C's asctime shape under a year
 * the parser made up. An import of an old mailbox put such mail at the top of
 * the inbox, dated the day of the import. New mail is dated by the Received
 * header and the server's INTERNALDATE; this is for the mail already here.
 *
 * ── What it reads ────────────────────────────────────────────────────────────
 * Only rows whose stored Date header is absent or not in the plain RFC 5322
 * shape (MessageBackfillRepository::findIdsWithUnusualDateHeader()), and only
 * those dated by their own headers: IMAP and POP3. Each original is parsed
 * again and dated by MailDateHelper::writtenAt(), the rule a sync uses.
 *
 * ── When the original says nothing ───────────────────────────────────────────
 * A sent copy has no Date it can read and no Received header. For those the
 * IMAP server is asked for the INTERNALDATE of the UID the row is stored
 * under, a folder at a time, which is what a sync would now have used. A
 * POP3 message has no server to ask and keeps its date; so does one whose
 * server cannot be reached, until the next run.
 *
 * ── What is written ──────────────────────────────────────────────────────────
 * receivedAt, and sentAt where the row has one, as MessageSyncer writes them
 * for a new message: both from the same date. A draft keeps its null sentAt.
 * The conversation's last activity follows by itself — the database
 * recomputes it whenever a message's dates change (Version20261227120000).
 *
 * A backfill rather than an upgrade task, because it asks IMAP servers, and
 * an upgrade must not wait for one. Idempotent: a row whose date is already
 * the one its message gives is not written.
 */
final readonly class MessageDateBackfillTask implements CountableBackfillTaskInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MessageBackfillRepository $messageBackfillRepository,
        private RawMessageStorage         $rawStorage,
        private ImapConnector             $connector,
        private EntityManagerInterface    $em,
        private LoggerInterface           $logger,
    ) {}

    public function getName(): string
    {
        return 'message-dates';
    }

    public function getDescription(): string
    {
        return 'Date IMAP and POP3 mail again whose Date header was missing or unusual, from its Received header or the server.';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-28');
    }

    public function isSafeToRunAgain(): bool
    {
        return true;
    }

    /** A table repair: every candidate, whatever its age. */
    public function countCandidates(?DateTimeImmutable $since): int
    {
        return $this->messageBackfillRepository->countWithUnusualDateHeader();
    }

    public function run(SymfonyStyle $io): int
    {
        $total = $this->messageBackfillRepository->countWithUnusualDateHeader();

        if (0 === $total) {
            $io->success('Nothing to read — every stored message has a Date header in the usual shape.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId    = 0;
        $redated   = 0;
        $undatable = 0;

        while (true) {
            $ids = $this->messageBackfillRepository->findIdsWithUnusualDateHeader($lastId, self::BATCH_SIZE);

            if ([] === $ids) {
                break;
            }

            $lastId = $ids[count($ids) - 1];
            $askFor = [];

            foreach ($this->messageBackfillRepository->findByIds($ids) as $message) {
                $date = $this->dateFromOriginal($message);

                if (null !== $date) {
                    $redated += true === self::redate($message, $date) ? 1 : 0;

                    continue;
                }

                $askFor[] = $message;
            }

            $grouped = $this->byFolder($askFor);
            $asked   = 0;

            foreach ($grouped as [$account, $folders]) {
                $arrivals = $this->internalDates($account, $folders);

                foreach ($folders as $path => $messages) {
                    foreach ($messages as $uid => $message) {
                        ++$asked;
                        $date = $arrivals[$path][$uid] ?? null;

                        if (null === $date) {
                            ++$undatable;

                            continue;
                        }

                        $redated += true === self::redate($message, $date) ? 1 : 0;
                    }
                }
            }

            // POP3 mail, and mail in no IMAP folder, that its original could
            // not date: nobody to ask.
            $undatable += count($askFor) - $asked;

            $io->progressAdvance(count($ids));

            $this->em->flush();
            $this->em->clear();
        }

        $io->progressFinish();
        $io->success(sprintf(
            '%d message(s) dated again, %d read, %d could not be dated and keep their date.',
            $redated,
            $total,
            $undatable,
        ));

        return Command::SUCCESS;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * The date the original gives by the sync's rule, or null when it gives
     * none — or cannot be read, which is the same answer for a stored row.
     */
    private function dateFromOriginal(Message $message): ?DateTimeImmutable
    {
        $path = (string) $message->rawPath;

        try {
            if (false === $this->rawStorage->exists($path)) {
                return null;
            }

            return MailDateHelper::writtenAt(
                MessageParser::parse((string) file_get_contents($this->rawStorage->getAbsolutePath($path))),
            );
        } catch (Throwable $e) {
            // Skipped rather than fatal: one unreadable file is one message
            // that keeps its date, and stopping would leave every later one too.
            $this->logger->warning('Could not read a stored message to date it again', [
                'messageId' => $message->id,
                'error'     => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * The messages by IMAP account and folder, under the UID each is stored
     * under there. One location is enough: every copy of a message has the
     * same INTERNALDATE unless a client re-uploaded it, and then the first is
     * as good as any. POP3 locations carry no UID and drop out here.
     *
     * @param list<Message> $messages
     *
     * @return array<int, array{0: Account, 1: array<string, array<int, Message>>}>
     */
    private function byFolder(array $messages): array
    {
        $groups = [];

        foreach ($messages as $message) {
            foreach ($message->locations as $location) {
                $path = $location->mailbox->fullPath;

                if (null === $location->imapUid || null === $path || true === $message->account->isPop3()) {
                    continue;
                }

                $account = $message->account;

                $groups[(int) $account->id] ??= [$account, []];
                $groups[(int) $account->id][1][$path][$location->imapUid] = $message;

                break;
            }
        }

        return $groups;
    }

    /**
     * Each folder's INTERNALDATEs for the UIDs asked about, in UTC.
     *
     * @param array<string, array<int, Message>> $folders
     *
     * @return array<string, array<int, DateTimeImmutable>>
     */
    private function internalDates(Account $account, array $folders): array
    {
        $session = null;
        $dates   = [];

        try {
            $session = $this->connector->session($account);

            foreach ($folders as $path => $messages) {
                $fetched = $session->uidFetch($path, ImapSession::uidSet(array_keys($messages)), ['INTERNALDATE']);

                foreach ($fetched as $uid => $items) {
                    $date = MailDateHelper::ofInternalDate($items['INTERNALDATE'] ?? null);

                    if (null !== $date) {
                        $dates[$path][$uid] = $date;
                    }
                }
            }
        } catch (Throwable $e) {
            // One account whose server is away or whose sign-in has lapsed
            // must not keep the others' mail from being dated. What was
            // fetched before the failure is still used.
            $this->logger->warning('Could not ask the IMAP server for arrival times to date mail again', [
                'accountId' => $account->id,
                'error'     => $e->getMessage(),
                'exception' => $e,
            ]);
        } finally {
            try {
                $session?->logout();
            } catch (Throwable) {
                // The connection is gone either way.
            }
        }

        return $dates;
    }

    /**
     * @return bool true when the row's date changed
     */
    private static function redate(Message $message, DateTimeImmutable $date): bool
    {
        if ($message->receivedAt?->getTimestamp() === $date->getTimestamp()) {
            return false;
        }

        $message->receivedAt = $date;

        if (null !== $message->sentAt) {
            $message->sentAt = $date;
        }

        return true;
    }
}

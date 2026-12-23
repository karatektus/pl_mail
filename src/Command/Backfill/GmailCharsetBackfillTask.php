<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Repository\Mail\Message\MessageBackfillRepository;
use App\Service\Gmail\GmailMessageBuilder;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\MailBodySanitizer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Gives Gmail mail its text back that was converted to UTF-8 twice (#1234).
 *
 * Gmail hands over a body in ISO-2022-JP or Shift_JIS already as UTF-8, under
 * the sender's unchanged label, and GmailMessageBuilder converted it once more.
 * What that left is question marks and half-width katakana, which cannot be
 * converted back: the characters are gone from the row. The builder no longer
 * does it; this is for the mail that arrived before.
 *
 * ── Why it asks Gmail ────────────────────────────────────────────────────────
 * Gmail is the only place that still has the text, so the message is fetched
 * again and its bodies read by the same code a sync uses. Nothing else on the
 * row is written: labels, flags and attachments are the sync's business and
 * have moved on since.
 *
 * A backfill rather than an upgrade task, because it needs the network and
 * each account's sign-in, and an upgrade must not wait for either.
 *
 * Idempotent: a body that already reads as Gmail sends it is not written. A
 * message Gmail could not be asked about is left for the next run.
 */
final readonly class GmailCharsetBackfillTask implements CountableBackfillTaskInterface
{
    private const int BATCH_SIZE = 50;

    public function __construct(
        private MessageBackfillRepository $messageBackfillRepository,
        private GmailApiClient            $gmail,
        private GmailMessageBuilder       $builder,
        private MailBodySanitizer         $sanitizer,
        private EntityManagerInterface    $em,
        private LoggerInterface           $logger,
    ) {}

    public function getName(): string
    {
        return 'gmail-charset';
    }

    public function getDescription(): string
    {
        return 'Fetch Gmail mail in Japanese, Chinese and Korean charsets again where its text was stored garbled.';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-23');
    }

    public function isSafeToRunAgain(): bool
    {
        return true;
    }

    /** A table repair walks everything, so it has no window to count within. */
    public function countCandidates(?DateTimeImmutable $since): int
    {
        return $this->messageBackfillRepository->countGmailInMultiByteCharset();
    }

    public function run(SymfonyStyle $io): int
    {
        $total = $this->messageBackfillRepository->countGmailInMultiByteCharset();

        if (0 === $total) {
            $io->success('Nothing to read — no Gmail message uses one of these charsets.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId   = 0;
        $repaired = 0;
        $unread   = 0;

        while (true) {
            $ids = $this->messageBackfillRepository->findGmailIdsInMultiByteCharset($lastId, self::BATCH_SIZE);

            if ([] === $ids) {
                break;
            }

            $lastId = $ids[count($ids) - 1];

            foreach ($this->byMailbox($this->messageBackfillRepository->findByIds($ids)) as [$account, $messages]) {
                $payloads = $this->fetch($account, array_map('strval', array_keys($messages)));

                foreach ($messages as $gmailId => $message) {
                    if (false === isset($payloads[$gmailId])) {
                        ++$unread;

                        continue;
                    }

                    if (true === $this->repair($message, $payloads[$gmailId])) {
                        ++$repaired;
                    }
                }
            }

            $io->progressAdvance(count($ids));

            $this->em->flush();
            $this->em->clear();
        }

        $io->progressFinish();
        $io->success(sprintf('%d message(s) repaired, %d read, %d could not be fetched from Gmail.', $repaired, $total - $unread, $unread));

        return Command::SUCCESS;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * The messages under the mailbox that issued their Gmail id, keyed by it.
     *
     * A message whose Gmail account is not connected any more is in no group:
     * nobody can be asked about it.
     *
     * @param list<Message> $messages
     *
     * @return array<int, array{0: Account, 1: array<array-key, Message>}>
     */
    private function byMailbox(array $messages): array
    {
        $groups = [];

        foreach ($messages as $message) {
            $account = $message->gmailApiAccount;

            if (null === $account) {
                continue;
            }

            $groups[(int) $account->id] ??= [$account, []];
            $groups[(int) $account->id][1][(string) $message->gmailId] = $message;
        }

        return $groups;
    }

    /**
     * @param list<string> $gmailIds
     *
     * @return array<string, array<string,mixed>>
     */
    private function fetch(Account $account, array $gmailIds): array
    {
        try {
            return $this->gmail->getMessages($account, $gmailIds)['payloads'];
        } catch (Throwable $e) {
            // One account whose sign-in has lapsed must not keep the others'
            // mail from being repaired.
            $this->logger->warning('Could not fetch Gmail messages for the charset repair', [
                'accountId' => $account->id,
                'error'     => $e->getMessage(),
                'exception' => $e,
            ]);

            return [];
        }
    }

    /**
     * @param array<string,mixed> $payload
     *
     * @return bool true when a body was wrong
     */
    private function repair(Message $message, array $payload): bool
    {
        // An encrypted message's row holds no body on purpose: see
        // MessageCryptoDetector::seal().
        if (null !== $message->crypto) {
            return false;
        }

        $body    = $this->builder->bodyOf($payload);
        $changed = false;

        if ('' !== $body->bodyText && $body->bodyText !== $message->bodyText) {
            $message->bodyText = $body->bodyText;
            $changed           = true;
        }

        if ('' !== $body->bodyHtml && $body->bodyHtml !== $message->bodyHtml) {
            $message->bodyHtml = $body->bodyHtml;
            $changed           = true;
        }

        if (true === $changed) {
            // bodyHtmlSafe is what the reading pane renders; bodyHtml alone
            // would repair the database and leave the screen as it was.
            $this->sanitizer->sanitize($message);
        }

        return $changed;
    }
}

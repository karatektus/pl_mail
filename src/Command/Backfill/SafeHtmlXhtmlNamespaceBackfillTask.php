<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Repository\Mail\Message\MessageBackfillRepository;
use App\Service\Mail\MailBodySanitizer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Repairs Message::bodyHtmlSafe for mail whose stylesheet was dropped because
 * the mail declared the XHTML namespace on `<html>`.
 *
 * The HTML5 parser writes that namespace out twice when the mail declares it,
 * and Html5CssInliner removed only one copy: every element stayed in the
 * namespace, no selector matched, and the mail was stored without any of its
 * `<style>` rules. Html5CssInliner removes both now; this is for the mail that
 * arrived before it.
 *
 * Repairable locally, as the table-link damage was: bodyHtml is the sender's
 * own copy and was never touched, and sanitising again is the whole fix.
 *
 * A task of its own, as safe-html-table-links is, because each walks a set
 * chosen by its own cause and reports what it repaired. Keyset pagination by id
 * with an unchanging cursor, as there: a repaired row still matches the
 * predicate.
 */
final readonly class SafeHtmlXhtmlNamespaceBackfillTask implements CountableBackfillTaskInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MessageBackfillRepository $messageBackfillRepository,
        private MailBodySanitizer      $bodySanitizer,
        private EntityManagerInterface $em
    ) {}

    public function getName(): string
    {
        return 'safe-html-xhtml-namespace';
    }

    public function getDescription(): string
    {
        return 'Re-sanitize Message.bodyHtmlSafe for HTML bodies that declare the XHTML namespace and carry a stylesheet, restoring the styles that were dropped.';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01');
    }

    /**
     * Safe to repeat: the display copy is rebuilt from bodyHtml, the sender's
     * untouched original, so a second run arrives at the same copy.
     */
    public function isSafeToRunAgain(): bool
    {
        return true;
    }

    /** A stylesheet repair walks everything, so it has no window to count within. */
    public function countCandidates(?DateTimeImmutable $since): int
    {
        return $this->messageBackfillRepository->countWithXhtmlNamespaceAndStyle();
    }

    public function run(SymfonyStyle $io): int
    {
        $total = $this->messageBackfillRepository->countWithXhtmlNamespaceAndStyle();

        if (0 === $total) {
            $io->success('Nothing to repair — no stored HTML body declares the XHTML namespace beside a stylesheet.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId    = 0;
        $processed = 0;
        $repaired  = 0;

        while (true) {
            $messages = $this->messageBackfillRepository->findWithXhtmlNamespaceAndStyle($lastId, self::BATCH_SIZE);

            if (count($messages) === 0) {
                break;
            }

            foreach ($messages as $message) {
                $lastId = (int) $message->id;
                $before = $message->bodyHtmlSafe;

                $this->bodySanitizer->sanitize($message);

                if ($before !== $message->bodyHtmlSafe) {
                    ++$repaired;
                }

                ++$processed;
                $io->progressAdvance();
            }

            $this->em->flush();
            $this->em->clear();
        }

        $io->progressFinish();
        $io->success(sprintf('Re-sanitized %d message(s), %d of them changed.', $processed, $repaired));

        return Command::SUCCESS;
    }
}

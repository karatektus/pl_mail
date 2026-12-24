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
 * Repairs Message::bodyHtmlSafe for mail whose desktop layout was left out.
 *
 * Templates built for the phone first switch their desktop layout on with a
 * minimum-width media query, and the inliner left every media query out, so
 * such a mail showed its phone layout in a desktop reading pane. WideScreenRules
 * keeps those rules on their elements now, for the browser to apply where the
 * frame is wide enough; this is for the mail that arrived before it.
 *
 * Repairable locally, as the media-query spelling was: bodyHtml is the
 * sender's own copy and was never touched, and sanitising again is the whole
 * fix. Keyset pagination by id with an unchanging cursor, as there: a repaired
 * row still matches the predicate.
 */
final readonly class SafeHtmlWideScreenMediaBackfillTask implements CountableBackfillTaskInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MessageBackfillRepository $messageBackfillRepository,
        private MailBodySanitizer      $bodySanitizer,
        private EntityManagerInterface $em
    ) {}

    public function getName(): string
    {
        return 'safe-html-wide-screen-media';
    }

    public function getDescription(): string
    {
        return 'Re-sanitize Message.bodyHtmlSafe for HTML bodies with a minimum-width media query, so a layout built for the phone first shows its desktop layout.';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-17');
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
        return $this->messageBackfillRepository->countWithMinWidthMediaQuery();
    }

    public function run(SymfonyStyle $io): int
    {
        $total = $this->messageBackfillRepository->countWithMinWidthMediaQuery();

        if (0 === $total) {
            $io->success('Nothing to repair — no stored HTML body has a minimum-width media query.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId    = 0;
        $processed = 0;
        $repaired  = 0;

        while (true) {
            $messages = $this->messageBackfillRepository->findWithMinWidthMediaQuery($lastId, self::BATCH_SIZE);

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

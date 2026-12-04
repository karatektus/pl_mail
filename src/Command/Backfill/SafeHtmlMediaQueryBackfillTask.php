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
 * Repairs Message::bodyHtmlSafe for mail whose narrow-screen rules were
 * inlined as if they always applied.
 *
 * The inliner's library leaves media queries out, but recognised one only as
 * `@media` followed by a space. Minified templates write `@media(`, and every
 * rule inside was written onto its elements: phone-only blocks shown, desktop
 * columns stacked at full width, desktop-only blocks squeezed to nothing.
 * Html5CssInliner respells every media query first now; this is for the mail
 * that arrived before it.
 *
 * Repairable locally, as the XHTML-namespace damage was: bodyHtml is the
 * sender's own copy and was never touched, and sanitising again is the whole
 * fix. Keyset pagination by id with an unchanging cursor, as there: a repaired
 * row still matches the predicate.
 */
final readonly class SafeHtmlMediaQueryBackfillTask implements CountableBackfillTaskInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MessageBackfillRepository $messageBackfillRepository,
        private MailBodySanitizer      $bodySanitizer,
        private EntityManagerInterface $em
    ) {}

    public function getName(): string
    {
        return 'safe-html-media-query';
    }

    public function getDescription(): string
    {
        return 'Re-sanitize Message.bodyHtmlSafe for HTML bodies whose media queries the inliner missed, so narrow-screen rules no longer apply on every screen.';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-03');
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
        return $this->messageBackfillRepository->countWithMissedMediaQuery();
    }

    public function run(SymfonyStyle $io): int
    {
        $total = $this->messageBackfillRepository->countWithMissedMediaQuery();

        if (0 === $total) {
            $io->success('Nothing to repair — no stored HTML body writes a media query the inliner missed.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId    = 0;
        $processed = 0;
        $repaired  = 0;

        while (true) {
            $messages = $this->messageBackfillRepository->findWithMissedMediaQuery($lastId, self::BATCH_SIZE);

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

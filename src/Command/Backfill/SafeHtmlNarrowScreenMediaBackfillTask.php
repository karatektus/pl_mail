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
 * Repairs Message::bodyHtmlSafe for mail whose mobile layout was left out (#1325).
 *
 * Desktop-first templates inline a ~600px layout and collapse it for phones
 * inside a maximum-width media query. The inliner previously left max-width
 * queries out, so such mail kept its desktop table widths on phones.
 * WideScreenRules now keeps those rules in `data-plmail-narrow`, for the
 * browser to apply in narrow frames; this is for mail that arrived before it.
 */
final readonly class SafeHtmlNarrowScreenMediaBackfillTask implements CountableBackfillTaskInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MessageBackfillRepository $messageBackfillRepository,
        private MailBodySanitizer         $bodySanitizer,
        private EntityManagerInterface    $em,
    ) {}

    public function getName(): string
    {
        return 'safe-html-narrow-screen-media';
    }

    public function getDescription(): string
    {
        return 'Re-sanitize Message.bodyHtmlSafe for HTML bodies with a maximum-width media query, so desktop-first mail adapts to narrow screens.';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-28');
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
        return $this->messageBackfillRepository->countWithMaxWidthMediaQuery();
    }

    public function run(SymfonyStyle $io): int
    {
        $total = $this->messageBackfillRepository->countWithMaxWidthMediaQuery();

        if (0 === $total) {
            $io->success('Nothing to repair: no stored HTML body has a maximum-width media query.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId    = 0;
        $processed = 0;
        $repaired  = 0;

        while (true) {
            $ids = $this->messageBackfillRepository->findIdsWithMaxWidthMediaQuery($lastId, self::BATCH_SIZE);

            if ([] === $ids) {
                break;
            }

            $lastId = $ids[count($ids) - 1];

            foreach ($this->messageBackfillRepository->findByIds($ids) as $message) {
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

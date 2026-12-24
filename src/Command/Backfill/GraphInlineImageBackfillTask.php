<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Repository\Mail\Message\MessageBackfillRepository;
use App\Repository\Mail\MessageThread\MessageThreadRebuildRepository;
use App\Service\Graph\GraphMessageBuilder;
use App\Service\Mail\GraphApiClient;
use App\Service\Mail\MailBodySanitizer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Fetches the embedded images Microsoft 365 mail was stored without (#1202).
 *
 * Graph says `hasAttachments: false` of a message whose only attachments are
 * inline, and the sync took that as "nothing to list". The sync now reads the
 * body as well (GraphMessageBuilder::wantsAttachments()); this lists the
 * attachments of the mail that arrived before. The sync cannot do it, because
 * it never builds a message it already has.
 *
 * A backfill rather than an upgrade task, because it needs the network and
 * each account's sign-in, and an upgrade must not wait for either.
 *
 * Idempotent: a message that got its parts is no longer in the set. One that
 * names an image it never carried stays in it, and costs a request a run.
 */
final readonly class GraphInlineImageBackfillTask implements CountableBackfillTaskInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MessageBackfillRepository      $messageBackfillRepository,
        private MessageThreadRebuildRepository $messageThreadRebuildRepository,
        private GraphApiClient                 $graph,
        private GraphMessageBuilder            $builder,
        private MailBodySanitizer              $sanitizer,
        private EntityManagerInterface         $em,
        private LoggerInterface                $logger,
    ) {}

    public function getName(): string
    {
        return 'graph-inline-images';
    }

    public function getDescription(): string
    {
        return 'Fetch the embedded images Microsoft 365 mail was stored without, which show as blank rectangles.';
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
        return $this->messageBackfillRepository->countGraphWithoutEmbeddedImages();
    }

    public function run(SymfonyStyle $io): int
    {
        $total = $this->messageBackfillRepository->countGraphWithoutEmbeddedImages();

        if (0 === $total) {
            $io->success('Nothing to repair — no Microsoft 365 message is missing its embedded images.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId   = 0;
        $repaired = 0;

        while (true) {
            $messages = $this->messageBackfillRepository->findGraphWithoutEmbeddedImages($lastId, self::BATCH_SIZE);

            if ([] === $messages) {
                break;
            }

            $lastId = (int) $messages[count($messages) - 1]->id;

            foreach ($this->byAccount($messages) as [$account, $ofAccount]) {
                $listed = $this->list($account, array_map('strval', array_keys($ofAccount)));

                foreach ($ofAccount as $graphId => $message) {
                    if ([] === ($listed[$graphId] ?? [])) {
                        continue;
                    }

                    $this->builder->addAttachments($message, $listed[$graphId]);

                    // The safe copy lost the image's source when there was no
                    // part to point it at, so it is made again now there is.
                    $this->em->flush();
                    $this->sanitizer->sanitize($message);

                    ++$repaired;
                }
            }

            $io->progressAdvance(count($messages));

            $this->em->flush();
            $this->em->clear();
        }

        $io->progressFinish();

        // Listing brings a real file along with an image where there was one.
        if (0 < $repaired) {
            $this->messageThreadRebuildRepository->recomputeAttachmentCounts();
        }

        $io->success(sprintf('%d message(s) got their images back, of %d asked about.', $repaired, $total));

        return Command::SUCCESS;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * @param list<Message> $messages
     *
     * @return array<int, array{0: Account, 1: array<array-key, Message>}>
     */
    private function byAccount(array $messages): array
    {
        $groups = [];

        foreach ($messages as $message) {
            $account = $message->account;

            $groups[(int) $account->id] ??= [$account, []];
            $groups[(int) $account->id][1][(string) $message->graphId] = $message;
        }

        return $groups;
    }

    /**
     * @param list<string> $graphIds
     *
     * @return array<string, list<array<string,mixed>>>
     */
    private function list(Account $account, array $graphIds): array
    {
        try {
            return $this->graph->batchListAttachments($account, $graphIds);
        } catch (Throwable $e) {
            // One account whose sign-in has lapsed must not keep the others'
            // mail from being repaired.
            $this->logger->warning('Could not list Microsoft 365 attachments for the embedded-image repair', [
                'accountId' => $account->id,
                'error'     => $e->getMessage(),
                'exception' => $e,
            ]);

            return [];
        }
    }
}

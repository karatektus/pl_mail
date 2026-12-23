<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Domain\DTO\Mail\IngestedMessage;
use App\Domain\Helper\MessageIdHelper;
use App\Entity\Mail\Account;
use App\Infrastructure\Messaging\Message\SyncGraphMessageBatchMessage;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageThreadingRepository;
use DateTimeImmutable;
use App\Service\Graph\GraphMessageBuilder;
use App\Service\HarvestContactsService;
use App\Service\Mail\GraphApiClient;
use App\Service\Mail\PostIngestPipeline;
use App\Service\Mail\SyncNotifier;
use App\Service\Mail\SyncOrigin;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use App\Service\Graph\GraphApiSyncer;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Imports one chunk of Graph messages.
 *
 * Mirrors SyncGmailMessageBatchHandler, minus the Gmailify attribution
 * machinery: Exchange has no equivalent of Gmail fetching mail for a third
 * -party address, so every message in the batch belongs to the account that
 * fetched it.
 *
 * The retry path matters more here than for Gmail. Graph $batch sub-responses
 * fail individually, and mail throttling is per-mailbox with only ~4 concurrent
 * requests allowed — so a partially-throttled batch is routine, not
 * exceptional. Throttled ids are requeued as their own batch after a delay
 * rather than failing the whole job.
 */
#[AsMessageHandler]
final readonly class SyncGraphMessageBatchHandler
{
    /** Fallback delay when Graph did not send a Retry-After. */
    private const int RETRY_DELAY_MS = 30000;

    public function __construct(
        private MessageThreadingRepository $messageThreadingRepository,
        private AccountRepository      $accountRepository,
        private GraphApiClient         $apiClient,
        private GraphMessageBuilder    $messageBuilder,
        private HarvestContactsService $harvestService,
        private SyncNotifier           $syncNotifier,
        private MessageBusInterface    $bus,
        private PostIngestPipeline     $postIngest,
        private EntityManagerInterface $em,
        private LoggerInterface        $logger,
        private SyncOrigin             $origin
    ) {}

    public function __invoke(SyncGraphMessageBatchMessage $message): void
    {
        // Everything stored from here on is marked with what started this
        // sync. See SyncOrigin, and SyncAccountMessage for the `??`.
        $this->origin->during($message->trigger ?? null, fn () => $this->handle($message));
    }

    private function handle(SyncGraphMessageBatchMessage $message): void
    {
        $account = $this->accountRepository->find($message->accountId);

        if (null === $account) {
            $this->logger->warning('SyncGraphMessageBatch: account not found', [
                'accountId' => $message->accountId,
            ]);

            return;
        }

        $graphIds = array_values(array_unique($message->graphIds));

        if (count($graphIds) === 0) {
            return;
        }

        $result = $this->apiClient->batchGetMessages($account, $graphIds);

        $this->requeueThrottled($account, $result['throttled']);

        foreach ($result['failed'] as $failedId => $status) {
            // Graph's own reason travels with the status. Without it a 400 is
            // unactionable: it can be a malformed id, a $select this mailbox
            // will not serve, or a message type with no body to return, and
            // the log said only "400".
            $this->logger->error('SyncGraphMessageBatch: sub-request failed', [
                'accountId' => $account->id,
                'graphId'   => $failedId,
                'status'    => $status,
                'error'     => $result['errors'][$failedId] ?? null,
            ]);
        }

        $payloads = $result['messages'];

        if (count($payloads) === 0) {
            return;
        }

        // Batches can overlap across runs and retries, so re-check what is
        // already stored. Dedup is USER-scoped and keyed on the RFC Message-ID,
        // not the Graph id — Graph ids are locators that rotate on move when
        // the mailbox does not support immutable ids.
        $attachmentsByMessage = $this->fetchAttachments($account, $payloads);

        $built = [];

        foreach ($payloads as $payload) {
            $graphId      = (string) ($payload['id'] ?? '');
            $rfcMessageId = MessageIdHelper::normalise((string) ($payload['internetMessageId'] ?? ''));

            if ('' !== $rfcMessageId) {
                $existing = $this->messageThreadingRepository->findOneForAccountByMessageId($account, $rfcMessageId);

                if (null !== $existing) {
                    // Already have it under a previous (or rotated) address —
                    // re-point the locator and move on.
                    //
                    // Deliberately NOT recorded as a JMAP change: graphId is an
                    // internal locator that appears in no Email property, so a
                    // push here would wake every client for nothing. Label and
                    // flag changes arrive via GraphApiSyncer, which does record.
                    $existing->graphId = $graphId;

                    // And the full resource just fetched says whether this is
                    // still a draft. Filing a draft in Sent Items changes its
                    // id on a mailbox without immutable ids, so this is where
                    // that send is heard; the stored row would otherwise stay
                    // an unsent draft for good. Like the locator above it is
                    // not announced to JMAP clients: this handler has no
                    // change log. Only an explicit false counts: a payload that
                    // does not say is not an answer.
                    if (false === ($payload['isDraft'] ?? null)) {
                        $sentAt = $payload['sentDateTime'] ?? null;

                        try {
                            $at = is_string($sentAt) && '' !== $sentAt ? new DateTimeImmutable($sentAt) : new DateTimeImmutable();
                        } catch (\Exception) {
                            $at = new DateTimeImmutable();
                        }

                        $existing->settleAsSent($at);
                    }

                    continue;
                }
            }

            try {
                $entity = $this->messageBuilder->build(
                    $payload,
                    $account,
                    $attachmentsByMessage[$graphId] ?? [],
                );

                $this->em->persist($entity);

                $built[] = $entity;
            } catch (\Throwable $e) {
                $this->logger->error('SyncGraphMessageBatch: build failed', [
                    'graphId'   => '' !== $graphId ? $graphId : '(unknown)',
                    'error'     => $e->getMessage(),
                    'exception' => $e,
                ]);
            }
        }

        $this->em->flush();

        if (count($built) === 0) {
            return;
        }

        // Exchange has no Gmailify equivalent, so every message in the batch is
        // owned by the account that fetched it.
        $ingested = [];

        foreach ($built as $entity) {
            $ingested[] = new IngestedMessage($entity, $account);
        }

        $result = $this->postIngest->run($account, $ingested);

        $this->harvestService->harvestMessages(
            $account->usr,
            $result->messages,
            $account->email,
        );

        $this->syncNotifier->publishAccountSynced($account);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * One extra $batch for the messages that have attachments, or embed an
     * image in their text — Graph does not inline attachment metadata on the
     * message resource. GraphMessageBuilder::wantsAttachments() says which.
     *
     * @param list<array<string,mixed>> $payloads
     * @return array<string, list<array<string,mixed>>>
     */
    private function fetchAttachments(Account $account, array $payloads): array
    {
        $withAttachments = [];

        foreach ($payloads as $payload) {
            if (false === GraphMessageBuilder::wantsAttachments($payload)) {
                continue;
            }

            $graphId = (string) ($payload['id'] ?? '');

            if ('' !== $graphId) {
                $withAttachments[] = $graphId;
            }
        }

        if (count($withAttachments) === 0) {
            return [];
        }

        try {
            $listed = $this->apiClient->batchListAttachments($account, $withAttachments);

            // Graph or the body said these carry attachments and the listing has
            // nothing at all for them: a sub-request failed. Stored as it is
            // the message shows no attachment and nothing says why, which is
            // how a rejected $select went unseen across a whole mailbox.
            $unlisted = array_values(array_diff($withAttachments, array_keys($listed)));

            if (count($unlisted) > 0) {
                $this->logger->warning('SyncGraphMessageBatch: attachment listing returned nothing', [
                    'accountId' => $account->id,
                    'count'     => count($unlisted),
                    'graphIds'  => $unlisted,
                ]);
            }

            return $listed;
        } catch (\Throwable $e) {
            $this->logger->error('SyncGraphMessageBatch: attachment listing failed', [
                'accountId' => $account->id,
                'error'     => $e->getMessage(),
                'exception' => $e,
            ]);

            return [];
        }
    }

    /**
     * @param list<string> $throttled
     */
    private function requeueThrottled(Account $account, array $throttled): void
    {
        if (count($throttled) === 0) {
            return;
        }

        $this->logger->info('SyncGraphMessageBatch: requeueing throttled sub-requests', [
            'accountId' => $account->id,
            'count'     => count($throttled),
        ]);

        // A retry goes back where the batch came from. Left to the routing
        // table it lands on the live queue, and while an account is importing
        // nearly every throttled batch is the import's.
        $stamps = [new DelayStamp(self::RETRY_DELAY_MS)];

        if (true === $account->needsGraphImport()) {
            $stamps[] = new TransportNamesStamp([GraphApiSyncer::IMPORT_QUEUE]);
        }

        $this->bus->dispatch(
            new SyncGraphMessageBatchMessage((int) $account->id, $throttled, $this->origin->current()),
            $stamps,
        );
    }
}

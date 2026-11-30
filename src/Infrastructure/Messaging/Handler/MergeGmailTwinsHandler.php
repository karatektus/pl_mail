<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Domain\Enum\Job\JobState;
use App\Infrastructure\Messaging\Message\MergeGmailTwinsMessage;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageGmailTwinRepository;
use App\Service\Gmail\GmailTwinMerger;
use App\Service\Job\JobProgress;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Merge, a page at a time, the mail a Gmail account and the account it collects
 * for both list. See GmailTwinMerger for which rows and which of them stays.
 *
 * The link is read again for every page, not trusted from the dispatch: the
 * job can wait on the queue and runs for minutes, and somebody who unlinked the
 * two in the meantime wants no more of them merged.
 *
 * Safe to run again: what is merged is no longer a pair, so a redelivery or a
 * second press of the button starts where this one stopped.
 */
#[AsMessageHandler]
final readonly class MergeGmailTwinsHandler
{
    private const int BATCH = 50;

    public function __construct(
        private JobProgress                $progress,
        private AccountRepository          $accounts,
        private MessageGmailTwinRepository $twins,
        private GmailTwinMerger            $merger,
        private EntityManagerInterface     $em,
        private LoggerInterface            $logger,
    ) {}

    public function __invoke(MergeGmailTwinsMessage $message): void
    {
        if (null === $this->progress->active($message->jobId)) {
            return;
        }

        try {
            $this->progress->begin($message->jobId, $this->twins->countTwins($message->carrierId, $message->accountId));

            $afterId = 0;
            $read    = 0;

            while (true) {
                $ids = $this->twins->findTwinIds($message->carrierId, $message->accountId, $afterId, self::BATCH);

                if ([] === $ids) {
                    break;
                }

                $account = $this->accounts->find($message->accountId);

                if (null === $account || $account->gmailCollectedBy?->id !== $message->carrierId) {
                    break;
                }

                foreach ($ids as $id) {
                    $afterId = $id;
                    $this->merger->merge($id, $account->gmailCollectedBy, $account);
                }

                $this->em->flush();
                $this->em->clear();

                $read += count($ids);
                $this->progress->advance($message->jobId, $read);
            }

            $this->progress->finish($message->jobId, JobState::Done);
        } catch (Throwable $e) {
            $this->logger->error('MergeGmailTwinsHandler: the merge failed', [
                'jobId'     => $message->jobId,
                'error'     => $e->getMessage(),
                'exception' => $e,
            ]);

            $this->progress->finish($message->jobId, JobState::Failed, $e->getMessage());
        }
    }
}

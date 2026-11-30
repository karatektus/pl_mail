<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Domain\Enum\Job\JobState;
use App\Infrastructure\Messaging\Message\ReturnGmailMailMessage;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageGmailTwinRepository;
use App\Service\Gmail\GmailMailReturner;
use App\Service\Job\JobProgress;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Give back, a page at a time, the mail Gmail filed under an account. See
 * GmailMailReturner.
 *
 * Reads the link again for every page, as MergeGmailTwinsHandler does: an
 * account linked to Gmail in the meantime is meant to have this mail.
 *
 * Safe to run again: what was given back is no longer carried.
 */
#[AsMessageHandler]
final readonly class ReturnGmailMailHandler
{
    private const int BATCH = 50;

    public function __construct(
        private JobProgress                $progress,
        private AccountRepository          $accounts,
        private MessageGmailTwinRepository $mail,
        private GmailMailReturner          $returner,
        private EntityManagerInterface     $em,
        private LoggerInterface            $logger,
    ) {}

    public function __invoke(ReturnGmailMailMessage $message): void
    {
        if (null === $this->progress->active($message->jobId)) {
            return;
        }

        try {
            $this->progress->begin($message->jobId, $this->mail->countFiledByGmail($message->accountId));

            $afterId = 0;
            $read    = 0;

            while (true) {
                $ids = $this->mail->findFiledByGmailIds($message->accountId, $afterId, self::BATCH);

                if ([] === $ids) {
                    break;
                }

                $account = $this->accounts->find($message->accountId);

                if (null === $account || null !== $account->gmailCollectedBy) {
                    break;
                }

                foreach ($ids as $id) {
                    $afterId = $id;
                    $this->returner->giveBack($id);
                }

                $this->em->flush();
                $this->em->clear();

                $read += count($ids);
                $this->progress->advance($message->jobId, $read);
            }

            $this->progress->finish($message->jobId, JobState::Done);
        } catch (Throwable $e) {
            $this->logger->error('ReturnGmailMailHandler: giving the mail back failed', [
                'jobId'     => $message->jobId,
                'error'     => $e->getMessage(),
                'exception' => $e,
            ]);

            $this->progress->finish($message->jobId, JobState::Failed, $e->getMessage());
        }
    }
}

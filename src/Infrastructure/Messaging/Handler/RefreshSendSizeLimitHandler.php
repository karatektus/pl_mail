<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Infrastructure\Messaging\Message\RefreshSendSizeLimitMessage;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Mail\SendSize\SendSizeLimit;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The worker's half of SendSizeLimit: one connection to the account's way
 * out, read and closed. An account deleted since it was queued is nothing to
 * ask about.
 */
#[AsMessageHandler]
final readonly class RefreshSendSizeLimitHandler
{
    public function __construct(
        private AccountRepository $accounts,
        private SendSizeLimit     $limits,
    ) {
    }

    public function __invoke(RefreshSendSizeLimitMessage $job): void
    {
        $account = $this->accounts->find($job->accountId);

        if (null === $account) {
            return;
        }

        $this->limits->refresh($account);
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Infrastructure\Messaging\Message\SeverGmailifyLinksMessage;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Gmail\GmailifyLinks;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Detaches one account's IMAP copies from the Gmail mailbox that carried them,
 * once the two are unlinked. See SeverGmailifyLinksMessage.
 *
 * The link is read again here, not trusted from the dispatch: a job waits on
 * the queue, and somebody who unlinked the two and straight away linked them
 * again meant the second. Severing then would take the links off a mailbox that
 * has asked to keep them.
 *
 * Safe to run twice: a detached copy has no carrier, so it is not among the
 * rows a second run finds, and a run cut short picks up where it stopped.
 */
#[AsMessageHandler]
final readonly class SeverGmailifyLinksHandler
{
    public function __construct(
        private AccountRepository $accounts,
        private GmailifyLinks     $links,
        private LoggerInterface   $logger,
    ) {
    }

    public function __invoke(SeverGmailifyLinksMessage $message): void
    {
        // Queued before the update that added the property: which account was
        // meant cannot be told, and unserializing leaves it unset.
        if (null === ($message->collectedId ?? null)) {
            return;
        }

        $account = $this->accounts->find($message->collectedId);

        if (null === $account || $account->gmailCollectedBy?->id === $message->accountId) {
            return;
        }

        $detached = $this->links->sever($message->accountId, $message->collectedId);

        $this->logger->info('Gmailify unlinked: the account\'s copies were detached', [
            'carrierId' => $message->accountId,
            'accountId' => $message->collectedId,
            'detached'  => $detached,
        ]);
    }
}

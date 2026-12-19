<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Infrastructure\Messaging\Message\SendPasswordResetMessage;
use App\Repository\User\User\UserRepository;
use App\Service\User\SignInLinkMailer;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the link a "Forgot password?" asked for (#97). Not retried: a failed
 * send is logged by SystemMailer, and the person can ask again.
 */
#[AsMessageHandler]
final readonly class SendPasswordResetHandler
{
    public function __construct(
        private UserRepository         $users,
        private SignInLinkMailer       $links,
    ) {
    }

    public function __invoke(SendPasswordResetMessage $message): void
    {
        $user = $this->users->find($message->userId);

        if (null === $user || true === $user->isDeleted() || null !== $user->deactivatedAt) {
            return;
        }

        $this->links->send($user);
    }
}

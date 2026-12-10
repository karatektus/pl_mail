<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendPasswordResetMessage;
use App\Service\User\SignInLinkMailer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Sends the link a "Forgot password?" asked for (#97). Not retried: a failed
 * send is logged by SystemMailer, and the person can ask again.
 */
#[AsMessageHandler]
final readonly class SendPasswordResetHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private SignInLinkMailer       $links,
    ) {
    }

    public function __invoke(SendPasswordResetMessage $message): void
    {
        $user = $this->em->find(User::class, $message->userId);

        if (null === $user || true === $user->isDeleted() || null !== $user->deactivatedAt) {
            return;
        }

        $this->links->send($user);
    }
}

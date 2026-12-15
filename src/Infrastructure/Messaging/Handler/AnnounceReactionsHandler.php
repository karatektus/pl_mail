<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Handler;

use App\Infrastructure\Messaging\Message\AnnounceReactionsMessage;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Mail\MailChangeRecorder;
use App\Service\Mail\Reaction\ConversationReactionResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Announces the messages that freshly ingested reactions react to (#1151) —
 * see ReactionStep for why.
 *
 * The target is found the way it is drawn, by ConversationReactionResolver
 * over the reaction's conversation; a reaction with no target there changes
 * nothing but itself, which its own ingest already announced.
 */
#[AsMessageHandler]
readonly class AnnounceReactionsHandler
{
    public function __construct(
        private MessageRepository            $messages,
        private ConversationReactionResolver $resolver,
        private MailChangeRecorder           $changes,
        private EntityManagerInterface       $em,
    ) {
    }

    public function __invoke(AnnounceReactionsMessage $msg): void
    {
        $announced = [];

        foreach ($this->messages->findByIds($msg->messageIds) as $reaction) {
            $thread = $reaction->thread;

            if (null === $thread) {
                continue;
            }

            $targetId = $this->resolver->of($thread->messages)->targetIdOf($reaction);

            if (null === $targetId || true === isset($announced[$targetId])) {
                continue;
            }

            foreach ($thread->messages as $target) {
                if ($targetId === $target->id) {
                    $this->changes->emailChanged((int) $target->account->id, (string) $target->id, created: false, thread: $thread);
                    $announced[$targetId] = true;
                }
            }
        }

        if ([] !== $announced) {
            $this->em->flush();
        }
    }
}

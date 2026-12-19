<?php

declare(strict_types=1);

namespace App\Service\Mail\PostIngest;

use App\Domain\DTO\Mail\PostIngestResult;
use App\Domain\Interface\PostIngestStepInterface;
use App\Entity\Mail\Message;
use App\Infrastructure\Messaging\Message\AnnounceReactionsMessage;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Notices reactions in a freshly ingested batch (#1151), so the messages they
 * react to are announced to JMAP clients.
 *
 * A reaction arriving changes another Email: its `reactions` grow. A client
 * that only heard about the reaction itself would hide it (it carries
 * `reactionTo`) and keep drawing the target without the new chip. The web
 * needs none of this — it reads the conversation when it draws it.
 *
 * Every reaction, old or new: unlike the steps that act on mail, this only
 * says that something changed, and an imported reaction changes its target
 * as much as a new one does. Nothing is queued for a batch without one, which
 * is nearly every batch; the emoji is already on the row, so asking costs no
 * query.
 */
final readonly class ReactionStep implements PostIngestStepInterface
{
    public function __construct(
        private MessageBusInterface $bus,
        private EnrichmentRouter    $router,
    ) {}

    public function afterCommit(PostIngestResult $result): void
    {
        $ids = array_values(array_map(
            static fn (Message $message): int => (int) $message->id,
            array_filter($result->messages, static fn (Message $message): bool => null !== $message->reaction && null !== $message->id),
        ));

        if ([] === $ids) {
            return;
        }

        $this->bus->dispatch(new AnnounceReactionsMessage($ids), $this->router->stampsFor($result));
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

/**
 * "These freshly ingested messages are reactions: tell the apps about the
 * messages they react to" (#1151). Dispatched by ReactionStep, handled by
 * AnnounceReactionsHandler.
 */
readonly class AnnounceReactionsMessage
{
    /**
     * @param list<int> $messageIds the reactions, not their targets
     */
    public function __construct(public array $messageIds)
    {
    }
}

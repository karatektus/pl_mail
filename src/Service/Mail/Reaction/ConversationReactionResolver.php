<?php

declare(strict_types=1);

namespace App\Service\Mail\Reaction;

use App\Domain\DTO\Mail\Reaction\ConversationReactions;
use App\Domain\DTO\Mail\Reaction\ReactionChip;
use App\Domain\Helper\MessageIdHelper;
use App\Domain\Helper\OwnAddressHelper;
use App\Entity\Mail\Message;

/**
 * Pairs the reactions of a conversation with the messages they react to
 * (#1151), for every place that draws one: the conversation view, and
 * Email/get for the apps.
 *
 * A reaction belongs to the message its In-Reply-To names, looked for in the
 * same conversation and nowhere else. That is Google's rule — Gmail shows the
 * emoji "near the message specified by the In-Reply-To header" and, when that
 * message is not in the thread, shows the reaction as a regular email — and
 * it is the cheap one: the conversation is already loaded to be drawn, so
 * this is a pass over it, with no query. Threading puts a reply into the
 * conversation of what it answers, so the target is there unless it was
 * deleted, or never synced.
 *
 * Not stored. A column naming the target would be a second copy of a fact
 * the headers already hold, and it would go stale exactly when it mattered:
 * a target that arrives after its reaction (an import walks folders in an
 * order of its own), or one deleted since.
 *
 * Who reacted is counted by person, not by mail. Two copies of the same
 * reaction — Gmailify fetches mail for a sibling account, an IMAP account
 * keeps a message in two folders — are one reaction, and so is a person
 * sending the same emoji twice.
 */
final class ConversationReactionResolver
{
    /** @param iterable<Message> $messages one conversation, or the part of it on screen */
    public function of(iterable $messages): ConversationReactions
    {
        $targets   = [];
        $reactions = [];

        foreach ($messages as $message) {
            if (null === $message->id) {
                continue;
            }

            if (null !== $message->reaction) {
                $reactions[] = $message;

                continue;
            }

            // A reaction is never itself reacted to here: Gmail offers no way
            // to, and a chip under a chip has nowhere to be drawn.
            $messageId = MessageIdHelper::normalise((string) $message->messageId);

            if ('' !== $messageId) {
                $targets[$messageId] ??= $message;
            }
        }

        // In the order they came, so the chips are in the order their emoji
        // were first used and the names in the order people reacted.
        usort($reactions, static fn (Message $a, Message $b): int => self::momentOf($a) <=> self::momentOf($b));

        $targetOf = [];
        $people   = [];
        $mine     = [];
        $own      = [];
        $order    = [];

        foreach ($reactions as $reaction) {
            $parent = MessageIdHelper::normaliseList($reaction->inReplyTo)[0] ?? null;
            $target = null === $parent ? null : ($targets[$parent] ?? null);

            if (null === $target) {
                continue;
            }

            $targetId = (int) $target->id;
            $targetOf[(int) $reaction->id] = $targetId;

            // Drawn elsewhere, but not counted: a reaction of the user's that
            // was cancelled or could not be sent never reached anybody, and a
            // chip would say it had.
            if (true === $reaction->cancelled || (null !== $reaction->sendFailedAt && null === $reaction->sentAt)) {
                continue;
            }

            $emoji = (string) $reaction->reaction;
            $order[$targetId][$emoji] = true;

            if (true === OwnAddressHelper::sentByAccount($reaction)) {
                $mine[$targetId][$emoji] = true;
                $own[$targetId][MessageIdHelper::normalise((string) $reaction->messageId) ?: 'row:' . $reaction->id] = true;

                continue;
            }

            $person = strtolower((string) $reaction->fromAddress);
            $people[$targetId][$emoji][$person] ??= (string) ($reaction->fromName ?: $reaction->fromAddress);
        }

        $chips = [];

        foreach ($order as $targetId => $emojis) {
            foreach (array_keys($emojis) as $emoji) {
                $chips[$targetId][] = new ReactionChip(
                    emoji:  (string) $emoji,
                    people: array_values($people[$targetId][$emoji] ?? []),
                    mine:   true === ($mine[$targetId][$emoji] ?? false),
                );
            }
        }

        return new ConversationReactions(
            targetOf: $targetOf,
            chips:    $chips,
            ownCount: array_map('count', $own),
        );
    }

    /**
     * When a reaction happened: when it arrived, or when the user sent it, or
     * — for one of theirs still on its way out — now, which sorts it last.
     */
    private static function momentOf(Message $message): \DateTimeImmutable
    {
        return $message->receivedAt ?? $message->sentAt ?? new \DateTimeImmutable();
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Message;

/**
 * Which messages of a conversation are shown, and which are folded away (#896).
 *
 * A long conversation was a long scroll of collapsed rows before the newest
 * message. Its middle now folds into one card that names the people in it.
 *
 * Always shown:
 * - the first message, which says what the conversation is about;
 * - the last two, the newest and the one it answers;
 * - every unread message, which the view opens anyway (expanded when unread);
 * - every draft, which is the way back into the editor.
 *
 * The rest are hidden, and each run of MIN_RUN or more of them in a row
 * becomes one fold. A lone hidden message stays a row: a fold of one is as tall
 * as the row it replaces. Conversations shorter than MIN_MESSAGES never fold.
 *
 * The same rules are in the Android and iOS apps; change them together.
 */
final class ConversationFold
{
    public const int MIN_MESSAGES = 5;

    public const int MIN_RUN = 2;

    /**
     * The conversation as it is drawn: each entry either one message, or a
     * fold holding the messages it hides, in conversation order.
     *
     * @param iterable<Message> $messages in conversation order
     *
     * @return list<array{fold: false, message: Message}|array{fold: true, messages: non-empty-list<Message>}>
     */
    public static function segments(iterable $messages): array
    {
        $messages = is_array($messages) ? array_values($messages) : iterator_to_array($messages, false);
        $count    = count($messages);

        if ($count < self::MIN_MESSAGES) {
            return array_map(static fn (Message $message): array => ['fold' => false, 'message' => $message], $messages);
        }

        $segments = [];
        $run      = [];

        foreach ($messages as $index => $message) {
            if (true === self::alwaysShown($message, $index, $count)) {
                self::flush($segments, $run);
                $segments[] = ['fold' => false, 'message' => $message];

                continue;
            }

            $run[] = $message;
        }

        self::flush($segments, $run);

        return $segments;
    }

    private static function alwaysShown(Message $message, int $index, int $count): bool
    {
        return 0 === $index
            || $index >= $count - 2
            || null === $message->seenAt
            || true === $message->isDraft();
    }

    /**
     * @param list<array{fold: false, message: Message}|array{fold: true, messages: non-empty-list<Message>}> $segments
     * @param list<Message>                                                                                     $run
     */
    private static function flush(array &$segments, array &$run): void
    {
        if (count($run) >= self::MIN_RUN) {
            $segments[] = ['fold' => true, 'messages' => $run];
        } else {
            foreach ($run as $message) {
                $segments[] = ['fold' => false, 'message' => $message];
            }
        }

        $run = [];
    }
}

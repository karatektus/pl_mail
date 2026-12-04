<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Mail\Message;
use App\Service\Mail\ConversationFold;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * #896: which messages of a long conversation fold away. The Android and iOS
 * apps carry the same rules; a case changed here changes there.
 */
final class ConversationFoldTest extends TestCase
{
    public function testAShortConversationNeverFolds(): void
    {
        self::assertSame('m m m m', $this->shape(4));
    }

    public function testTheMiddleOfALongOneFolds(): void
    {
        // The first, then 8 folded, then the last two.
        self::assertSame('m [8] m m', $this->shape(11));
    }

    public function testFiveIsTheShortestThatFolds(): void
    {
        self::assertSame('m [2] m m', $this->shape(5));
    }

    public function testAnUnreadMessageInTheMiddleStaysOutOfTheFold(): void
    {
        self::assertSame('m [3] m [3] m m', $this->shape(10, unread: [4]));
    }

    public function testADraftInTheMiddleStaysOutOfTheFold(): void
    {
        self::assertSame('m [3] m [3] m m', $this->shape(10, drafts: [4]));
    }

    /** A fold of one message is as tall as the row it would replace. */
    public function testALoneHiddenMessageIsNotFolded(): void
    {
        self::assertSame('m m m [4] m m', $this->shape(9, unread: [2]));
    }

    public function testFoldedMessagesKeepTheirOrder(): void
    {
        $messages = $this->messages(6, []);
        $segments = ConversationFold::segments($messages);

        self::assertTrue($segments[1]['fold']);
        self::assertSame([$messages[1], $messages[2], $messages[3]], $segments[1]['messages']);
    }

    /**
     * The conversation drawn as text: `m` for a shown message, `[n]` for a
     * fold of n.
     *
     * @param list<int> $unread indexes of unread messages
     * @param list<int> $drafts indexes of drafts
     */
    private function shape(int $count, array $unread = [], array $drafts = []): string
    {
        $parts = [];

        foreach (ConversationFold::segments($this->messages($count, $unread, $drafts)) as $segment) {
            $parts[] = true === $segment['fold'] ? '[' . count($segment['messages']) . ']' : 'm';
        }

        return implode(' ', $parts);
    }

    /**
     * @param list<int> $unread
     * @param list<int> $drafts
     *
     * @return list<Message>
     */
    private function messages(int $count, array $unread, array $drafts = []): array
    {
        $messages = [];

        for ($i = 0; $i < $count; ++$i) {
            $message = new Message();
            $message->seenAt = true === in_array($i, $unread, true) ? null : new DateTimeImmutable('2026-11-01');

            if (true === in_array($i, $drafts, true)) {
                $message->addFlag(MessageFlag::DRAFT);
            }

            $messages[] = $message;
        }

        return $messages;
    }
}

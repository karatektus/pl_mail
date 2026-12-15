<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Messaging\Message;

use App\Infrastructure\Messaging\Message\ApplyImapFlagsMessage;
use PHPUnit\Framework\TestCase;

/**
 * Jobs wait on the transport across an upgrade, serialised in the shape the
 * release that queued them knew. Those queued before #434 still name their
 * copies, as [message id, folder id, UID], when they are read back.
 */
final class ApplyImapFlagsMessageTest extends TestCase
{
    public function testAJobSurvivesTheTransport(): void
    {
        $job = unserialize(serialize(new ApplyImapFlagsMessage('move', [[1, 10, 41]], 'Archive')));

        self::assertInstanceOf(ApplyImapFlagsMessage::class, $job);
        self::assertSame('move', $job->action);
        self::assertSame([[1, 10, 41]], $job->copies);
        self::assertSame('Archive', $job->destinationPath);
    }

    /** A move queued before #434: one copy per message, its UID beside it. */
    public function testAMoveQueuedBeforeTheCopiesListNamesItsCopies(): void
    {
        $job = $this->queuedBefore([
            'messageIds'      => [1 => 10, 2 => 10],
            'action'          => 'trash',
            'destinationPath' => null,
            'sourceUids'      => [1 => 41, 2 => 42],
            'copies'          => [],
        ]);

        self::assertSame('trash', $job->action);
        self::assertSame([[1, 10, 41], [2, 10, 42]], $job->copies);
        self::assertSame([10 => [[1, 41], [2, 42]]], $job->addressesByMailbox());
    }

    /** A flag change already carried its copies, and keeps them. */
    public function testAFlagChangeQueuedBeforeKeepsTheCopiesItCarried(): void
    {
        $job = $this->queuedBefore([
            'messageIds'      => [1 => 10],
            'action'          => 'seen',
            'destinationPath' => null,
            'sourceUids'      => [1 => 41],
            'copies'          => [[1, 10, 41], [1, 11, 905]],
        ]);

        self::assertSame([[1, 10, 41], [1, 11, 905]], $job->copies);
    }

    /** Older still: no UID travelled, so nothing says where the copy was. */
    public function testACopyQueuedWithoutItsUidIsLeftOut(): void
    {
        $job = $this->queuedBefore(['messageIds' => [1 => 10], 'action' => 'seen', 'destinationPath' => null]);

        self::assertSame([], $job->copies);
    }

    /**
     * The bytes PHP wrote for the class as it was: the same name, with the
     * properties that release had.
     *
     * @param array<string, mixed> $properties
     */
    private function queuedBefore(array $properties): ApplyImapFlagsMessage
    {
        $body = '';

        foreach ($properties as $name => $value) {
            $body .= serialize($name) . serialize($value);
        }

        $class = ApplyImapFlagsMessage::class;
        $job   = unserialize(sprintf('O:%d:"%s":%d:{%s}', strlen($class), $class, count($properties), $body));

        self::assertInstanceOf(ApplyImapFlagsMessage::class, $job);

        return $job;
    }
}

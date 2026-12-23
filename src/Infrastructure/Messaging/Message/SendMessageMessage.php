<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

use DateTimeImmutable;
use ReflectionProperty;

/**
 * One queued send of one message, for one particular release time.
 *
 * `sendAt` is the row's submission_send_at as it stood when this envelope was
 * dispatched, and the claim only succeeds while the row still says the same.
 * That is what makes an envelope belong to ONE schedule: cancel a hold and set
 * a new one and the old DelayStamp envelope is still sitting in the queue —
 * it used to come due at the old time, find `cancelled` lowered again by the
 * reschedule, and send the mail hours early. Now it finds a different
 * submission_send_at and does nothing. Null is a real value here (a web
 * composer send has no submission time), not "unknown".
 */
readonly class SendMessageMessage
{
    public function __construct(
        public int                $messageId,
        public ?DateTimeImmutable $sendAt = null,
        public ?int               $archiveThreadId = null,
        public ?int               $archiveUpToId = null,
    ) {
    }

    /**
     * The conversation to archive once this send has gone, or null.
     *
     * In the envelope rather than on the row: it is an instruction about this
     * one send, so an Undo, which drops the envelope, drops it with it, and a
     * draft sent again later does not inherit it. Read through here because an
     * envelope serialised before the property existed leaves it uninitialised,
     * like `sendAt`; such a send archives nothing.
     */
    public function threadToArchive(): ?int
    {
        if (false === new ReflectionProperty(self::class, 'archiveThreadId')->isInitialized($this)) {
            return null;
        }

        return $this->archiveThreadId;
    }

    /**
     * The newest message of that conversation when Send was pressed. One that
     * arrived since has not been answered, and stays in the Inbox.
     */
    public function archivesUpTo(): ?int
    {
        if (false === new ReflectionProperty(self::class, 'archiveUpToId')->isInitialized($this)) {
            return null;
        }

        return $this->archiveUpToId;
    }

    /**
     * Whether this envelope names the schedule it belongs to.
     *
     * False only for envelopes serialised before `sendAt` existed: unserialize
     * does not run the constructor, so the property is left uninitialised
     * rather than null. Those are handled as they always were, without the
     * check, instead of failing on the first read of the property.
     */
    public function pinsSendAt(): bool
    {
        return new ReflectionProperty(self::class, 'sendAt')->isInitialized($this);
    }
}

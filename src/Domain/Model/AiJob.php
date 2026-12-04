<?php

declare(strict_types=1);

namespace App\Domain\Model;

use DateTimeImmutable;

/**
 * One request to a model from an app (#946), as `AiJob/get` reports it.
 *
 * Kept in a cache pool rather than a table: a job lives as long as somebody is
 * waiting for it, its answer is stored where the web stores it (a summary in
 * thread_summary, a translation in message_translation), and what is left —
 * the text so far, a status — is not worth a migration or a row per press.
 * AiJobStore gives the lifetime.
 */
final class AiJob
{
    public const string WAITING    = 'waiting';
    public const string GENERATING = 'generating';
    public const string DONE       = 'done';
    public const string FAILED     = 'failed';

    /**
     * @param array<string, mixed>      $input  as the feature prepared it
     * @param array<string, mixed>|null $result the feature's answer once done
     */
    public function __construct(
        public readonly string            $id,
        public readonly int               $userId,
        public readonly int               $accountId,
        public readonly string            $feature,
        public readonly array             $input,
        public readonly DateTimeImmutable $created,
        public string                     $status = self::WAITING,
        public string                     $text = '',
        public ?array                     $result = null,
        public ?string                    $error = null,
        /** Handed to a worker: the answer is looked for in the feature's store. */
        public bool                       $background = false,
    ) {
    }

    public function isFinished(): bool
    {
        return self::DONE === $this->status || self::FAILED === $this->status;
    }

    /** @param array<string, mixed> $result */
    public function finish(array $result): void
    {
        $this->status = self::DONE;
        $this->result = $result;
        $this->error  = null;

        // The finished text is what the feature stored, tidied; the tokens
        // were raw. A client that shows `text` while waiting then shows the
        // result's own text, and the two never disagree at the end.
        if (true === is_string($result['text'] ?? null)) {
            $this->text = $result['text'];
        }
    }

    public function fail(string $kind): void
    {
        $this->status = self::FAILED;
        $this->error  = $kind;
    }
}

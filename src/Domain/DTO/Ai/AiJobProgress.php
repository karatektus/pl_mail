<?php

declare(strict_types=1);

namespace App\Domain\DTO\Ai;

/**
 * What a running AI job tells whoever is polling it, and how it learns it has
 * been stopped.
 *
 * Closures rather than the store itself, so a feature cannot write anything
 * but these two facts and the job's bookkeeping stays AiJobRunner's.
 */
final readonly class AiJobProgress
{
    /**
     * @param \Closure(string): void $state   `waiting` (the model is loading
     *                                        or reading) or `generating`
     * @param \Closure(string): void $token   one more piece of the answer
     * @param \Closure(): bool       $stopped whether `AiJob/set` destroyed it
     */
    public function __construct(
        private \Closure $state,
        private \Closure $token,
        private \Closure $stopped,
    ) {
    }

    public static function silent(): self
    {
        return new self(static function (string $state): void {}, static function (string $token): void {}, static fn (): bool => false);
    }

    public function state(string $state): void
    {
        ($this->state)($state);
    }

    public function token(string $token): void
    {
        ($this->token)($token);
    }

    public function isStopped(): bool
    {
        return ($this->stopped)();
    }

    /**
     * Drain a model stream into this progress, returning its result, or null
     * when it was stopped part-way. Empty tokens are the clients' heartbeats
     * and are not text.
     *
     * Returning early frees the generator, which is what drops the upstream
     * call — see AiAssistant::recorded().
     *
     * @template R
     *
     * @param \Generator<int, string, void, R> $tokens
     *
     * @return R|null
     */
    public function drain(\Generator $tokens, bool $warm): mixed
    {
        $this->state(true === $warm ? 'generating' : 'waiting');

        $generating = $warm;

        foreach ($tokens as $token) {
            if (true === $this->isStopped()) {
                return null;
            }

            if ('' === $token) {
                continue;
            }

            if (false === $generating) {
                $generating = true;
                $this->state('generating');
            }

            $this->token($token);
        }

        return $tokens->getReturn();
    }
}

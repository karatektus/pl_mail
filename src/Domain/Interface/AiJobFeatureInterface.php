<?php

declare(strict_types=1);

namespace App\Domain\Interface;

use App\Domain\DTO\Ai\AiJobProgress;
use App\Domain\Exception\AiJobFailure;
use App\Domain\Exception\AiJobRefused;
use App\Entity\Mail\Account;
use App\Entity\User\User;

/**
 * One thing a person can ask a model for from an app (#946): writing help,
 * a summary, a translation — and whatever comes next.
 *
 * The axis that varies, so the JMAP surface does not. `AiJob/set` names a
 * feature and hands it an `input` object; this decides what that object may
 * hold, whether the answer is already stored, and how to get one. Adding a
 * feature ("compose from notes", say) is a class implementing this and a key
 * in the Session's `urn:plmail:params:jmap:ai` capability — no new method, no
 * new object, nothing for a client to learn but the feature's own input and
 * result. See AiJobFeatureRegistry.
 *
 * Every implementation calls the same service its web endpoint calls, so the
 * per-person switch, the prompt and the store are the web's and cannot drift.
 */
interface AiJobFeatureInterface
{
    /** The key in the capability and in `AiJob.feature`, camelCase. */
    public function name(): string;

    /**
     * What a client needs to offer this feature to this person, or null when
     * it is switched off for them (by the installation or by themselves).
     * An empty array means "on, and nothing more to say".
     *
     * @return array<string, mixed>|null
     */
    public function capability(User $user): ?array;

    /**
     * The client's `input`, checked and reduced to scalars a job can carry:
     * the ids it names belong to this person and this account, and the work
     * makes sense. Throws before anything is queued, so a refusal is a
     * SetError on the create rather than a job that fails later.
     *
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     *
     * @throws AiJobRefused
     */
    public function prepare(User $user, Account $account, array $input): array;

    /**
     * The answer already stored for this input, if any. A result carrying
     * `fresh: false` is shown as out of date and does not stop a new run.
     *
     * @param array<string, mixed> $input as prepare() returned it
     *
     * @return array<string, mixed>|null
     */
    public function stored(User $user, array $input): ?array;

    /**
     * Ask the model. Returns the result, or null when the work has been handed
     * to a worker instead — the answer then appears in stored(), which the job
     * reads on every poll.
     *
     * @param array<string, mixed> $input as prepare() returned it
     *
     * @return array<string, mixed>|null
     *
     * @throws AiJobFailure
     */
    public function run(User $user, array $input, AiJobProgress $progress): ?array;
}

<?php

declare(strict_types=1);

namespace App\Service\Ai\Job;

use App\Domain\Exception\AiJobRefused;
use App\Domain\Model\AiJob;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use DateTimeImmutable;

/**
 * Starting, reading and stopping AI jobs (#946): what `AiJob/set` and
 * `AiJob/get` do, kept out of the methods so the rules are in one place.
 */
final readonly class AiJobs
{
    /**
     * How long a job handed to a worker may take before the poll gives up on
     * it. A full summary is allowed fifteen minutes upstream; the queue can
     * add a few.
     */
    private const int BACKGROUND_PATIENCE_SECONDS = 1200;

    public function __construct(
        private AiJobFeatureRegistry $features,
        private AiJobStore           $store,
        private AiJobRunner          $runner,
    ) {
    }

    /**
     * A new job, or the stored answer as a finished one.
     *
     * A stored answer that is up to date is the answer: the model is not
     * asked again for what it has already written. With `onlyStored` the
     * model is never asked — an app opening a conversation asks this to show
     * a summary that is already there — and a job with nothing stored fails
     * with `notStored` and is not kept.
     *
     * @param array<string, mixed> $input
     *
     * @throws AiJobRefused
     */
    public function start(User $user, Account $account, string $name, array $input, bool $onlyStored = false): AiJob
    {
        $feature = $this->features->get($name);

        if (null === $feature) {
            throw AiJobRefused::invalid(sprintf('No AI feature "%s".', $name), 'unknownFeature', ['feature']);
        }

        if (null === $feature->capability($user)) {
            throw new AiJobRefused('forbidden', sprintf('"%s" is switched off for this user.', $name));
        }

        $prepared = $feature->prepare($user, $account, $input);
        $job      = new AiJob(AiJobStore::newId(), (int) $user->id, (int) $account->id, $name, $prepared, new DateTimeImmutable());
        $stored   = $feature->stored($user, $prepared);

        if (null !== $stored && (true === $onlyStored || false !== ($stored['fresh'] ?? true))) {
            $job->finish($stored);
            $this->store->save($job);

            return $job;
        }

        if (true === $onlyStored) {
            $job->fail('notStored');

            return $job;
        }

        $this->store->save($job);
        $this->runner->schedule($job);

        return $job;
    }

    public function find(User $user, string $id): ?AiJob
    {
        $job = $this->store->find((int) $user->id, $id);

        if (null === $job || true === $job->isFinished() || false === $job->background) {
            return $job;
        }

        // Handed to a worker: its answer turns up in the feature's store.
        $feature = $this->features->get($job->feature);
        $stored  = $feature?->stored($user, $job->input);

        if (null !== $stored && false !== ($stored['fresh'] ?? true)) {
            $job->finish($stored);
            $this->store->save($job);
        } elseif (time() - $job->created->getTimestamp() > self::BACKGROUND_PATIENCE_SECONDS) {
            $job->fail('timeout');
            $this->store->save($job);
        }

        return $job;
    }

    /** Stopped: the model call is dropped at the runner's next look, nothing is stored. */
    public function stop(User $user, string $id): bool
    {
        return null !== $this->store->find((int) $user->id, $id) && $this->store->delete((int) $user->id, $id);
    }
}

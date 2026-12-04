<?php

declare(strict_types=1);

namespace App\Service\Ai\Job;

use App\Domain\DTO\Ai\AiJobProgress;
use App\Domain\Exception\AiJobFailure;
use App\Domain\Helper\RequestTimeLimit;
use App\Domain\Model\AiJob;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Runs the AI jobs a request started, after its response has gone (#946).
 *
 * WHY AFTER THE RESPONSE, AND NOT IN IT OR ON A QUEUE
 * ───────────────────────────────────────────────────
 * In the response is what the web does, as a stream, and what the web learned
 * is that a held-open connection is lost to things the application cannot
 * see: a proxy's read timeout, a network, a phone locking its screen. A full
 * summary had to become a worker job for exactly that. A phone is worse at
 * holding a connection than a browser, so an app never holds one: it starts a
 * job and polls.
 *
 * A queue would be the other answer, and the only one free is `maintenance`,
 * where somebody waiting for a reply draft would sit behind a backfill. So
 * the work runs here, on kernel.terminate, which FrankenPHP's worker runner
 * fires once the response has been sent — the same thread a web stream would
 * have held for the same time, without the connection. The exception is the
 * full summary, which its feature hands to the worker the web uses.
 *
 * The text so far is written back at most every PROGRESS_SECONDS, so a poll
 * sees the answer grow without a cache write per token.
 */
final class AiJobRunner implements EventSubscriberInterface, ResetInterface
{
    /** How often the text so far is saved, and a Stop looked for. */
    private const float PROGRESS_SECONDS = 1.0;

    /** Above the longest model call a feature allows (a translation's 900s). */
    private const int TIME_LIMIT_SECONDS = 960;

    /** @var list<AiJob> */
    private array $pending = [];

    public function __construct(
        private readonly AiJobStore           $store,
        private readonly AiJobFeatureRegistry $features,
        private readonly UserRepository       $users,
        private readonly LoggerInterface      $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [TerminateEvent::class => 'onTerminate'];
    }

    public function schedule(AiJob $job): void
    {
        $this->pending[] = $job;
    }

    public function onTerminate(TerminateEvent $event): void
    {
        $this->runPending();
    }

    /** Public for the tests, which have no terminate to wait for. */
    public function runPending(): void
    {
        $jobs          = $this->pending;
        $this->pending = [];

        foreach ($jobs as $job) {
            $this->run($job);
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    private function run(AiJob $job): void
    {
        $feature = $this->features->get($job->feature);
        $user    = $this->users->find($job->userId);

        // Stopped before it started: a destroy in the same request, or a poll
        // between the response and here.
        if (null === $feature || false === $user instanceof User || false === $this->store->exists($job->userId, $job->id)) {
            return;
        }

        RequestTimeLimit::hold(self::TIME_LIMIT_SECONDS);

        $lastSave  = microtime(true);
        $lastCheck = $lastSave;
        // Stops are looked for at most every PROGRESS_SECONDS, from the first
        // token on; a job that has not got that far is caught above.
        $stopped   = false;

        $progress = new AiJobProgress(
            function (string $state) use ($job): void {
                $job->status = $state;
                $this->saveIfAlive($job);
            },
            function (string $token) use ($job, &$lastSave): void {
                $job->text .= $token;

                if (microtime(true) - $lastSave >= self::PROGRESS_SECONDS) {
                    $lastSave = microtime(true);
                    $this->saveIfAlive($job);
                }
            },
            function () use ($job, &$lastCheck, &$stopped): bool {
                if (true === $stopped || microtime(true) - $lastCheck < self::PROGRESS_SECONDS) {
                    return $stopped;
                }

                $lastCheck = microtime(true);
                $stopped   = false === $this->store->exists($job->userId, $job->id);

                return $stopped;
            },
        );

        try {
            $result = $feature->run($user, $job->input, $progress);
        } catch (AiJobFailure $failure) {
            $job->fail($failure->kind);
            $this->saveIfAlive($job);

            return;
        } catch (\Throwable $exception) {
            $this->logger->error('AiJobRunner: a job failed', [
                'feature'   => $job->feature,
                'exception' => $exception,
            ]);

            $job->fail('unexpected');
            $this->saveIfAlive($job);

            return;
        } finally {
            RequestTimeLimit::release();
        }

        if (true === $progress->isStopped()) {
            return;
        }

        if (null === $result) {
            $job->background = true;
        } else {
            $job->finish($result);
        }

        $this->saveIfAlive($job);
    }

    /** A destroyed job stays destroyed: nothing written after a Stop brings it back. */
    private function saveIfAlive(AiJob $job): void
    {
        if (true === $this->store->exists($job->userId, $job->id)) {
            $this->store->save($job);
        }
    }
}

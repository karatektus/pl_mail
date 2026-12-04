<?php

declare(strict_types=1);

namespace App\Service\Ai\Job;

use App\Domain\DTO\Ai\AiJobProgress;
use App\Domain\Exception\AiJobFailure;
use App\Domain\Exception\AiJobRefused;
use App\Domain\Interface\AiJobFeatureInterface;
use App\Entity\Mail\Account;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SummariseThreadMessage;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Service\Ai\OllamaClient;
use App\Service\Ai\ThreadSummariser;
use App\Service\Ai\ThreadSummaryStore;
use App\Service\Ai\ThreadTranscript;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "What is this conversation about?", from an app (#946):
 * ThreadSummaryController's work, and its store.
 *
 * Input: `threadId` (a Thread in the job's account) and `full`. An ordinary
 * summary reads the recent part of a long conversation and is written here; a
 * full one reads all of it and goes to the worker the web sends it to, and the
 * job finds it in the store when it is there.
 *
 * Result: `{ text, fresh, partial, full }` — `fresh: false` when the
 * conversation has moved on since, `partial` when the model was shown only
 * part of it.
 */
#[AutoconfigureTag('app.ai_job_feature')]
final readonly class SummaryJobFeature implements AiJobFeatureInterface
{
    public function __construct(
        private ThreadSummariser        $summariser,
        private ThreadTranscript        $transcript,
        private ThreadSummaryStore      $store,
        private MessageThreadRepository $threads,
        private MessageBusInterface     $bus,
    ) {
    }

    public function name(): string
    {
        return 'summary';
    }

    public function capability(User $user): ?array
    {
        if (false === $this->summariser->isAvailableFor($user)) {
            return null;
        }

        return ['minMessages' => ThreadSummariser::MIN_MESSAGES];
    }

    public function prepare(User $user, Account $account, array $input): array
    {
        $id = $input['threadId'] ?? null;

        if (false === is_string($id) || false === ctype_digit($id)) {
            throw AiJobRefused::invalid('"threadId" must be a Thread id.', 'invalid', ['input/threadId']);
        }

        $full = $input['full'] ?? false;

        if (false === is_bool($full)) {
            throw AiJobRefused::invalid('"full" must be a boolean.', 'invalid', ['input/full']);
        }

        $thread = $this->threads->find((int) $id);

        if (false === $thread instanceof MessageThread || $thread->account !== $account) {
            throw AiJobRefused::notFound(sprintf('No Thread "%s" in this account.', $id));
        }

        if (false === ThreadSummariser::hasEnoughToSummarise($thread)) {
            throw AiJobRefused::invalid('This conversation is too short to summarise.', 'tooShort', ['input/threadId']);
        }

        return ['threadId' => (int) $thread->id, 'full' => $full];
    }

    public function stored(User $user, array $input): ?array
    {
        $thread = $this->threads->find((int) $input['threadId']);

        if (false === $thread instanceof MessageThread) {
            return null;
        }

        $transcript = $this->transcript->forThread($thread);
        $summary    = $this->store->forThread(
            (int) $thread->id,
            $this->summariser->model(),
            $this->summariser->promptFingerprint(),
            ThreadTranscript::hash($transcript),
            ThreadTranscript::isPartial($transcript),
        );

        if (null === $summary) {
            return null;
        }

        // Asked for the whole conversation, a summary of part of it is not
        // the answer, however fresh.
        if (true === $input['full'] && true === $summary->isPartial) {
            return null;
        }

        return [
            'text'    => $summary->text,
            'fresh'   => $summary->isFresh,
            'partial' => $summary->isPartial,
            'full'    => false === $summary->isPartial && true === ThreadTranscript::isPartial($transcript),
        ];
    }

    public function run(User $user, array $input, AiJobProgress $progress): ?array
    {
        $thread = $this->threads->find((int) $input['threadId']);

        if (false === $thread instanceof MessageThread) {
            throw new AiJobFailure('no_answer');
        }

        if (true === $input['full']) {
            // SummariseThreadHandler stores it, and the job reads it from
            // stored() on the next poll.
            $this->bus->dispatch(new SummariseThreadMessage((int) $thread->id, (int) $user->id));

            return null;
        }

        $transcript = $this->transcript->forThread($thread);
        $tokens     = $this->summariser->stream($user, $thread, $transcript);

        if (null === $tokens) {
            throw new AiJobFailure('no_answer');
        }

        $result = $progress->drain($tokens, $this->summariser->isModelWarm());

        if (null === $result) {
            return null;
        }

        if (false === $result->succeeded || null === $result->content) {
            throw new AiJobFailure($result->errorKind ?? OllamaClient::ERROR_UNEXPECTED);
        }

        $this->store->save(
            (int) $thread->id,
            $result->content,
            ThreadTranscript::hash($transcript),
            $this->summariser->model(),
            $this->summariser->promptFingerprint(),
        );

        return [
            'text'    => $result->content,
            'fresh'   => true,
            'partial' => ThreadTranscript::isPartial($transcript),
            'full'    => false,
        ];
    }
}

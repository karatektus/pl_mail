<?php

declare(strict_types=1);

namespace App\Service\Ai\Job;

use App\Domain\DTO\Ai\AiJobProgress;
use App\Domain\Enum\Ai\WritingTask;
use App\Domain\Exception\AiJobFailure;
use App\Domain\Exception\AiJobRefused;
use App\Domain\Interface\AiJobFeatureInterface;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Message\MessageRepository;
use App\Service\Ai\OllamaClient;
use App\Service\Ai\ReplyContextReader;
use App\Service\Ai\WritingAssistant;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * "Help me write this", from an app (#946): ComposeAssistController's work.
 *
 * Input: `task` (one of the capability's `tasks`), `draft`, `subject`,
 * `inReplyToEmailId` (an Email in the job's account) and `systemPrompt`. The
 * last keeps the web's distinction: absent leaves the writer's stored note in
 * force, an empty string sets it aside for this attempt. The conversation is
 * read from the server, never taken from the client, and only as deep as the
 * writer's own Settings → AI says — ComposeAssistController::context() gives
 * the reasons.
 *
 * Result: `{ text }`, tidied, for the composer to insert. Nothing is stored:
 * the draft is the composer's business.
 */
#[AutoconfigureTag('app.ai_job_feature')]
final readonly class WritingJobFeature implements AiJobFeatureInterface
{
    public function __construct(
        private WritingAssistant   $assistant,
        private MessageRepository  $messages,
        private ReplyContextReader $replyContext,
    ) {
    }

    public function name(): string
    {
        return 'writing';
    }

    public function capability(User $user): ?array
    {
        if (false === $this->assistant->isAvailableFor($user)) {
            return null;
        }

        return [
            'tasks'        => array_map(static fn (WritingTask $task): string => $task->value, WritingTask::cases()),
            // The web prefills its note box with this; edits there last as
            // long as the composer and are sent as `systemPrompt`.
            'systemPrompt' => $user->aiPreferences->systemPrompt,
            // Whether the conversation is read at all, so an app can say so.
            'readsReply'   => $user->aiPreferences->replyContext->readsMail(),
        ];
    }

    public function prepare(User $user, Account $account, array $input): array
    {
        $task = WritingTask::tryFrom(is_string($input['task'] ?? null) ? $input['task'] : '');

        if (null === $task) {
            throw AiJobRefused::invalid('"task" must be one of the capability\'s "tasks".', 'unknownTask', ['input/task']);
        }

        foreach (['draft', 'subject', 'systemPrompt', 'inReplyToEmailId'] as $key) {
            if (true === array_key_exists($key, $input) && null !== $input[$key] && false === is_string($input[$key])) {
                throw AiJobRefused::invalid(sprintf('"%s" must be a string.', $key), 'invalid', ['input/' . $key]);
            }
        }

        $replyTo = $input['inReplyToEmailId'] ?? null;

        if (null !== $replyTo && '' !== $replyTo) {
            $message = ctype_digit($replyTo) ? $this->messages->find((int) $replyTo) : null;

            if (false === $message instanceof Message || $message->account !== $account) {
                throw AiJobRefused::notFound(sprintf('No Email "%s" in this account.', $replyTo));
            }
        }

        return [
            'task'             => $task->value,
            'draft'            => (string) ($input['draft'] ?? ''),
            'subject'          => (string) ($input['subject'] ?? ''),
            'inReplyToEmailId' => null === $replyTo || '' === $replyTo ? null : $replyTo,
            // Absent and empty are different answers; see the class docblock.
            'systemPrompt'     => true === array_key_exists('systemPrompt', $input) ? (string) $input['systemPrompt'] : null,
        ];
    }

    public function stored(User $user, array $input): ?array
    {
        return null;
    }

    public function run(User $user, array $input, AiJobProgress $progress): ?array
    {
        $task   = WritingTask::from((string) $input['task']);
        $tokens = $this->assistant->stream(
            $user,
            $task,
            (string) $input['draft'],
            $this->context($user, $input['inReplyToEmailId']),
            (string) $input['subject'],
            $input['systemPrompt'],
        );

        if (null === $tokens) {
            throw new AiJobFailure('no_answer');
        }

        $result = $progress->drain($tokens, $this->assistant->isModelWarm());

        if (null === $result) {
            return null;
        }

        if (false === $result->succeeded || null === $result->content) {
            throw new AiJobFailure($result->errorKind ?? OllamaClient::ERROR_UNEXPECTED);
        }

        return ['text' => $result->content];
    }

    private function context(User $user, mixed $emailId): ?string
    {
        $depth = $user->aiPreferences->replyContext;

        if (false === $depth->readsMail() || false === is_string($emailId)) {
            return null;
        }

        $message = $this->messages->find((int) $emailId);

        return $message instanceof Message ? $this->replyContext->textFor($depth, $message) : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Blob\BlobId;
use App\Jmap\Mail\EmailPatchApplier;
use App\Jmap\Mapper\EmailMapper;
use App\Jmap\Mail\JmapDraftWriter;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Mailbox\MailboxRepository;
use App\Repository\Mail\Message\MessageJmapRepository;
use App\Service\Label\LabelChangePropagator;
use App\Service\Label\LabelResolver;
use App\Service\Label\ThreadLabelSynchronizer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Email/set" (RFC 8621 §4.6): create drafts, update keywords/mailboxIds,
 * destroy.
 *
 * The keyword/mailbox patching lives in EmailPatchApplier, shared with
 * EmailSubmission/set. Everything it touches goes through
 * LabelChangePropagator, so a change made by a JMAP client reaches
 * Gmail/IMAP/Graph exactly as one made in the browser.
 *
 * destroy is a move to Trash rather than a row delete. plMail has no
 * hard-delete path — the UI's trash action and the propagator's delete() both
 * mean "TRASH" — so removing the row would discard the local copy of mail the
 * provider still holds.
 */
final class EmailSetMethod implements JmapMethod
{
    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly MessageJmapRepository $messageJmapRepository,
        private readonly LabelRepository $labelRepository,
        private readonly LabelResolver $labelResolver,
        private readonly MailboxRepository $mailboxRepository,
        private readonly LabelChangePropagator $propagator,
        private readonly ThreadLabelSynchronizer $threadLabelSynchronizer,
        private readonly EmailPatchApplier $patchApplier,
        private readonly EmailMapper $emailMapper,
        private readonly JmapDraftWriter $draftWriter,
        private readonly StateManager $stateManager,
        private readonly EntityManagerInterface $entityManager
    ) {
    }

    public function name(): string
    {
        return 'Email/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);
        $accountId = $account->id;

        $oldState = $this->stateManager->stateFor($accountId, JmapObjectType::Email);
        $ifInState = $arguments['ifInState'] ?? null;

        if (null !== $ifInState && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The account has changed since ifInState was issued.');
        }

        $created = [];
        $notCreated = [];
        $updated = [];
        $notUpdated = [];
        $destroyed = [];
        $notDestroyed = [];

        // A shared mailbox (#1068): each operation needs its own right —
        // writing a draft, marking mail, filing it — as on the web, so the
        // account itself needs only reading: a member who may only write
        // drafts marks nothing, and one who may only organize writes none.
        $rights = $this->accountResolver->rights($context->user, $account);

        $this->applyCreates($account, $rights, $arguments['create'] ?? null, $context, $created, $notCreated);
        $this->applyUpdates($account, $rights, $arguments['update'] ?? null, $context, $updated, $notUpdated);
        $this->applyDestroys($account, $rights, $arguments['destroy'] ?? null, $destroyed, $notDestroyed);

        $this->entityManager->flush();

        return [
            'accountId' => (string) $accountId,
            'oldState' => $oldState,
            'newState' => $this->stateManager->stateFor($accountId, JmapObjectType::Email),
            'created' => 0 === count($created) ? new \stdClass() : $created,
            'notCreated' => 0 === count($notCreated) ? new \stdClass() : $notCreated,
            'updated' => 0 === count($updated) ? new \stdClass() : $updated,
            'notUpdated' => 0 === count($notUpdated) ? new \stdClass() : $notUpdated,
            'destroyed' => array_values($destroyed),
            'notDestroyed' => 0 === count($notDestroyed) ? new \stdClass() : $notDestroyed,
        ];
    }

    /**
     * @param array<string,mixed> $created
     * @param array<string,mixed> $notCreated
     */
    private function applyCreates(
        Account $account,
        MailboxRights $rights,
        mixed $create,
        JmapContext $context,
        array &$created,
        array &$notCreated,
    ): void {
        if (null === $create) {
            return;
        }

        if (false === is_array($create)) {
            throw new MethodException('invalidArguments', '"create" must be an object.');
        }

        foreach ($create as $creationId => $properties) {
            $creationId = (string) $creationId;

            if (false === is_array($properties)) {
                $notCreated[$creationId] = ['type' => 'invalidProperties', 'description' => 'Each create must be an object.'];
                continue;
            }

            if (false === $rights->mayDraft()) {
                $notCreated[$creationId] = self::forbidden();
                continue;
            }

            try {
                $message = $this->draftWriter->create($account, $properties);

                // Who wrote a shared mailbox's draft (#1008, #1068), as the
                // web composer records it.
                if ($account->usr !== $context->user) {
                    $message->sentBy    = $context->user;
                    $message->startedBy = $context->user;
                }
            } catch (MethodException $exception) {
                $notCreated[$creationId] = $exception->toError();
                continue;
            }

            $id = (string) $message->id;

            $this->stateManager->recordCreated($account->id, JmapObjectType::Email, $id);
            // Lets a later call in the same request refer to "#creationId".
            $context->recordCreatedId($creationId, $id);

            // Server-set properties the client could not know; the spec
            // requires them back on the created object.
            $created[$creationId] = [
                'id' => $id,
                'blobId' => (string) BlobId::forMessage((int) $message->id),
                'threadId' => null === $message->thread ? null : (string) $message->thread->id,
                'size' => $message->size ?? 0,
            ];
        }
    }

    /**
     * @param array<string,mixed> $updated
     * @param array<string,mixed> $notUpdated
     */
    private function applyUpdates(Account $account, MailboxRights $rights, mixed $update, JmapContext $context, array &$updated, array &$notUpdated): void
    {
        if (null === $update) {
            return;
        }

        if (false === is_array($update)) {
            throw new MethodException('invalidArguments', '"update" must be an object.');
        }

        foreach ($update as $id => $patch) {
            $id = (string) $id;

            if (false === is_array($patch)) {
                $notUpdated[$id] = ['type' => 'invalidPatch', 'description' => 'Each update must be an object.'];
                continue;
            }

            $message = $this->findOne($account, $id);

            if (null === $message) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such Email in this account.'];
                continue;
            }

            if (false === self::mayPatch($rights, $patch)) {
                $notUpdated[$id] = self::forbidden();
                continue;
            }

            try {
                $readChanged = $this->patchApplier->apply($account, $message, $patch, $context->user);
            } catch (MethodException $exception) {
                $notUpdated[$id] = $exception->toError();
                continue;
            }

            $this->stateManager->recordUpdated($account->id, JmapObjectType::Email, $id);
            $this->recordThread($account, $message);
            // null = "no properties changed beyond what the client asked for".
            // The one that can is the read state, when archiving follows it.
            $updated[$id] = true === $readChanged ? ['keywords' => $this->emailMapper->keywords($message)] : null;
        }
    }

    /**
     * @param list<string>        $destroyed
     * @param array<string,mixed> $notDestroyed
     */
    private function applyDestroys(Account $account, MailboxRights $rights, mixed $destroy, array &$destroyed, array &$notDestroyed): void
    {
        if (null === $destroy) {
            return;
        }

        if (false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        $trashLabel = $this->labelResolver->systemLabel(LabelRole::Trash, $account);
        $inboxLabel = $this->labelRepository->findOneByRoleForUser(LabelRole::Inbox, $account->usr);

        foreach ($destroy as $id) {
            $id = (string) $id;
            $message = $this->findOne($account, $id);

            if (null === $message) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such Email in this account.'];
                continue;
            }

            if (false === ($message->isDraft() ? $rights->mayDraft() : $rights->mayOrganize())) {
                $notDestroyed[$id] = self::forbidden();
                continue;
            }

            // Same order as ThreadStatusController::trash(): propagate first,
            // so the IMAP job still sees the source folder.
            $this->propagator->trash([$message]);

            $message->addLabel($trashLabel);

            if (null !== $inboxLabel) {
                $message->removeLabel($inboxLabel);
            }

            // The copy moves when the server has moved it (#415); see
            // ThreadStatusUpdater::archive().

            $this->threadLabelSynchronizer->sync($message->thread);
            $this->stateManager->recordUpdated($account->id, JmapObjectType::Email, $id);
            $this->recordThread($account, $message);

            $destroyed[] = $id;
        }
    }

    /**
     * Whether a patch is within these rights: keywords alone are marking
     * (read, flagged), mailboxIds are filing, anything else is writing the
     * draft.
     *
     * @param array<mixed> $patch
     */
    private static function mayPatch(MailboxRights $rights, array $patch): bool
    {
        foreach (array_keys($patch) as $path) {
            $root = explode('/', (string) $path, 2)[0];

            $allowed = match ($root) {
                'keywords'   => $rights->mayFlag(),
                'mailboxIds' => $rights->mayOrganize(),
                default      => $rights->mayDraft(),
            };

            if (false === $allowed) {
                return false;
            }
        }

        return true;
    }

    /** @return array{type: string, description: string} */
    private static function forbidden(): array
    {
        return ['type' => 'forbidden', 'description' => 'Your access to this shared mailbox does not allow this.'];
    }

    /**
     * An Email mutation is also a Thread mutation — Thread/changes reads the
     * same log.
     */
    private function recordThread(Account $account, Message $message): void
    {
        $thread = $message->thread;

        if (null === $thread) {
            return;
        }

        $this->stateManager->recordThreadsTouched((int) $account->id, [(int) $thread->id]);
    }

    private function findOne(Account $account, string $id): ?Message
    {
        if (false === ctype_digit($id)) {
            return null;
        }

        $messages = $this->messageJmapRepository->findByAccountAndIds($account->id, [(int) $id]);

        return $messages[0] ?? null;
    }
}

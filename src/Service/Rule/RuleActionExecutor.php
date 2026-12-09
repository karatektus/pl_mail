<?php

declare(strict_types=1);

namespace App\Service\Rule;

use App\Domain\Enum\Integration\Capability;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Rule\MailRule;
use App\Entity\Mail\Message;
use App\Infrastructure\Messaging\Message\UploadAttachmentsMessage;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Graph\GraphLabelPolicy;
use App\Service\Label\LabelChangePropagator;
use App\Service\Label\LabelResolver;
use App\Service\Label\ThreadLabelSynchronizer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Carries out a matched rule's actions on one message.
 *
 * The ordering contract from LabelChangePropagator is the thing to respect
 * here: it does NOT touch the database, it only fans out provider-push jobs.
 * So every action mutates the entity first and calls the propagator second,
 * exactly as ThreadStatusController does for the same operations in the UI.
 *
 * Thread labels are re-synced once at the end rather than per action. The
 * engine runs after MessageThreader has already copied the message's labels
 * onto its thread, so without this the thread would keep the pre-rule set.
 */
final readonly class RuleActionExecutor
{
    public const string APPLY_LABEL = 'applyLabel';
    public const string REMOVE_LABEL = 'removeLabel';
    public const string MOVE_TO_FOLDER = 'moveToFolder';
    public const string MARK_READ = 'markRead';
    public const string STAR = 'star';
    public const string ARCHIVE = 'archive';
    public const string TRASH = 'trash';
    public const string MARK_SPAM = 'markSpam';
    public const string SAVE_TO_INTEGRATION = 'saveToIntegration';
    public const string FILE_IN_CATEGORY = 'fileInCategory';

    public const array TYPES = [
        self::APPLY_LABEL,
        self::REMOVE_LABEL,
        self::MOVE_TO_FOLDER,
        self::MARK_READ,
        self::STAR,
        self::ARCHIVE,
        self::TRASH,
        self::MARK_SPAM,
        self::SAVE_TO_INTEGRATION,
        self::FILE_IN_CATEGORY,
    ];

    public function __construct(
        private LabelRepository         $labelRepository,
        private LabelResolver           $labelResolver,
        private LabelChangePropagator   $propagator,
        private ThreadLabelSynchronizer $threadSynchronizer,
        private IntegrationRepository   $integrationRepository,
        private MessageBusInterface     $bus,
        private LoggerInterface         $logger,
        private RuleCategoryFiler       $categoryFiler,
        private GraphLabelPolicy        $graphLabels,
    ) {}

    public function execute(MailRule $rule, Message $message): void
    {
        $touchedLabels = false;

        foreach ($rule->actions as $action) {
            if (false === is_array($action)) {
                continue;
            }

            $type = (string) ($action['type'] ?? '');

            // A tab, not a label: nothing about the message's labels or its
            // place at the provider changes, so there is no propagator call
            // and no thread label re-sync to ask for.
            if (self::FILE_IN_CATEGORY === $type) {
                $this->categoryFiler->file($rule, $message, $action);

                continue;
            }

            $touchedLabels = $this->one($type, $action, $message, $rule) || $touchedLabels;
        }

        $thread = $message->thread;

        if (true === $touchedLabels && null !== $thread) {
            $this->threadSynchronizer->sync($thread);
        }
    }

    /**
     * @param array<string,mixed> $action
     *
     * @return bool whether the message's label set changed
     */
    private function one(string $type, array $action, Message $message, MailRule $rule): bool
    {
        $account = $message->account;

        switch ($type) {
            case self::APPLY_LABEL:
                $label = $this->resolveLabel($action, $rule);

                if (null === $label) {
                    return false;
                }

                // Materialise the label on this message's account before it is
                // pushed — a label the account has no binding for has no
                // provider-side identity yet.
                $this->labelResolver->binding($label, $account);

                $message->addLabel($label);
                $this->propagator->attachLabel([$message], $label);

                return true;

            case self::REMOVE_LABEL:
                $label = $this->resolveLabel($action, $rule);

                if (null === $label) {
                    return false;
                }

                $message->removeLabel($label);
                // Must follow the removal and precede the flush — the
                // propagator resolves the IMAP move from current state.
                $this->propagator->detachLabel([$message], $label);

                return true;

            case self::MOVE_TO_FOLDER:
                $label = $this->resolveLabel($action, $rule);

                if (null === $label) {
                    return false;
                }

                return $this->moveToFolder($message, $label);

            case self::MARK_READ:
                if (null === $message->seenAt) {
                    $message->seenAt = new \DateTimeImmutable();
                    $this->propagator->markRead([$message], true);
                }

                return false;

            case self::STAR:
                if (null === $message->starredAt) {
                    $message->starredAt = new \DateTimeImmutable();
                    $this->propagator->star([$message], true);
                }

                return false;

            case self::ARCHIVE:
                return $this->moveOutOfInbox($message, null);

            case self::TRASH:
                return $this->moveOutOfInbox($message, LabelRole::Trash);

            case self::MARK_SPAM:
                return $this->markSpam($message);

            case self::SAVE_TO_INTEGRATION:
                $this->queueUpload($action, $message, $rule);

                return false;

            default:
                $this->logger->warning('RuleActionExecutor: unknown action', [
                    'ruleId' => $rule->id,
                    'type'   => $type,
                ]);

                return false;
        }
    }

    /**
     * Hand the message's attachments to a worker.
     *
     * Deliberately no HTTP here. This runs inside the sync loop, once per rule
     * per batch of newly arrived mail, so an upload on this path would put a
     * network round trip per attachment between the mail arriving and it being
     * visible — and a service that is down would stall the sync itself. Same
     * discipline as LabelChangePropagator: decide here, do the I/O elsewhere.
     *
     * Messages with no attachments are skipped before dispatch rather than in
     * the handler, so a rule matching mostly plain mail does not fill the queue
     * with jobs that have nothing to do.
     *
     * @param array<string,mixed> $action
     */
    private function queueUpload(array $action, Message $message, MailRule $rule): void
    {
        $integrationId = $action['integrationId'] ?? null;

        if (false === is_int($integrationId)) {
            return;
        }

        if (true !== $message->hasAttachments) {
            return;
        }

        $integration = $this->integrationRepository->find($integrationId);

        // Re-checked at execution time, not trusted from the stored action: the
        // connection may have been deleted, paused or handed to another user
        // since the rule was written.
        if (null === $integration
            || $integration->usr !== $rule->actingUser
            || false === $integration->supports(Capability::Upload)
        ) {
            $this->logger->warning('RuleActionExecutor: saveToIntegration skipped', [
                'ruleId'        => $rule->id,
                'integrationId' => $integrationId,
            ]);

            return;
        }

        $this->bus->dispatch(new UploadAttachmentsMessage(
            (int) $message->id,
            $integrationId,
            is_string($action['folder'] ?? null) ? $action['folder'] : null,
        ));
    }

    /**
     * Into Spam: on the server too, into its Junk folder — not into Archive.
     *
     * Spam used to go through moveOutOfInbox(), whose provider call knew two
     * destinations, the bin and "anything else", and anything else was
     * archive(). So every "Mark as spam" filter labelled the mail Spam here and
     * moved it into the server's Archive folder (IMAP), the archive role (JMAP)
     * or the Archive folder (Graph), and left Gmail without SPAM at all. The
     * next sync saw where the mail actually was and filed it under Archive,
     * unread — spam the filter had caught, sitting in the archive.
     *
     * Attach Spam, then detach Inbox with the move left to the detach: that is
     * the path LabelChangePropagator::detachLabel() resolves into a physical
     * move, and resolveDestinationMailbox() prefers a system Spam label over
     * anything else the mail carries. Gmail gets SPAM on and INBOX off; JMAP
     * the junk role on and inbox off. Only an account with no Junk folder at
     * all still ends in the archive, which is detachLabel()'s last resort and
     * the best the server allows.
     */
    private function markSpam(Message $message): bool
    {
        $account = $message->account;
        $spam    = $this->labelResolver->systemLabel(LabelRole::Spam, $account);
        $inbox   = $this->labelRepository->findOneByRoleForUser(LabelRole::Inbox, $account->usr);

        $message->addLabel($spam);
        $this->propagator->attachLabel([$message], $spam);

        // Not only when it wears Inbox yet: what moves on IMAP is decided by
        // the folder the copy is in, and a message filtered on arrival is in
        // the inbox folder whatever its labels say at this point.
        if (null !== $inbox) {
            $message->removeLabel($inbox);
            $this->propagator->detachLabel([$message], $inbox);
        }

        return true;
    }

    /**
     * Archive and trash are both "leave the inbox", differing only in where
     * the message lands. Archive lands nowhere in particular — removing Inbox
     * is the whole operation, which is also how the UI models it. Spam is not
     * one of them any more: see markSpam().
     */
    private function moveOutOfInbox(Message $message, ?LabelRole $destination): bool
    {
        $account = $message->account;
        $user    = $account->usr;

        $inbox = $this->labelRepository->findOneByRoleForUser(LabelRole::Inbox, $user);

        if (null !== $inbox) {
            $message->removeLabel($inbox);
        }

        if (null !== $destination) {
            $label = $this->labelResolver->systemLabel($destination, $account);
            $message->addLabel($label);
        }

        // One provider call for the whole move, not one per label: these carry
        // provider-specific semantics (Gmail label swap, IMAP folder move)
        // that the propagator already encodes.
        match ($destination) {
            LabelRole::Trash => $this->propagator->trash([$message]),
            default => $this->propagator->archive([$message]),
        };

        return true;
    }

    /**
     * "Move to folder" (#221 step 3), the rule's own Move to: on an account
     * where the label is a folder, the message is moved there — out of the
     * folder it arrived in, into this one, on the server too; where it is a
     * tag (Gmail, and a label with no folder on that account), it is labelled
     * and leaves the inbox, the way Gmail moves. Never a folder created to
     * move into: that would turn a tag into a place.
     *
     * The same steps MoveToService takes through ThreadStatusUpdater, without
     * its flush: the engine runs inside the import, which flushes once.
     */
    private function moveToFolder(Message $message, \App\Entity\Label\Label $label): bool
    {
        $account = $message->account;
        $binding = $label->bindingFor($account);

        $isFolder = null !== $binding?->mailbox || true === $this->graphLabels->pushesAsFolder($label, $account);

        if (false === $isFolder) {
            $this->labelResolver->binding($label, $account);

            $message->addLabel($label);
            $this->propagator->attachLabel([$message], $label);

            return $this->moveOutOfInbox($message, null);
        }

        $from = $message->mailbox?->label;

        if ($from === $label) {
            return false;
        }

        $message->addLabel($label);
        $this->propagator->attachLabel([$message], $label);
        $this->propagator->moveCopies([$message], $label);

        if (null !== $from) {
            $message->removeLabel($from);
            $this->propagator->detachLabel([$message], $from, moveOnImap: false);
        }

        return true;
    }

    /**
     * @param array<string,mixed> $action
     */
    private function resolveLabel(array $action, MailRule $rule): ?\App\Entity\Label\Label
    {
        $labelId = $action['labelId'] ?? null;

        if (false === is_int($labelId)) {
            return null;
        }

        $label = $this->labelRepository->find($labelId);

        // Scoped to the rule's owner: a rule must never reach a label the user
        // does not own, whatever ends up in the stored json.
        if (null === $label || false === $this->reaches($rule, $label)) {
            $this->logger->warning('RuleActionExecutor: label not found for rule owner', [
                'ruleId'  => $rule->id,
                'labelId' => $labelId,
            ]);

            return null;
        }

        return $label;
    }

    /**
     * A shared mailbox's own label (#1014) only for a rule limited to that
     * mailbox. A mailbox's own rule (#1016) reaches its labels and, for
     * Inbox, Trash and Spam, its owner's system labels, which its mail wears;
     * a person's rule reaches that person's labels.
     */
    private function reaches(MailRule $rule, \App\Entity\Label\Label $label): bool
    {
        if (null !== $label->account) {
            return $label->account === $rule->account;
        }

        if (true === $rule->ofMailbox) {
            return null !== $label->role && $label->usr === $rule->actingUser;
        }

        return $label->usr === $rule->usr;
    }
}

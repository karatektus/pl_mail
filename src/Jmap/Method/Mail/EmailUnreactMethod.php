<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\Message\MessageJmapRepository;
use App\Service\Mail\Reaction\ReactionSender;
use InvalidArgumentException;

/**
 * "Email/unreact" — plMail extension, `urn:plmail:params:jmap:reactions` (#1155).
 *
 *   ["Email/unreact", {"accountId": "7", "emailId": "456"}, "u"]
 *   → {"accountId": "7", "emailId": "456", "newState": "…"}
 *
 * Takes back a reaction the user sent with Email/react, while it is still
 * held: `emailId` is the reaction's own id, the one Email/react answered with.
 * Taken back, the reaction's Email is destroyed and the Email it was drawn on
 * changes, both of which Email/changes then reports. Gmail offers the same for
 * its Undo Send window; after that a reaction is a mail in somebody's inbox.
 *
 * Errors:
 *   invalidArguments  no emailId, or the Email is not a reaction this user sent
 *   notFound          no such Email in the account
 *   cannotUnsend      it has left, or is leaving: too late, and nothing changed
 *                     (RFC 8621 §7.5's name for the same answer to a submission)
 */
final readonly class EmailUnreactMethod implements JmapMethod
{
    public function __construct(
        private AccountResolver       $accountResolver,
        private MessageJmapRepository $messages,
        private ReactionSender        $reactions,
        private StateManager          $stateManager,
    ) {}

    public function name(): string
    {
        return 'Email/unreact';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Send);
        $emailId = $arguments['emailId'] ?? null;

        if (false === is_string($emailId) || '' === $emailId) {
            throw new MethodException('invalidArguments', 'A string "emailId" is required.');
        }

        $reaction = $this->messages->findByAccountAndIds((int) $account->id, [(int) ($context->resolveId($emailId) ?? $emailId)])[0] ?? null;

        if (null === $reaction) {
            throw new MethodException('notFound', sprintf('No Email "%s" in this account.', $emailId));
        }

        try {
            $undone = $this->reactions->undo($context->user, $reaction);
        } catch (InvalidArgumentException) {
            throw new MethodException('invalidArguments', 'The Email is not a reaction this user sent.');
        }

        if (false === $undone) {
            throw new MethodException('cannotUnsend', 'The reaction has already been sent.');
        }

        return [
            'accountId' => (string) $account->id,
            'emailId'   => $emailId,
            'newState'  => $this->stateManager->stateFor((int) $account->id, JmapObjectType::Email),
        ];
    }
}

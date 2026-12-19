<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Domain\Exception\ReactionRefused;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\Message\MessageJmapRepository;
use App\Service\Mail\Reaction\ReactionSender;
use App\Service\Mail\UndoSendWindow;
use InvalidArgumentException;

/**
 * "Email/react" — plMail extension, `urn:plmail:params:jmap:reactions` (#1151).
 *
 *   ["Email/react", {"accountId": "7", "emailId": "123", "emoji": "❤️"}, "r"]
 *   → {"accountId": "7", "emailId": "456", "undoWindow": 8000, "newState": "…"}
 *
 * The server builds and sends the reaction — Gmail's three-part reply to
 * everybody the Email went to — exactly as the web's button does, through the
 * same ReactionSender. A client does not build the MIME, and does not check
 * Google's limits either: it shows the button where Email/get said `canReact`,
 * and this refuses whatever the policy refuses.
 *
 * Not an EmailSubmission. A reaction is not an Email the client wrote: there
 * is no body to write, no identity to pick (it answers from the address the
 * Email came in for, as a reply does), and nothing to schedule. The answer
 * names the reaction's own Email, which arrives in Email/changes like any
 * other and carries `reactionTo`; the target's `reactions` change with it.
 *
 * It is held before it leaves, as a written mail is, and `undoWindow` is how
 * many milliseconds a client may offer Undo for: Email/unreact with the
 * reaction's id takes it back (#1155). The number is the server's, so the
 * apps offer exactly what the server will honour: the person's own undo
 * window (#1228), and 0 when they switched undo send off — then there is no
 * Undo to offer at all.
 *
 * Errors:
 *   invalidArguments  no emailId, or an emoji that is not exactly one emoji
 *   notFound          no such Email in the account
 *   forbidden         the mailbox may not send, or the policy refused — then
 *                     `reason` is a ReactionRefusal value (settingOff,
 *                     mailingList, tooManyRecipients, …)
 */
final readonly class EmailReactMethod implements JmapMethod
{
    public function __construct(
        private AccountResolver       $accountResolver,
        private MessageJmapRepository $messages,
        private ReactionSender        $reactions,
        private StateManager          $stateManager,
        private UndoSendWindow        $undoSend,
    ) {}

    public function name(): string
    {
        return 'Email/react';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Send);
        $emailId = $arguments['emailId'] ?? null;
        $emoji   = $arguments['emoji'] ?? null;

        if (false === is_string($emailId) || '' === $emailId) {
            throw new MethodException('invalidArguments', 'A string "emailId" is required.');
        }

        if (false === is_string($emoji)) {
            throw new MethodException('invalidArguments', 'A string "emoji" is required.');
        }

        $message = $this->messages->findByAccountAndIds((int) $account->id, [(int) ($context->resolveId($emailId) ?? $emailId)])[0] ?? null;

        if (null === $message) {
            throw new MethodException('notFound', sprintf('No Email "%s" in this account.', $emailId));
        }

        try {
            $reaction = $this->reactions->react($context->user, $message, $emoji);
        } catch (InvalidArgumentException) {
            throw new MethodException('invalidArguments', '"emoji" must be exactly one emoji.');
        } catch (ReactionRefused $refused) {
            throw new MethodException('forbidden', $refused->getMessage(), ['reason' => $refused->refusal->value]);
        }

        return [
            'accountId' => (string) $account->id,
            'emailId'    => (string) $reaction->id,
            'undoWindow' => $this->undoSend->cancelMs($context->user),
            'newState'   => $this->stateManager->stateFor((int) $account->id, JmapObjectType::Email),
        ];
    }
}

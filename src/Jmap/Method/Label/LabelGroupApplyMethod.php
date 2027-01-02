<?php

declare(strict_types=1);

namespace App\Jmap\Method\Label;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Exception\LabelRowFilingRefused;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Message;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Mapper\LabelGroupMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Label\LabelBinding\LabelBindingRepository;
use App\Repository\Mail\Message\MessageJmapRepository;
use App\Service\Label\LabelRowFiling;

/**
 * "LabelGroup/apply" — plMail extension, `urn:plmail:params:jmap:labelgroups`.
 *
 * Label as, and Move to, a row of the merged label list (#1347), as the web's
 * bulk actions do: each email is filed under its own account's label with the
 * row's path, which the server makes where the account owns its labels. The
 * app does not pick the Mailbox.
 *
 * Arguments:
 *   accountId      the account the emails are of; one call per account
 *   groupId        the LabelGroup's id
 *   emailIds       the emails
 *   action         "add", "remove" or "move"
 *   fromMailboxId  for "move", the Mailbox of the list it is moved from,
 *                  whose label comes off; left out, the inbox comes off
 *   makeFolder     for "move" on a plain IMAP or Outlook account with no
 *                  label of the path: true makes the folder on the mail
 *                  server, false moves nothing there. Left out, nothing is
 *                  done and the answer says `folderNeeded`: ask the person,
 *                  as the web does, then call again.
 *
 * Answer: `{accountId, groupId, action, applied, notApplied, folderNeeded}`,
 * `applied` the email ids acted on, `notApplied` a SetError per id.
 */
final class LabelGroupApplyMethod implements JmapMethod
{
    private const array ACTIONS = ['add', 'remove', 'move'];

    public function __construct(
        private readonly AccountResolver        $accountResolver,
        private readonly LabelGroupMapper       $mapper,
        private readonly MessageJmapRepository  $messages,
        private readonly LabelBindingRepository $bindings,
        private readonly LabelRowFiling         $filing,
    ) {
    }

    public function name(): string
    {
        return 'LabelGroup/apply';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Organize);
        $groupId = $arguments['groupId'] ?? null;
        $action  = $arguments['action'] ?? null;
        $ids     = $arguments['emailIds'] ?? null;

        if (false === is_string($groupId) || false === in_array($action, self::ACTIONS, true) || false === is_array($ids) || false === array_is_list($ids)) {
            throw new MethodException('invalidArguments', '"groupId", "action" (add, remove or move) and "emailIds" are required.');
        }

        $makeFolder = $arguments['makeFolder'] ?? null;

        if (null !== $makeFolder && false === is_bool($makeFolder)) {
            throw new MethodException('invalidArguments', '"makeFolder" must be true or false.');
        }

        $row = $this->mapper->row($context->user, $groupId);

        if (null === $row) {
            throw new MethodException('invalidArguments', 'No such LabelGroup.');
        }

        $target = $row->members[0];
        $wanted = array_values(array_unique(array_map('strval', $ids)));
        $found  = $this->messages->findByAccountAndIds((int) $account->id, array_map('intval', array_filter($wanted, 'ctype_digit')));

        $byId = [];

        foreach ($found as $message) {
            $byId[(string) $message->id] = $message;
        }

        $notApplied = [];

        foreach ($wanted as $id) {
            if (false === isset($byId[$id])) {
                $notApplied[$id] = ['type' => 'notFound', 'description' => 'No such Email in this account.'];
            }
        }

        /** @var list<Message> $emails */
        $emails    = array_values($byId);
        $byAccount = [] === $emails ? [] : [(int) $account->id => $emails];
        $answer    = static fn (array $applied, bool $folderNeeded = false): array => [
            'accountId'    => (string) $account->id,
            'groupId'      => $groupId,
            'action'       => $action,
            'applied'      => $applied,
            'notApplied'   => [] === $notApplied ? new \stdClass() : $notApplied,
            'folderNeeded' => $folderNeeded,
        ];

        if ([] === $emails) {
            return $answer([]);
        }

        try {
            if ('move' !== $action) {
                $this->filing->label($byAccount, $target, 'add' === $action);

                return $answer(array_map('strval', array_keys($byId)));
            }

            if ([] !== $this->filing->foldersNeeded($target, $byAccount) && null === $makeFolder) {
                return $answer([], true);
            }

            $skipped = $this->filing->prepareMove($target, $byAccount, true === $makeFolder);

            if ([] !== $skipped) {
                return $answer([]);
            }

            [$scope, $value] = $this->from($arguments['fromMailboxId'] ?? null, (int) $account->id);
            $this->filing->move($context->user, $target, $emails, [], $scope, $value);
        } catch (LabelRowFilingRefused $e) {
            throw new MethodException(
                LabelRowFilingRefused::NOT_OWN === $e->reason ? 'forbidden' : 'serverFail',
                LabelRowFilingRefused::NOT_OWN === $e->reason
                    ? 'This account has no label with that path and cannot have one made yet.'
                    : 'The mail server did not make the folder: ' . ($e->getPrevious()?->getMessage() ?? ''),
            );
        }

        return $answer(array_map('strval', array_keys($byId)));
    }

    /**
     * The list a move is made from, as MoveToService::plan() names it.
     *
     * @return array{0: string, 1: string}
     */
    private function from(mixed $mailboxId, int $accountId): array
    {
        if (null === $mailboxId) {
            return ['', ''];
        }

        $binding = is_string($mailboxId) && ctype_digit($mailboxId) ? $this->bindings->find((int) $mailboxId) : null;

        if (false === $binding instanceof LabelBinding || $binding->account?->id !== $accountId || null === $binding->label) {
            throw new MethodException('invalidArguments', '"fromMailboxId" is not a Mailbox of this account.');
        }

        return match ($binding->label->role) {
            LabelRole::Inbox => ['inbox', ''],
            LabelRole::Trash => ['trash', ''],
            LabelRole::Spam  => ['spam', ''],
            default          => ['label', (string) $binding->label->id],
        };
    }
}

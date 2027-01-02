<?php

declare(strict_types=1);

namespace App\Jmap\Method\Label;

use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Mapper\LabelGroupMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;

/**
 * "LabelGroup/changes" — plMail extension, `urn:plmail:params:jmap:labelgroups`.
 *
 * The rows are derived from every mailbox's labels and the reader's own look
 * for them, so nothing records a change to a row. The state is a hash of the
 * list: the same state is no change, any other is cannotCalculateChanges,
 * and the client fetches the rows again (RFC 8620 §5.2). A client asks after
 * Mailbox changes, which are what moves the rows.
 */
final class LabelGroupChangesMethod implements JmapMethod
{
    public function __construct(
        private readonly AccountResolver  $accountResolver,
        private readonly LabelGroupMapper $mapper,
    ) {
    }

    public function name(): string
    {
        return 'LabelGroup/changes';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);

        $sinceState = $arguments['sinceState'] ?? null;

        if (false === is_string($sinceState)) {
            throw new MethodException('invalidArguments', '"sinceState" is required.');
        }

        $state = $this->mapper->state($this->mapper->all($context->user));

        if ($sinceState !== $state) {
            throw new MethodException('cannotCalculateChanges', 'Fetch the rows again with LabelGroup/get.');
        }

        return [
            'accountId'      => (string) $account->id,
            'oldState'       => $sinceState,
            'newState'       => $state,
            'hasMoreChanges' => false,
            'created'        => [],
            'updated'        => [],
            'destroyed'      => [],
        ];
    }
}

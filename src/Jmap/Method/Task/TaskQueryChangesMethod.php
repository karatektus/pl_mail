<?php

declare(strict_types=1);

namespace App\Jmap\Method\Task;

use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Account\JmapAccounts;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Security\Policy\RequiresFeature;

/**
 * "Task/queryChanges" (#870): always cannotCalculateChanges.
 *
 * Task/query says so up front (canCalculateChanges: false), and RFC 8620 §5.6
 * lets a server answer this way. A query's delta needs to know where every task
 * stood in the old order, which the log does not keep; a client re-runs the
 * query instead, which for one person's tasks is cheap.
 */
#[RequiresFeature(PolicyKey::Groupware)]
final readonly class TaskQueryChangesMethod implements JmapMethod
{
    public function __construct(
        private JmapAccounts $accounts,
    ) {}

    public function name(): string
    {
        return 'Task/queryChanges';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->accounts->resolve($context->user, $arguments['accountId'] ?? null);

        throw new MethodException('cannotCalculateChanges', 'Run Task/query again.');
    }
}

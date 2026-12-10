<?php

declare(strict_types=1);

namespace App\Jmap\Method\Ai;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\AiJobRefused;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\JmapContext;
use App\Security\Policy\RequiresFeature;
use App\Service\Ai\Job\AiJobs;

/**
 * "AiJob/set" (`urn:plmail:params:jmap:ai`, #946): ask a model for something,
 * or stop asking.
 *
 *   accountId  the account the input's ids are in
 *   create     { creationId: { feature, input, onlyStored? } } — `feature` a
 *              key of the capability's `features`, `input` what that feature
 *              takes (CLIENT_DEVELOPMENT.md lists them); `onlyStored` answers
 *              from what is stored and never asks the model
 *   destroy    job ids to stop; the model call is dropped and nothing stored
 *
 * `created` holds the whole job, as AiJob/get gives it: often already done,
 * when the answer was stored. Otherwise the work starts once this response
 * has gone (AiJobRunner) and AiJob/get follows it. `notCreated` SetErrors:
 * `forbidden` (the feature is off for this person), `notFound` (an id in the
 * input is not in this account), `invalidProperties` with a `reason`
 * (`unknownFeature`, `unknownTask`, `tooShort`, `empty`, `encrypted`,
 * `invalid`). No `update`: a job is not edited, a new one is started.
 */
#[RequiresFeature(PolicyKey::Ai)]
final class AiJobSetMethod implements JmapMethod
{
    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly AiJobs          $jobs,
    ) {
    }

    public function name(): string
    {
        return 'AiJob/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);

        $created      = [];
        $notCreated   = [];
        $destroyed    = [];
        $notDestroyed = [];

        foreach ((array) ($arguments['create'] ?? []) as $creationId => $create) {
            $creationId = (string) $creationId;

            if (false === is_array($create) || false === is_string($create['feature'] ?? null)) {
                $notCreated[$creationId] = ['type' => 'invalidProperties', 'description' => 'A create needs a "feature".', 'properties' => ['feature']];

                continue;
            }

            $input = $create['input'] ?? [];

            if (false === is_array($input)) {
                $notCreated[$creationId] = ['type' => 'invalidProperties', 'description' => '"input" must be an object.', 'properties' => ['input']];

                continue;
            }

            try {
                $job = $this->jobs->start($context->user, $account, $create['feature'], $input, true === ($create['onlyStored'] ?? false));
            } catch (AiJobRefused $refused) {
                $notCreated[$creationId] = $refused->toSetError();

                continue;
            }

            $created[$creationId] = AiJobGetMethod::toJmap($job);
        }

        foreach ((array) ($arguments['destroy'] ?? []) as $id) {
            $id = (string) $id;

            if (true === $this->jobs->stop($context->user, $id)) {
                $destroyed[] = $id;
            } else {
                $notDestroyed[$id] = ['type' => 'notFound'];
            }
        }

        return [
            'accountId'    => (string) $account->id,
            'oldState'     => '0',
            'newState'     => '0',
            'created'      => [] === $created ? null : $created,
            'notCreated'   => [] === $notCreated ? null : $notCreated,
            'destroyed'    => [] === $destroyed ? null : $destroyed,
            'notDestroyed' => [] === $notDestroyed ? null : $notDestroyed,
        ];
    }
}

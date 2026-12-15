<?php

declare(strict_types=1);

namespace App\Jmap\Method\Ai;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Model\AiJob;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Security\Policy\RequiresFeature;
use App\Service\Ai\Job\AiJobs;

/**
 * "AiJob/get" (`urn:plmail:params:jmap:ai`, #946): how far the jobs an app
 * started have got.
 *
 *   accountId  the account the jobs were started under
 *   ids        job ids from AiJob/set; required, since jobs are not listed
 *
 * Each job: `id`, `feature`, `status` (`waiting` while the model loads or
 * reads, `generating` while it writes, `done`, `failed`), `text` (what has
 * been written so far; the result's own text once done), `result` (the
 * feature's answer, or null), `error` (a kind from the closed set the web
 * uses, or null) and `created`. Poll it until the status is done or failed.
 */
#[RequiresFeature(PolicyKey::Ai)]
final class AiJobGetMethod implements JmapMethod
{
    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly AiJobs          $jobs,
    ) {
    }

    public function name(): string
    {
        return 'AiJob/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);
        $ids     = $arguments['ids'] ?? null;

        if (false === is_array($ids)) {
            throw new MethodException('invalidArguments', '"ids" must be an array: jobs are not listed.');
        }

        $list     = [];
        $notFound = [];

        foreach ($ids as $id) {
            $id  = (string) $id;
            $job = $this->jobs->find($context->user, $id);

            if (null === $job || $job->accountId !== (int) $account->id) {
                $notFound[] = $id;

                continue;
            }

            $list[] = self::toJmap($job);
        }

        return [
            'accountId' => (string) $account->id,
            'state'     => '0',
            'list'      => $list,
            'notFound'  => $notFound,
        ];
    }

    /** @return array<string, mixed> */
    public static function toJmap(AiJob $job): array
    {
        return [
            'id'      => $job->id,
            'feature' => $job->feature,
            'status'  => $job->status,
            'text'    => $job->text,
            'result'  => $job->result,
            'error'   => $job->error,
            'created' => $job->created->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
        ];
    }
}

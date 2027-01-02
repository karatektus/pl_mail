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
 * "LabelGroup/get" — plMail extension, `urn:plmail:params:jmap:labelgroups`.
 *
 * The rows of the reader's merged label list (#1347); see LabelGroupMapper
 * for the object. Every account of a user answers with the same rows, as for
 * UnifiedInbox/get.
 */
final class LabelGroupGetMethod implements JmapMethod
{
    public function __construct(
        private readonly AccountResolver  $accountResolver,
        private readonly LabelGroupMapper $mapper,
    ) {
    }

    public function name(): string
    {
        return 'LabelGroup/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);

        $properties = $arguments['properties'] ?? null;

        if (null !== $properties && false === is_array($properties)) {
            throw new MethodException('invalidArguments', '"properties" must be an array or null.');
        }

        $ids = $arguments['ids'] ?? null;

        if (null !== $ids && false === is_array($ids)) {
            throw new MethodException('invalidArguments', '"ids" must be an array or null.');
        }

        $all      = $this->mapper->all($context->user);
        $list     = [];
        $notFound = [];

        foreach (null === $ids ? array_keys($all) : array_map('strval', $ids) as $id) {
            if (false === isset($all[$id])) {
                $notFound[] = $id;

                continue;
            }

            $object = $all[$id];

            if (null !== $properties) {
                // "id" always comes back, whatever was asked for (RFC 8620 §5.1).
                $object = array_intersect_key($object, array_flip([...array_map('strval', $properties), 'id']));
            }

            $list[] = $object;
        }

        return [
            'accountId' => (string) $account->id,
            'state'     => $this->mapper->state($all),
            'list'      => $list,
            'notFound'  => $notFound,
        ];
    }
}

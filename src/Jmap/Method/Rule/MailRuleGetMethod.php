<?php

declare(strict_types=1);

namespace App\Jmap\Method\Rule;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Rule\MailRule;
use App\Jmap\Mapper\MailRuleMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\JmapContext;
use App\Security\Policy\RequiresFeature;

/**
 * "MailRule/get" — plMail extension, `urn:plmail:params:jmap:rules` (#1121).
 *
 * The filters a person edits: their own in the order they are tried, then the
 * own filters of each shared mailbox they manage (#1016). `ids: null` returns
 * all of them; there is no MailRule/query, a person has a few dozen.
 *
 * Beside `list`, `mailboxes` names the accounts whose own filters the person
 * edits, so an app can offer "new filter" for a mailbox that has none yet.
 */
#[RequiresFeature(PolicyKey::Rules)]
final class MailRuleGetMethod implements JmapMethod
{
    use TemplateMethodSupport;

    public function __construct(
        private readonly MailRuleScope  $scope,
        private readonly MailRuleMapper $mapper,
    ) {
    }

    public function name(): string
    {
        return 'MailRule/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->refuseAccountId($arguments, 'MailRule');

        $properties = $this->requestedProperties($arguments['properties'] ?? null, MailRuleMapper::PROPERTIES, 'MailRule');
        $ids        = $this->requestedIds($arguments['ids'] ?? null, $context);

        $rules   = $this->scope->all($context->user);
        $runsOn  = $this->scope->runsOn($rules);
        $objects = array_map(
            fn (MailRule $rule): array => $this->mapper->toJmap($rule, $runsOn[(int) $rule->id] ?? []),
            $rules,
        );

        return ['state' => $this->mapper->state($objects)]
            + $this->select($objects, $ids, $properties)
            + ['mailboxes' => $this->scope->mailboxIds($context->user)];
    }
}

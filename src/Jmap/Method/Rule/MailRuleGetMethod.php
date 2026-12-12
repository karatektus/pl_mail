<?php

declare(strict_types=1);

namespace App\Jmap\Method\Rule;

use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Rule\MailRule;
use App\Jmap\Mapper\MailRuleMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Security\Policy\RequiresFeature;

/**
 * "MailRule/get" — plMail extension, `urn:plmail:params:jmap:rules` (#1121).
 *
 * The person's own filters in the order they are tried. A shared mailbox's own
 * filters (#1016) are not listed: they stay on the web for now. `ids: null`
 * returns all of them; there is no MailRule/query, a person has a few dozen.
 */
#[RequiresFeature(PolicyKey::Rules)]
final class MailRuleGetMethod implements JmapMethod
{
    use TemplateMethodSupport;

    public function __construct(
        private readonly MailRuleRepository $rules,
        private readonly MailRuleMapper     $mapper,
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
        $labels     = $this->mapper->labels($context->user);

        $objects = array_map(
            fn (MailRule $rule): array => $this->mapper->toJmap($rule, $labels),
            $this->rules->findForUserOrdered($context->user),
        );

        return ['state' => $this->mapper->state($objects)] + $this->select($objects, $ids, $properties);
    }
}

<?php

declare(strict_types=1);

namespace App\Jmap\Method\Rule;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Filter\FilterAstValidator;
use App\Domain\Filter\InvalidFilterException;
use App\Jmap\Mapper\MailRuleMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\Query\EmailFilterCompiler;
use App\Repository\Mail\Message\MessageFilterRepository;
use App\Security\Policy\RequiresFeature;

/**
 * "MailRule/preview" — plMail extension, `urn:plmail:params:jmap:rules`
 * (#1121).
 *
 * What the Filters page shows under the editor as you type: whether the
 * conditions are valid, and how many messages they would catch. The same
 * validator and the same SQL compiler as /set and the rule engine, so an app
 * holds no rule of its own about what a condition may say.
 *
 * Arguments: `conditions`, and `ruleAccountId` and `ofMailbox` as the rule
 * has them. Response: `valid`; when true, `count` (at most 500) and `capped`;
 * when false, `error`, the reason, naming the condition.
 */
#[RequiresFeature(PolicyKey::Rules)]
final class MailRulePreviewMethod implements JmapMethod
{
    use TemplateMethodSupport;

    public function __construct(
        private readonly MailRuleScope           $scope,
        private readonly MailRuleMapper          $mapper,
        private readonly FilterAstValidator      $validator,
        private readonly EmailFilterCompiler     $compiler,
        private readonly MessageFilterRepository $messages,
    ) {
    }

    public function name(): string
    {
        return 'MailRule/preview';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        // The rule's account goes in `ruleAccountId`: `accountId` is refused
        // as every per-user method refuses it.
        $this->refuseAccountId($arguments, 'MailRule');

        $ofMailbox = $arguments['ofMailbox'] ?? false;

        if (false === is_bool($ofMailbox)) {
            throw new MethodException('invalidArguments', '"ofMailbox" must be true or false.');
        }

        try {
            $account    = $this->scope->account($arguments['ruleAccountId'] ?? null, $context->user, $ofMailbox);
            $mailbox    = true === $ofMailbox ? $account : null;
            $conditions = $this->mapper->conditionsFromJmap($arguments['conditions'] ?? [], $this->scope->labelIds($context->user, $mailbox));
            $this->validator->validate($conditions);
        } catch (MethodException $exception) {
            return ['valid' => false, 'error' => $exception->getMessage()];
        } catch (InvalidFilterException $exception) {
            return ['valid' => false, 'error' => $exception->getMessage()];
        }

        $result = $this->messages->countMatchingForUser(
            $this->scope->subject($context->user, $mailbox),
            $this->compiler->compile($conditions),
            account: $account,
        );

        return ['valid' => true, 'count' => $result['count'], 'capped' => $result['capped']];
    }
}

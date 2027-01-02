<?php

declare(strict_types=1);

namespace App\Jmap\Method\Rule;

use App\Domain\Enum\Mail\RuleRunState;
use App\Domain\Enum\Policy\PolicyKey;
use App\Infrastructure\Messaging\Message\ApplyMailRuleMessage;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Security\Policy\RequiresFeature;
use App\Service\Rule\FilterCopies;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "MailRule/run" — plMail extension, `urn:plmail:params:jmap:rules` (#1121).
 *
 * Apply filters to mail that arrived before them: the web's Run. Queued, not
 * run here, as the settings page does; the rule's runState and runProcessed
 * say how far it got, on any device, and MailRule/get reads them.
 *
 * Arguments: `ids`. Response: `queued`, the ids now queued, and `notQueued`,
 * a SetError per id — `notFound`, or `alreadyRunning` for a rule whose last
 * run has not finished: a second would double-count and race the first.
 */
#[RequiresFeature(PolicyKey::Rules)]
final class MailRuleRunMethod implements JmapMethod
{
    use TemplateMethodSupport;

    public function __construct(
        private readonly MailRuleScope          $scope,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface    $bus,
        private readonly FilterCopies           $copies,
    ) {
    }

    public function name(): string
    {
        return 'MailRule/run';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->refuseAccountId($arguments, 'MailRule');

        $ids = $this->requestedIds($arguments['ids'] ?? null, $context);

        if (null === $ids) {
            throw new MethodException('invalidArguments', '"ids" must name the rules to run.');
        }

        $queued = $notQueued = $runIds = [];

        foreach ($ids as $id) {
            $rule = $this->scope->editable($id, $context->user);

            if (null === $rule) {
                $notQueued[$id] = ['type' => 'notFound', 'description' => 'No such MailRule.'];

                continue;
            }

            // A person's filter runs through its copies (#1347), each on its
            // own mailbox's mail, and itself only on accounts that do not own
            // their labels yet.
            if (false === $rule->ofMailbox && null === $rule->account) {
                foreach ($this->copies->toRun($rule, $context->user) as $copy) {
                    $copy->runState      = RuleRunState::Queued;
                    $copy->runProcessed  = 0;
                    $copy->runStartedAt  = null;
                    $copy->runFinishedAt = null;
                    $runIds[]            = (int) $copy->id;
                }

                if (false === $this->copies->runsItself($rule)) {
                    $queued[] = $id;

                    continue;
                }
            }

            if (true === $rule->runState->isBusy()) {
                $notQueued[$id] = ['type' => 'alreadyRunning', 'description' => 'This rule is already being applied.'];

                continue;
            }

            $rule->runState      = RuleRunState::Queued;
            $rule->runProcessed  = 0;
            $rule->runStartedAt  = null;
            $rule->runFinishedAt = null;
            $queued[]            = $id;
            $runIds[]            = (int) $rule->id;
        }

        // Written before the envelopes leave, so the handler reads Queued.
        $this->em->flush();

        foreach ($runIds as $runId) {
            $this->bus->dispatch(new ApplyMailRuleMessage($runId));
        }

        return ['queued' => $queued, 'notQueued' => [] === $notQueued ? new \stdClass() : $notQueued];
    }
}

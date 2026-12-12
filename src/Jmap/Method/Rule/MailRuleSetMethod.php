<?php

declare(strict_types=1);

namespace App\Jmap\Method\Rule;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Filter\FilterAstValidator;
use App\Domain\Filter\InvalidFilterException;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Jmap\Mapper\MailRuleMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Rule\RuleActionSanitizer;
use App\Service\Rule\RuleBuiltinTabReleaser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "MailRule/set" — plMail extension, `urn:plmail:params:jmap:rules` (#1121).
 *
 * Create, update and destroy the person's own filters, held to what the
 * settings page holds them to: FilterAstValidator for the conditions and
 * RuleActionSanitizer for the actions, the one the page goes through.
 *
 * REFUSED, NOT DROPPED. The page drops an action it cannot store, because
 * only a bug of its own can send one. A client here may name a Mailbox of a
 * shared mailbox or a tab since deleted, and a filter stored with one action
 * fewer than asked for acts differently from what the person sees — so the
 * patch is refused, naming the action.
 *
 * A filter that no longer files into the built-in tab it did lets go of the
 * mail it put there (#762), as on the page; a destroyed one too.
 */
#[RequiresFeature(PolicyKey::Rules)]
final class MailRuleSetMethod implements JmapMethod
{
    use TemplateMethodSupport;

    private const array SETTABLE = ['name', 'accountId', 'conditions', 'actions', 'isEnabled', 'stopProcessing', 'sortOrder'];

    public function __construct(
        private readonly MailRuleRepository     $rules,
        private readonly AccountRepository      $accounts,
        private readonly MailRuleMapper         $mapper,
        private readonly FilterAstValidator     $validator,
        private readonly RuleActionSanitizer    $sanitizer,
        private readonly RuleBuiltinTabReleaser $builtinTabs,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function name(): string
    {
        return 'MailRule/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->refuseAccountId($arguments, 'MailRule');

        $labels    = $this->mapper->labels($context->user);
        $oldState  = $this->state($context, $labels);
        $ifInState = $arguments['ifInState'] ?? null;

        if (null !== $ifInState && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The rules have changed since ifInState was issued.');
        }

        $created = $notCreated = $updated = $notUpdated = $notDestroyed = [];
        $destroyed = $changed = [];

        foreach ($this->objectMap($arguments['create'] ?? null, 'create') as $creationId => $properties) {
            $creationId = (string) $creationId;
            $rule       = new MailRule();
            $rule->usr  = $context->user;

            try {
                $this->apply($rule, $this->objectOf($properties), $context, $labels, creating: true);
            } catch (MethodException $exception) {
                $notCreated[$creationId] = $exception->toError();

                continue;
            }

            if (false === array_key_exists('sortOrder', (array) $properties)) {
                $rule->sortOrder = $this->rules->nextSortOrder($context->user);
            }

            $this->em->persist($rule);
            $this->em->flush();

            $context->recordCreatedId($creationId, (string) $rule->id);
            $created[$creationId] = $this->echoed($this->mapper->toJmap($rule, $labels), (array) $properties, creating: true);
        }

        foreach ($this->objectMap($arguments['update'] ?? null, 'update') as $id => $patch) {
            $id   = (string) $id;
            $rule = $this->owned($context->resolveId($id) ?? $id, $context);

            if (null === $rule) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such MailRule.'];

                continue;
            }

            try {
                $this->apply($rule, $this->objectOf($patch), $context, $labels, creating: false);
            } catch (MethodException $exception) {
                // Nothing of a refused patch may reach the flush below.
                $this->em->refresh($rule);
                $notUpdated[$id] = $exception->toError();

                continue;
            }

            $changed[]    = $rule;
            $echo         = $this->echoed($this->mapper->toJmap($rule, $labels), (array) $patch, creating: false);
            $updated[$id] = [] === $echo ? null : $echo;
        }

        $destroy = $arguments['destroy'] ?? [];

        if (false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        foreach ($destroy as $id) {
            $id   = (string) $id;
            $rule = $this->owned($real = $context->resolveId($id) ?? $id, $context);

            if (null === $rule) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such MailRule.'];

                continue;
            }

            // Before the delete, while the mail still names the filter.
            $this->builtinTabs->releaseDeleted($rule);
            $this->em->remove($rule);
            $destroyed[] = $real;
        }

        $this->em->flush();

        foreach ($changed as $rule) {
            $this->builtinTabs->releaseChanged($rule);
        }

        return [
            'oldState'     => $oldState,
            'newState'     => $this->state($context, $this->mapper->labels($context->user)),
            'created'      => $this->map($created),
            'notCreated'   => $this->map($notCreated),
            'updated'      => $this->map($updated),
            'notUpdated'   => $this->map($notUpdated),
            'destroyed'    => $destroyed,
            'notDestroyed' => $this->map($notDestroyed),
        ];
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed>                                                          $properties
     * @param array{byLabel: array<int, array<int, string>>, byMailbox: array<string, int>} $labels
     */
    private function apply(MailRule $rule, array $properties, JmapContext $context, array $labels, bool $creating): void
    {
        $this->rejectUnsupported($properties, self::SETTABLE);

        if (true === $creating || true === array_key_exists('name', $properties)) {
            $name = $this->line($properties['name'] ?? '');

            if ('' === $name) {
                throw new MethodException('invalidProperties', 'A rule needs a "name".');
            }

            $rule->name = $name;
        }

        if (true === array_key_exists('accountId', $properties)) {
            $rule->account = $this->account($properties['accountId'], $context);
        }

        if (true === $creating || true === array_key_exists('conditions', $properties)) {
            $conditions = $this->mapper->conditionsFromJmap($properties['conditions'] ?? [], $labels);

            try {
                $this->validator->validate($conditions);
            } catch (InvalidFilterException $exception) {
                throw new MethodException('invalidProperties', $exception->getMessage());
            }

            $rule->conditions = $conditions;
        }

        if (true === $creating || true === array_key_exists('actions', $properties)) {
            $actions = [];

            foreach ($this->mapper->actionsFromJmap($properties['actions'] ?? null, $labels) as $index => $action) {
                $clean = $this->sanitizer->personal([$action], $context->user)[0] ?? null;

                if (null === $clean) {
                    throw new MethodException('invalidProperties', sprintf(
                        'Action %d (%s) names something that is not yours to use, or nothing at all.',
                        $index,
                        (string) $action['type'],
                    ));
                }

                $actions[] = $clean;
            }

            $rule->actions = $actions;
        }

        foreach (['isEnabled', 'stopProcessing'] as $flag) {
            if (true === array_key_exists($flag, $properties)) {
                if (false === is_bool($properties[$flag])) {
                    throw new MethodException('invalidProperties', sprintf('"%s" must be true or false.', $flag));
                }

                $rule->{$flag} = $properties[$flag];
            }
        }

        if (true === array_key_exists('sortOrder', $properties)) {
            if (false === is_int($properties['sortOrder']) || $properties['sortOrder'] < 0) {
                throw new MethodException('invalidProperties', '"sortOrder" must be a whole number, 0 or more.');
            }

            $rule->sortOrder = $properties['sortOrder'];
        }
    }

    /** One of the user's own accounts, not a mailbox that keeps its own rules (#1016); null for every account. */
    private function account(mixed $id, JmapContext $context): ?Account
    {
        if (null === $id) {
            return null;
        }

        $account = is_string($id) && 1 === preg_match('/^\d{1,9}$/', $id) ? $this->accounts->find((int) $id) : null;

        if (null === $account || $account->usr?->id !== $context->user->id || true === $account->ownsLabels) {
            throw new MethodException('invalidProperties', sprintf(
                '"accountId" must be one of your own mail accounts, or null for every account; "%s" is not.',
                is_scalar($id) ? (string) $id : get_debug_type($id),
            ));
        }

        return $account;
    }

    /**
     * What the server holds that differs from what was sent, per RFC 8620
     * §5.3. A create also reports every property it was not sent — the id,
     * the order it was given, the run state — so the client holds the whole
     * object; an update only what it sent and the server changed.
     *
     * @param array<string, mixed> $object
     * @param array<string, mixed> $sent
     *
     * @return array<string, mixed>
     */
    private function echoed(array $object, array $sent, bool $creating): array
    {
        $echo = [];

        foreach ($object as $property => $value) {
            if (false === array_key_exists($property, $sent)) {
                if (true === $creating) {
                    $echo[$property] = $value;
                }

                continue;
            }

            // {} and [] are the same empty tree to PHP; compare as JSON does.
            $wanted = 'conditions' === $property && [] === $sent[$property] ? new \stdClass() : $sent[$property];

            if (json_encode($value) !== json_encode($wanted)) {
                $echo[$property] = $value;
            }
        }

        return $echo;
    }

    private function owned(string $id, JmapContext $context): ?MailRule
    {
        if (1 !== preg_match('/^\d{1,9}$/', $id)) {
            return null;
        }

        $rule = $this->rules->find((int) $id);

        return null !== $rule && $rule->usr?->id === $context->user->id ? $rule : null;
    }

    /**
     * @param array{byLabel: array<int, array<int, string>>, byMailbox: array<string, int>} $labels
     */
    private function state(JmapContext $context, array $labels): string
    {
        return $this->mapper->state(array_map(
            fn (MailRule $rule): array => $this->mapper->toJmap($rule, $labels),
            $this->rules->findForUserOrdered($context->user),
        ));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function objectMap(mixed $value, string $argument): array
    {
        if (null === $value) {
            return [];
        }

        if (false === is_array($value)) {
            throw new MethodException('invalidArguments', sprintf('"%s" must be an object.', $argument));
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function objectOf(mixed $value): array
    {
        if (false === is_array($value)) {
            throw new MethodException('invalidProperties', 'Each create and update must be an object.');
        }

        return $value;
    }
}

<?php

declare(strict_types=1);

namespace App\Jmap\Method\Rule;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Filter\FilterAstValidator;
use App\Domain\Filter\InvalidFilterException;
use App\Entity\Rule\MailRule;
use App\Jmap\Mapper\MailRuleMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Method\Template\TemplateMethodSupport;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Rule\FilterCopies;
use App\Service\Rule\RuleActionSanitizer;
use App\Service\Rule\RuleBuiltinTabReleaser;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "MailRule/set" — plMail extension, `urn:plmail:params:jmap:rules` (#1121).
 *
 * Create, update and destroy the filters a person edits — their own, and a
 * shared mailbox's own (#1016) with `ofMailbox: true` on create — held to
 * what the settings page holds them to: FilterAstValidator for the
 * conditions and RuleActionSanitizer for the actions, the one the page goes
 * through. No rule of this lives in an app.
 *
 * REFUSED, NOT DROPPED. The page drops an action it cannot store, because
 * only a bug of its own can send one. A client here may name a label of
 * another mailbox or a tab since deleted, and a filter stored with one action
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

    private const array SETTABLE = ['name', 'accountId', 'ofMailbox', 'runsOn', 'conditions', 'actions', 'isEnabled', 'stopProcessing', 'sortOrder'];

    public function __construct(
        private readonly MailRuleRepository     $rules,
        private readonly MailRuleScope          $scope,
        private readonly MailRuleMapper         $mapper,
        private readonly FilterAstValidator     $validator,
        private readonly RuleActionSanitizer    $sanitizer,
        private readonly RuleBuiltinTabReleaser $builtinTabs,
        private readonly EntityManagerInterface $em,
        private readonly FilterCopies           $copies,
    ) {
    }

    public function name(): string
    {
        return 'MailRule/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $this->refuseAccountId($arguments, 'MailRule');

        $oldState  = $this->state($context);
        $ifInState = $arguments['ifInState'] ?? null;

        if (null !== $ifInState && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The rules have changed since ifInState was issued.');
        }

        $created = $notCreated = $updated = $notUpdated = $notDestroyed = [];
        $destroyed = $changed = [];

        foreach ($this->objectMap($arguments['create'] ?? null, 'create') as $creationId => $properties) {
            $creationId = (string) $creationId;
            $rule       = new MailRule();

            try {
                $properties = $this->objectOf($properties);
                $ofMailbox  = $properties['ofMailbox'] ?? false;

                if (false === is_bool($ofMailbox)) {
                    throw new MethodException('invalidProperties', '"ofMailbox" must be true or false.');
                }

                // Whose rule it is is decided once, here: a mailbox's own
                // runs on the mailbox, and it needs the mailbox named.
                $rule->usr     = true === $ofMailbox ? null : $context->user;
                $rule->account = $this->scope->account($properties['accountId'] ?? null, $context->user, $ofMailbox);
                unset($properties['ofMailbox']);
                $this->apply($rule, $properties, $context, creating: true);
                $ticks = $this->ticks($rule, $properties, $context, null);
            } catch (MethodException $exception) {
                $notCreated[$creationId] = $exception->toError();

                continue;
            }

            if (false === array_key_exists('sortOrder', $properties)) {
                $rule->sortOrder = $this->rules->nextSortOrder($rule->usr ?? $rule->account ?? $context->user);
            }

            $this->em->persist($rule);
            $this->em->flush();

            if (null !== $ticks) {
                $this->copies->apply($rule, $context->user, $ticks);
            }

            $context->recordCreatedId($creationId, (string) $rule->id);
            $created[$creationId] = $this->echoed($this->jmap($rule), $properties, creating: true);
        }

        foreach ($this->objectMap($arguments['update'] ?? null, 'update') as $id => $patch) {
            $id   = (string) $id;
            $rule = $this->scope->editable($context->resolveId($id) ?? $id, $context->user);

            if (null === $rule) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such MailRule.'];

                continue;
            }

            try {
                $patch = $this->objectOf($patch);

                if (true === array_key_exists('ofMailbox', $patch)) {
                    throw new MethodException('invalidProperties', '"ofMailbox" is set on create only.');
                }

                if (true === array_key_exists('accountId', $patch)) {
                    $rule->account = $this->scope->account($patch['accountId'], $context->user, $rule->ofMailbox);
                }

                $this->apply($rule, $patch, $context, creating: false);

                // A mailbox's copy edited on its own is no longer a copy of
                // anybody's filter (#1347).
                if (true === $rule->ofMailbox) {
                    $rule->template = null;
                }

                $ticks = $this->ticks($rule, $patch, $context, $this->copies->tickedIds($rule));
            } catch (MethodException $exception) {
                // Nothing of a refused patch may reach the flush below.
                $this->em->refresh($rule);
                $notUpdated[$id] = $exception->toError();

                continue;
            }

            // The copies follow every change of the filter (#1347).
            if (null !== $ticks) {
                $this->em->flush();
                $this->copies->apply($rule, $context->user, $ticks);
            }

            $changed[]    = $rule;
            $echo         = $this->echoed($this->jmap($rule), $patch, creating: false);
            $updated[$id] = [] === $echo ? null : $echo;
        }

        $destroy = $arguments['destroy'] ?? [];

        if (false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        foreach ($destroy as $id) {
            $id   = (string) $id;
            $rule = $this->scope->editable($real = $context->resolveId($id) ?? $id, $context->user);

            if (null === $rule) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such MailRule.'];

                continue;
            }

            // Before the delete, while the mail still names the filter.
            $this->builtinTabs->releaseDeleted($rule);

            if (false === $rule->ofMailbox) {
                $this->copies->removeWith($rule, $context->user);
            }

            $this->em->remove($rule);
            $destroyed[] = $real;
        }

        $this->em->flush();

        foreach ($changed as $rule) {
            $this->builtinTabs->releaseChanged($rule);
        }

        return [
            'oldState'     => $oldState,
            'newState'     => $this->state($context),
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
     * The mailboxes a person's filter is to run on (#1347): what runsOn says,
     * else for a new filter every mailbox of the person's own and for a
     * saved one where it runs now. Null for a mailbox's own rule, which
     * runs where it is.
     *
     * @param array<string, mixed> $properties
     * @param list<int>|null       $current
     *
     * @return list<int>|null
     */
    private function ticks(MailRule $rule, array $properties, JmapContext $context, ?array $current): ?array
    {
        if (true === $rule->ofMailbox) {
            if (true === array_key_exists('runsOn', $properties)) {
                throw new MethodException('invalidProperties', '"runsOn" is for a person\'s filter; a mailbox\'s own rule runs on its mailbox.');
            }

            return null;
        }

        if (true === array_key_exists('runsOn', $properties)) {
            return $this->scope->runsOnIds($properties['runsOn'], $context->user);
        }

        return $current ?? array_map(static fn ($account): int => (int) $account->id, $this->copies->defaultTicks($context->user));
    }

    /** @return array<string, mixed> */
    private function jmap(MailRule $rule): array
    {
        return $this->mapper->toJmap($rule, $this->scope->runsOn([$rule])[(int) $rule->id] ?? []);
    }

    /**
     * Everything but whose the rule is and where it runs, which the caller
     * settled.
     *
     * @param array<string, mixed> $properties
     */
    private function apply(MailRule $rule, array $properties, JmapContext $context, bool $creating): void
    {
        $this->rejectUnsupported($properties, self::SETTABLE);

        if (true === $creating || true === array_key_exists('name', $properties)) {
            $name = $this->line($properties['name'] ?? '');

            if ('' === $name) {
                throw new MethodException('invalidProperties', 'A rule needs a "name".');
            }

            $rule->name = $name;
        }

        if (true === $creating || true === array_key_exists('conditions', $properties)) {
            $mailbox    = $rule->ofMailbox ? $rule->account : null;
            $conditions = $this->mapper->conditionsFromJmap($properties['conditions'] ?? [], $this->scope->labelIds($context->user, $mailbox));

            try {
                $this->validator->validate($conditions);
            } catch (InvalidFilterException $exception) {
                throw new MethodException('invalidProperties', $exception->getMessage());
            }

            $rule->conditions = $conditions;
        }

        if (true === $creating || true === array_key_exists('actions', $properties)) {
            $actions = [];

            foreach ($this->mapper->actionsFromJmap($properties['actions'] ?? null) as $index => $action) {
                $clean = (true === $rule->ofMailbox && null !== $rule->account
                    ? $this->sanitizer->mailbox([$action], $rule->account, $context->user, $rule)
                    : $this->sanitizer->personal([$action], $context->user))[0] ?? null;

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

    private function state(JmapContext $context): string
    {
        $rules  = $this->scope->all($context->user);
        $runsOn = $this->scope->runsOn($rules);

        return $this->mapper->state(array_map(
            fn (MailRule $rule): array => $this->mapper->toJmap($rule, $runsOn[(int) $rule->id] ?? []),
            $rules,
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

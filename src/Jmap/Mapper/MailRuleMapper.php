<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Filter\FilterAstValidator;
use App\Domain\Filter\FilterVocabulary;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Jmap\Protocol\Exception\MethodException;
use App\Service\Rule\RuleActionExecutor;

/**
 * MailRule objects (#1121): the filters a person edits, as the Filters page
 * keeps them.
 *
 *   id              the rule's id
 *   name            what the list shows
 *   accountId       the account it runs on; null for every account. On a
 *                   shared mailbox's own rule, that mailbox.
 *   ofMailbox       a shared mailbox's own rule (#1016), run on its mail
 *                   instead of the person's. Set on create, then read only.
 *   runsOn          on a person's filter, the mailboxes it runs on (#1347):
 *                   account ids, each running a copy of it. Settable; a new
 *                   filter without it runs on every mailbox of the person's
 *                   own. Null on a mailbox's own rule.
 *   conditions      the stored FilterOperator/FilterCondition tree, `{}` for
 *                   every message. hasLabel/notLabel name a label id, as
 *                   Mailbox.labelId gives it.
 *   actions         a list of {type, …}: applyLabel, removeLabel and
 *                   moveToFolder carry `labelId`; fileInCategory carries
 *                   `inboxTabId`, an InboxTab id; saveToIntegration carries
 *                   `integrationId` and may carry `folder`.
 *   isEnabled       off is kept, not gone
 *   stopProcessing  no rule after this one is tried once it matched
 *   sortOrder       the order rules are tried in, ties by id; a mailbox's
 *                   own rules have an order of their own
 *   runState        idle, queued, running, completed or failed: the last
 *                   "apply to existing mail" (MailRule/run). Read only.
 *   runProcessed    messages acted on by that run so far. Read only.
 *
 * Ids are strings on the wire, as JMAP ids are, and numbers in storage.
 */
final class MailRuleMapper
{
    public const array PROPERTIES = [
        'name', 'accountId', 'ofMailbox', 'runsOn', 'conditions', 'actions', 'isEnabled', 'stopProcessing', 'sortOrder', 'runState', 'runProcessed',
    ];

    private const array LABEL_ACTIONS = [RuleActionExecutor::APPLY_LABEL, RuleActionExecutor::REMOVE_LABEL, RuleActionExecutor::MOVE_TO_FOLDER];

    private const array LABEL_CONDITIONS = ['hasLabel', 'notLabel'];

    /**
     * @param list<\App\Entity\Mail\Account> $runsOn the mailboxes a person's filter runs on
     *
     * @return array<string, mixed>
     */
    public function toJmap(MailRule $rule, array $runsOn = []): array
    {
        $idOf = static fn (mixed $labelId): ?string => is_int($labelId) ? (string) $labelId : null;

        $actions = [];

        foreach ($rule->actions as $action) {
            $type  = (string) ($action['type'] ?? '');
            $entry = ['type' => $type];

            if (true === in_array($type, self::LABEL_ACTIONS, true)) {
                $entry['labelId'] = $idOf($action['labelId'] ?? null);
            }

            if (RuleActionExecutor::FILE_IN_CATEGORY === $type) {
                $entry['inboxTabId'] = is_string($action['builtIn'] ?? null)
                    ? $action['builtIn']
                    : InboxTab::CUSTOM_PREFIX . (int) ($action['categoryId'] ?? 0);
            }

            if (RuleActionExecutor::SAVE_TO_INTEGRATION === $type) {
                $entry['integrationId'] = (string) ($action['integrationId'] ?? '');
                $entry['folder']        = $action['folder'] ?? null;
            }

            $actions[] = $entry;
        }

        return [
            'id'             => (string) $rule->id,
            'name'           => (string) $rule->name,
            'accountId'      => null === $rule->account?->id ? null : (string) $rule->account->id,
            'ofMailbox'      => $rule->ofMailbox,
            'runsOn'         => $rule->ofMailbox ? null : array_map(static fn ($account): string => (string) $account->id, $runsOn),
            'conditions'     => (object) $this->labelsIn($rule->conditions, $idOf),
            'actions'        => $actions,
            'isEnabled'      => $rule->isEnabled,
            'stopProcessing' => $rule->stopProcessing,
            'sortOrder'      => $rule->sortOrder,
            'runState'       => $rule->runState->value,
            'runProcessed'   => $rule->runProcessed,
        ];
    }

    /**
     * A client's condition tree as stored: label ids as numbers. The tree is
     * checked by FilterAstValidator afterwards; this only refuses a label the
     * rule may not name.
     *
     * @param array<int, true> $labelIds the labels the rule may name
     *
     * @return array<string, mixed>
     */
    public function conditionsFromJmap(mixed $conditions, array $labelIds): array
    {
        if (false === is_array($conditions) || (array_is_list($conditions) && [] !== $conditions)) {
            throw new MethodException('invalidProperties', '"conditions" must be an object: a FilterOperator or a FilterCondition, {} for every message.');
        }

        return $this->labelsIn($conditions, static function (mixed $id) use ($labelIds): int {
            $labelId = is_string($id) && 1 === preg_match('/^\d{1,9}$/', $id) ? (int) $id : null;

            if (null === $labelId || false === isset($labelIds[$labelId])) {
                throw new MethodException('invalidProperties', sprintf(
                    'hasLabel and notLabel take the id of a label this filter may name; "%s" is not.',
                    is_scalar($id) ? (string) $id : get_debug_type($id),
                ));
            }

            return $labelId;
        });
    }

    /**
     * A client's actions, as RuleActionSanitizer takes them: {type, labelId |
     * builtIn | categoryId | integrationId, folder}.
     *
     * @return list<array<string, mixed>>
     */
    public function actionsFromJmap(mixed $actions): array
    {
        if (false === is_array($actions) || false === array_is_list($actions) || [] === $actions) {
            throw new MethodException('invalidProperties', '"actions" must be a list of at least one action.');
        }

        $out = [];

        foreach ($actions as $index => $action) {
            if (false === is_array($action) || false === in_array($action['type'] ?? null, RuleActionExecutor::TYPES, true)) {
                throw new MethodException('invalidProperties', sprintf(
                    'Action %d needs a "type", one of: %s.',
                    $index,
                    implode(', ', RuleActionExecutor::TYPES),
                ));
            }

            $type  = $action['type'];
            $entry = ['type' => $type];

            if (true === in_array($type, self::LABEL_ACTIONS, true)) {
                $labelId          = (string) ($action['labelId'] ?? '');
                $entry['labelId'] = 1 === preg_match('/^\d{1,9}$/', $labelId) ? (int) $labelId : null;
            }

            if (RuleActionExecutor::FILE_IN_CATEGORY === $type) {
                $tab = (string) ($action['inboxTabId'] ?? '');

                if (null !== MessageCategory::tryFrom($tab)) {
                    $entry['builtIn'] = $tab;
                } elseif (1 === preg_match('/^' . preg_quote(InboxTab::CUSTOM_PREFIX, '/') . '(\d{1,9})$/', $tab, $match)) {
                    $entry['categoryId'] = (int) $match[1];
                }
            }

            if (RuleActionExecutor::SAVE_TO_INTEGRATION === $type) {
                $integrationId          = (string) ($action['integrationId'] ?? '');
                $entry['integrationId'] = 1 === preg_match('/^\d{1,9}$/', $integrationId) ? (int) $integrationId : null;
                $entry['folder']        = $action['folder'] ?? null;
            }

            $out[] = $entry;
        }

        return $out;
    }

    /**
     * The choices a client builds its editor from.
     *
     * @return array<string, mixed>
     */
    public static function capability(): array
    {
        return [
            'conditions'    => [
                'text'     => FilterVocabulary::TEXT_CONDITIONS,
                'sender'   => FilterVocabulary::SENDER_CONDITIONS,
                'pattern'  => FilterVocabulary::PATTERN_CONDITIONS,
                'header'   => FilterVocabulary::HEADER_CONDITIONS,
                'integer'  => array_values(array_diff(FilterVocabulary::INT_CONDITIONS, self::LABEL_CONDITIONS)),
                'label'    => self::LABEL_CONDITIONS,
                'date'     => FilterVocabulary::DATE_CONDITIONS,
                'boolean'  => FilterVocabulary::BOOL_CONDITIONS,
                'keyword'  => FilterVocabulary::KEYWORD_CONDITIONS,
            ],
            'keywords'      => FilterVocabulary::KEYWORDS,
            'operators'     => FilterVocabulary::OPERATORS,
            'actions'       => RuleActionExecutor::TYPES,
            'maxConditions' => FilterAstValidator::MAX_CONDITIONS,
            'maxDepth'      => FilterAstValidator::MAX_DEPTH,
        ];
    }

    /**
     * @param list<array<string, mixed>> $objects
     */
    public function state(array $objects): string
    {
        usort($objects, static fn (array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);

        return substr(hash('xxh128', json_encode($objects, JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * The tree with every hasLabel/notLabel value passed through $translate.
     * Anything else is copied as it is; depth is bounded so a hostile tree
     * cannot recurse without end before the validator sees it.
     *
     * @param array<mixed> $node
     *
     * @return array<string, mixed>
     */
    private function labelsIn(array $node, callable $translate, int $depth = 0): array
    {
        if ($depth > FilterAstValidator::MAX_DEPTH + 1) {
            throw new MethodException('invalidProperties', sprintf('Filter nesting is deeper than %d levels.', FilterAstValidator::MAX_DEPTH));
        }

        $out = [];

        foreach ($node as $key => $value) {
            $key = (string) $key;

            if ('conditions' === $key && is_array($value) && array_key_exists('operator', $node)) {
                $out[$key] = array_map(
                    fn (mixed $child): mixed => is_array($child) ? $this->labelsIn($child, $translate, $depth + 1) : $child,
                    array_values($value),
                );

                continue;
            }

            $out[$key] = true === in_array($key, self::LABEL_CONDITIONS, true) ? $translate($value) : $value;
        }

        return $out;
    }
}

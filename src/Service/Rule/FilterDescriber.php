<?php

declare(strict_types=1);

namespace App\Service\Rule;

use App\Domain\Filter\FilterVocabulary;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Restates a rule in plain language: "If Subject contains invoice → Apply
 * label Receipts".
 *
 * Reading a filter back in words is how someone catches an AND that should
 * have been an OR — the tree looks equally correct either way. So the sentence
 * appears in two places, the rule list and live in the editor, and both come
 * from here.
 *
 * Deliberately server-side only. The editor used to build its own sentence in
 * JavaScript, which meant two implementations of "what this rule says" that
 * could drift apart — the same trap the filter engines fell into. The editor
 * now takes the sentence from the preview response it was already fetching for
 * the match count, so there is one describer and it is translated properly.
 *
 * Resettable: the name caches below are per request. FrankenPHP keeps this
 * service alive between requests, and a label renamed in one would otherwise
 * be described by its old name for the life of the worker.
 */
final class FilterDescriber implements ResetInterface
{
    /** @var array<int, array<int,string>> userId => (labelId => full name) */
    private array $labelNames = [];

    /** @var array<int, array<int,string>> accountId => (labelId => full name), a shared mailbox's own (#1014) */
    private array $mailboxLabelNames = [];

    /** The account the rule being described is for, while it is described. */
    private ?Account $account = null;

    /** @var array<int, array<int,string>> userId => (integrationId => name) */
    private array $integrationNames = [];

    /** @var array<string, array<int,string>> user identifier => (categoryId => name) */
    private array $categoryNames = [];

    /** Whose labels the sentence currently being built may name. */
    private ?UserInterface $subject = null;

    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly LabelRepository       $labelRepository,
        private readonly IntegrationRepository $integrationRepository,
        private readonly InboxCategoryRepository $categoryRepository,
    ) {}

    public function reset(): void
    {
        $this->labelNames       = [];
        $this->mailboxLabelNames = [];
        $this->account          = null;
        $this->integrationNames = [];
        $this->categoryNames    = [];
        $this->subject          = null;
    }

    public function describeRule(MailRule $rule): string
    {
        return $this->describe($rule->conditions, $rule->actions, $rule->actingUser, $rule->account);
    }

    /**
     * The user is required, not inferred: label names are resolved for the
     * sentence, and resolving them globally would let one user's rule render
     * another user's label name.
     *
     * The account matters to the sentence, not just to the engine. A rule with
     * no conditions read "If this is any message → …" whatever it was scoped
     * to, which is the one case where the scope is the entire filter — the
     * sentence claimed the whole mailbox while the rule meant one account.
     *
     * @param array<string,mixed>       $conditions
     * @param list<array<string,mixed>> $actions
     */
    public function describe(
        array $conditions,
        array $actions,
        ?UserInterface $user,
        ?Account $account = null,
    ): string {
        $this->subject = $user;
        $this->account = $account;

        $when = $this->scope($this->node($conditions), $conditions, $account);
        $then = [];

        foreach ($actions as $action) {
            $described = $this->action($action);

            if (null !== $described) {
                $then[] = $described;
            }
        }

        if (0 === count($then)) {
            return $this->translator->trans('settings.filters.summary.no_actions', ['%conditions%' => $when]);
        }

        return $this->translator->trans('settings.filters.summary.full', [
            '%conditions%' => $when,
            '%actions%' => implode(', ', $then),
        ]);
    }

    /**
     * Adds "in <account>" to the condition half, where there is an account.
     *
     * Two phrasings rather than one, because with no conditions the account is
     * the whole subject of the sentence — "every message in x@example.com" —
     * while alongside conditions it is a clause narrowing them.
     *
     * @param array<string,mixed> $conditions
     */
    private function scope(string $when, array $conditions, ?Account $account): string
    {
        if (null === $account) {
            return $when;
        }

        $address = (string) ($account->email ?? $account->username ?? '');

        if ('' === $address) {
            return $when;
        }

        return $this->translator->trans(
            0 === count($conditions)
                ? 'settings.filters.summary.every_message_in'
                : 'settings.filters.summary.in_account',
            ['%conditions%' => $when, '%account%' => $address],
        );
    }

    /**
     * @param array<string,mixed> $node
     */
    private function node(array $node): string
    {
        // No conditions: the rule acts on everything it is scoped to. Said in
        // words rather than left blank, because "If → Apply label Receipts"
        // reads as a rule with a piece missing rather than a deliberate one.
        if (0 === count($node)) {
            return $this->translator->trans('settings.filters.summary.every_message');
        }

        if (true === array_key_exists('operator', $node)) {
            return $this->operator($node);
        }

        $parts = [];

        foreach ($node as $property => $value) {
            $parts[] = $this->condition((string) $property, $value);
        }

        // A condition object is an implicit AND of its properties.
        return implode(' ' . $this->translator->trans('settings.filters.join.and') . ' ', $parts);
    }

    /**
     * @param array<string,mixed> $node
     */
    private function operator(array $node): string
    {
        $conditions = $node['conditions'] ?? [];

        if (false === is_array($conditions)) {
            return '';
        }

        $parts = [];

        foreach ($conditions as $child) {
            if (true === is_array($child)) {
                $parts[] = $this->node($child);
            }
        }

        if ('NOT' === ($node['operator'] ?? null)) {
            // Spelled out, because NOT over several conditions means "none of"
            // and reads to most people as "not all of".
            return $this->translator->trans('settings.filters.join.none', [
                '%list%' => implode(' ' . $this->translator->trans('settings.filters.join.or') . ' ', $parts),
            ]);
        }

        $joiner = 'OR' === ($node['operator'] ?? null)
            ? $this->translator->trans('settings.filters.join.or')
            : $this->translator->trans('settings.filters.join.and');

        $joined = implode(' ' . $joiner . ' ', $parts);

        // Parenthesise only where it changes the reading — a single child needs
        // no brackets and adding them makes the sentence harder, not clearer.
        return count($parts) > 1 ? '(' . $joined . ')' : $joined;
    }

    private function condition(string $property, mixed $value): string
    {
        // A header condition carries the header's name as well as the value,
        // so it is a sentence of its own rather than "label value": "Header
        // Delivered-To contains alias@", "Has a List-Id header" (#903). The
        // name is said as it was typed, not as it is stored.
        if (true === in_array($property, FilterVocabulary::HEADER_CONDITIONS, true) && true === is_array($value)) {
            $name = is_string($value[0] ?? null) ? $value[0] : '';
            $text = $value[1] ?? null;

            if (false === is_string($text)) {
                return $this->translator->trans('settings.filters.summary.header_present', ['%name%' => $name]);
            }

            return $this->translator->trans(
                'headerPattern' === $property
                    ? 'settings.filters.summary.header_matches'
                    : 'settings.filters.summary.header_contains',
                ['%name%' => $name, '%value%' => $text],
            );
        }

        $label = $this->translator->trans('settings.filters.field.' . $property);

        if (true === in_array($property, ['hasLabel', 'notLabel'], true)) {
            return $label . ' ' . $this->labelName($value);
        }

        if (true === in_array($property, FilterVocabulary::KEYWORD_CONDITIONS, true)) {
            return $label . ' ' . $this->translator->trans(
                'settings.filters.keyword.' . ltrim((string) $value, '$'),
            );
        }

        if (true === in_array($property, FilterVocabulary::BOOL_CONDITIONS, true)) {
            return $label . ' ' . $this->translator->trans(
                true === $value ? 'settings.filters.yes' : 'settings.filters.no',
            );
        }

        return trim($label . ' ' . (is_scalar($value) ? (string) $value : ''));
    }

    /**
     * @param array<string,mixed> $action
     */
    private function action(array $action): ?string
    {
        $type = (string) ($action['type'] ?? '');

        if ('' === $type) {
            return null;
        }

        $described = $this->translator->trans('settings.filters.action.' . $type);

        if (true === array_key_exists('labelId', $action)) {
            return $described . ' ' . $this->labelName($action['labelId']);
        }

        if (true === is_string($action['builtIn'] ?? null)) {
            return $described . ' ' . $this->translator->trans('tabs.' . $action['builtIn']);
        }

        if (true === array_key_exists('categoryId', $action)) {
            return $described . ' ' . $this->categoryName($action['categoryId']);
        }

        if (true === array_key_exists('integrationId', $action)) {
            $described .= ' ' . $this->integrationName($action['integrationId']);

            // Where inside the connection matters as much as which connection:
            // two rules saving to the same Nextcloud read identically without
            // it, and the whole point of choosing a folder is that they should
            // not. The folder's own id is what is said, because that is all the
            // rule stores — for the services whose ids are paths it is the path
            // itself, and for the rest it is at least the thing the upload will
            // be handed rather than a remembered name that may since have been
            // renamed out from under it.
            $folder = $action['folder'] ?? null;

            if (true === is_string($folder) && '' !== trim($folder)) {
                return $this->translator->trans('settings.filters.summary.into_folder', [
                    '%action%' => $described,
                    '%folder%' => trim($folder),
                ]);
            }

            return $described;
        }

        return $described;
    }

    /**
     * Named the same way labels are, and missing the same way: a connection
     * disconnected out from under a rule reads as missing rather than as a
     * bare id.
     */
    private function integrationName(mixed $id): string
    {
        if (null === $this->subject || false === is_int($id)) {
            return $this->translator->trans('settings.filters.integration_missing');
        }

        $userId = (int) $this->subject->id;

        if (false === array_key_exists($userId, $this->integrationNames)) {
            $map = [];

            foreach ($this->integrationRepository->findForUserOrdered($this->subject) as $integration) {
                $map[(int) $integration->id] = $integration->name;
            }

            $this->integrationNames[$userId] = $map;
        }

        return $this->integrationNames[$userId][$id]
            ?? $this->translator->trans('settings.filters.integration_missing');
    }

    /**
     * A category named the way a label is, and missing the same way: removed out
     * from under a rule it reads as missing rather than as a bare id.
     */
    private function categoryName(mixed $id): string
    {
        $missing = $this->translator->trans('settings.filters.category_missing');

        if (null === $this->subject) {
            return $missing;
        }

        // Keyed by the user identifier rather than by an id: all that is known
        // here is a UserInterface, which has no id to read.
        $userId = $this->subject->getUserIdentifier();

        if (false === array_key_exists($userId, $this->categoryNames)) {
            $map = [];

            foreach ($this->categoryRepository->findForUserOrdered($this->subject) as $category) {
                $map[(int) $category->id] = $category->name;
            }

            $this->categoryNames[$userId] = $map;
        }

        return $this->categoryNames[$userId][(int) $id] ?? $missing;
    }

    private function labelName(mixed $id): string
    {
        $missing = $this->translator->trans('settings.filters.label_missing');

        if (null === $this->subject) {
            return $missing;
        }

        $userId = (int) $this->subject->id;

        if (false === array_key_exists($userId, $this->labelNames)) {
            $map = [];

            foreach ($this->labelRepository->findForUser($this->subject) as $label) {
                $map[(int) $label->id] = (string) $label->fullName;
            }

            $this->labelNames[$userId] = $map;
        }

        // A shared mailbox's own label, which its rules name (#1016).
        $mailbox = true === $this->account?->ownsLabels ? $this->account : null;

        if (null !== $mailbox && false === isset($this->labelNames[$userId][(int) $id])) {
            $accountId = (int) $mailbox->id;

            if (false === array_key_exists($accountId, $this->mailboxLabelNames)) {
                $this->mailboxLabelNames[$accountId] = [];

                foreach ($this->labelRepository->findForAccountTreeOrdered($mailbox) as $label) {
                    $this->mailboxLabelNames[$accountId][(int) $label->id] = (string) $label->fullName;
                }
            }

            if (isset($this->mailboxLabelNames[$accountId][(int) $id])) {
                return $this->mailboxLabelNames[$accountId][(int) $id];
            }
        }

        // A label deleted out from under a rule: name it as missing rather than
        // rendering a bare id, which would read as nonsense.
        return $this->labelNames[$userId][(int) $id] ?? $missing;
    }
}

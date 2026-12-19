<?php

declare(strict_types=1);

namespace App\Service\Rule;

use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Security\Voter\LabelVoter;
use App\Security\Voter\OwnershipVoter;
use Symfony\Component\Security\Core\Authorization\UserAuthorizationCheckerInterface;

/**
 * The actions of a person's own rule, as they may be stored.
 *
 * One implementation for the settings page and for MailRule/set (#1121), so a
 * filter written on a phone is held to exactly what one written in the browser
 * is. Asked for a given user rather than the request's token: a JMAP method
 * acts for JmapContext::$user.
 *
 * Unlike conditions — which are rejected loudly, because a dropped condition
 * silently widens a rule — a malformed action can only ever be a client bug,
 * and dropping it is the conservative outcome. A caller that would rather
 * refuse compares the counts.
 */
final readonly class RuleActionSanitizer
{
    public function __construct(
        private LabelRepository                   $labelRepository,
        private InboxCategoryRepository           $categoryRepository,
        private IntegrationRepository             $integrationRepository,
        private UserAuthorizationCheckerInterface $authorization,
    ) {
    }

    /**
     * Keep only well-formed actions of a known type, naming only what $user
     * may use.
     *
     * @param array<mixed> $actions
     *
     * @return list<array<string,mixed>>
     */
    public function personal(array $actions, User $user): array
    {
        $clean = [];

        foreach ($actions as $action) {
            if (false === is_array($action)) {
                continue;
            }

            $entry = $this->one($action, $user);

            if (null !== $entry) {
                $clean[] = $entry;
            }
        }

        return $clean;
    }

    /**
     * The actions of a shared mailbox's own rule (#1016): a label of the
     * mailbox's, or one of its owner's system labels; a category or connection
     * only the owner may add, and one the rule already carries is kept as it
     * is. An organisation mailbox's own tabs (#1112) are its holders' to file
     * into.
     *
     * @param array<mixed> $actions
     *
     * @return list<array<string,mixed>>
     */
    public function mailbox(array $actions, Account $mailbox, User $user, ?MailRule $rule = null): array
    {
        $clean = [];

        foreach ($actions as $action) {
            $type = is_array($action) ? (string) ($action['type'] ?? '') : '';

            if (false === is_array($action) || false === in_array($type, RuleActionExecutor::TYPES, true)) {
                continue;
            }

            $entry = $this->mailboxOne($action, $type, $mailbox, $user, $rule);

            if (null !== $entry) {
                $clean[] = $entry;
            }
        }

        return $clean;
    }

    /**
     * @param array<mixed> $action
     *
     * @return array<string, mixed>|null
     */
    private function mailboxOne(array $action, string $type, Account $mailbox, User $user, ?MailRule $rule): ?array
    {
        if (true === in_array($type, [RuleActionExecutor::APPLY_LABEL, RuleActionExecutor::REMOVE_LABEL, RuleActionExecutor::MOVE_TO_FOLDER], true)) {
            $label = is_int($action['labelId'] ?? null) ? $this->labelRepository->find($action['labelId']) : null;

            if (null === $label || ($label->account !== $mailbox && (null === $label->role || $label->usr !== $mailbox->usr))) {
                return null;
            }

            return ['type' => $type, 'labelId' => $label->id];
        }

        if (false === in_array($type, [RuleActionExecutor::FILE_IN_CATEGORY, RuleActionExecutor::SAVE_TO_INTEGRATION], true)) {
            return ['type' => $type];
        }

        if ($mailbox->usr?->id === $user->id) {
            return $this->one($action, $user);
        }

        if (RuleActionExecutor::FILE_IN_CATEGORY === $type && true === $mailbox->isOrganisation) {
            if (is_string($action['builtIn'] ?? null)) {
                $builtIn = MessageCategory::tryFrom($action['builtIn']);

                return null === $builtIn ? null : ['type' => $type, 'builtIn' => $builtIn->value];
            }

            $category = is_int($action['categoryId'] ?? null) ? $this->categoryRepository->find($action['categoryId']) : null;

            return null === $category || null === $mailbox->usr || $category->usr !== $mailbox->usr
                ? null
                : ['type' => $type, 'categoryId' => $category->id];
        }

        foreach (null === $rule ? [] : $rule->actions as $carried) {
            if (is_array($carried) && ($carried['type'] ?? null) === $type
                && ($carried['categoryId'] ?? null) === ($action['categoryId'] ?? null)
                && ($carried['builtIn'] ?? null) === ($action['builtIn'] ?? null)
                && ($carried['integrationId'] ?? null) === ($action['integrationId'] ?? null)) {
                return $carried;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $action
     *
     * @return array<string,mixed>|null
     */
    private function one(array $action, User $user): ?array
    {
        $type = (string) ($action['type'] ?? '');

        if (false === in_array($type, RuleActionExecutor::TYPES, true)) {
            return null;
        }

        $entry = ['type' => $type];

        if (true === in_array($type, [RuleActionExecutor::APPLY_LABEL, RuleActionExecutor::REMOVE_LABEL, RuleActionExecutor::MOVE_TO_FOLDER], true)) {
            $labelId = $action['labelId'] ?? null;
            $label   = is_int($labelId) ? $this->labelRepository->find($labelId) : null;

            if (null === $label || false === $this->authorization->isGrantedForUser($user, LabelVoter::SEE, $label)) {
                return null;
            }

            $entry['labelId'] = $labelId;
        }

        if (RuleActionExecutor::FILE_IN_CATEGORY === $type && true === is_string($action['builtIn'] ?? null)) {
            // One of the five built-in tabs: nothing to own, only a name to
            // recognise.
            $builtIn = MessageCategory::tryFrom($action['builtIn']);

            if (null === $builtIn) {
                return null;
            }

            $entry['builtIn'] = $builtIn->value;
        } elseif (RuleActionExecutor::FILE_IN_CATEGORY === $type) {
            $categoryId = $action['categoryId'] ?? null;
            // Same ownership check as labels and integrations: an id from
            // another person's categories must not be storable, although
            // RuleCategoryFiler checks it again at run time.
            $category = is_int($categoryId) ? $this->categoryRepository->find($categoryId) : null;

            if (null === $category || false === $this->authorization->isGrantedForUser($user, OwnershipVoter::OWN, $category)) {
                return null;
            }

            $entry['categoryId'] = $categoryId;
        }

        if (RuleActionExecutor::SAVE_TO_INTEGRATION === $type) {
            $integrationId = $action['integrationId'] ?? null;
            // An action is user input, and an id from another user's account
            // must not be storable even though the executor re-checks it at
            // run time.
            $integration = is_int($integrationId) ? $this->integrationRepository->find($integrationId) : null;

            if (null === $integration || false === $this->authorization->isGrantedForUser($user, OwnershipVoter::OWN, $integration)) {
                return null;
            }

            $entry['integrationId'] = $integrationId;

            $folder = $action['folder'] ?? null;

            if (true === is_string($folder) && '' !== trim($folder)) {
                $entry['folder'] = trim($folder);
            }
        }

        return $entry;
    }
}

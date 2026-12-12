<?php

declare(strict_types=1);

namespace App\Service\Rule;

use App\Domain\Enum\Mail\MessageCategory;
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

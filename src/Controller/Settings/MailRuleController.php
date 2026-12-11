<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Integration\Capability;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\RuleRunState;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Filter\FilterAstValidator;
use App\Domain\Filter\InvalidFilterException;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\ApplyMailRuleMessage;
use App\Jmap\Query\EmailFilterCompiler;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Repository\Mail\Message\MessageFilterRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Security\Policy\RequiresFeature;
use App\Security\Voter\LabelVoter;
use App\Security\Voter\OwnershipVoter;
use App\Service\Rule\FilterDescriber;
use App\Service\Rule\MailboxRuleScopes;
use App\Service\Rule\RuleActionExecutor;
use App\Service\Rule\RuleBuiltinTabReleaser;
use App\Service\Rule\RuleDraftFromMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Mail rules, in settings.
 *
 * The condition tree arrives as JSON in a hidden field rather than through a
 * Symfony form: the shape is recursive and its depth is decided by the person
 * building it, which a form tree models badly. FilterAstValidator is what makes
 * that safe — the JSON is validated against the rule vocabulary before it is
 * stored, and it feeds a SQL compiler, so it is never trusted as submitted.
 *
 * The editor renders into its own Turbo Frame beside the list, so opening a
 * rule does not lose the list's scroll position.
 */
#[Route('/settings/filters', name: 'app_settings_filters_')]
#[IsGranted('IS_AUTHENTICATED')]
#[RequiresFeature(PolicyKey::Rules)]
final class MailRuleController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly MailRuleRepository     $ruleRepository,
        private readonly MessageRepository      $messageRepository,
        private readonly MessageFilterRepository $messageFilterRepository,
        private readonly LabelRepository        $labelRepository,
        private readonly IntegrationRepository  $integrationRepository,
        private readonly AccountRepository      $accountRepository,
        private readonly InboxCategoryRepository $categoryRepository,
        private readonly FilterAstValidator     $validator,
        private readonly EmailFilterCompiler    $compiler,
        private readonly RuleActionExecutor     $executor,
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface    $bus,
        private readonly FilterDescriber        $describer,
        private readonly RuleDraftFromMessage   $draftFromMessage,
        private readonly RuleBuiltinTabReleaser $builtinTabs,
        private readonly MailboxRuleScopes      $mailboxes,
    ) {}

    /**
     * A blank editor, or — with `?message=` — one already holding that
     * message's sender, which is what "Create a filter from this message"
     * opens. See RuleDraftFromMessage.
     */
    #[Route('/new', name: 'new', methods: ['GET'])]
    public function new(Request $request): Response
    {
        $messageId = $request->query->getInt('message');

        // A new rule of a shared mailbox's own (#1016), from its section.
        if ($request->query->has('mailbox')) {
            $mailbox = $this->mailboxFrom($request->query->get('mailbox'));

            if (null === $mailbox) {
                throw $this->createAccessDeniedException();
            }

            $rule          = new MailRule();
            $rule->account = $mailbox;

            return $this->editor($rule, mailbox: $mailbox);
        }

        if (0 === $messageId) {
            return $this->editor(new MailRule());
        }

        $message = $this->messageRepository->find($messageId);

        if (null === $message) {
            throw $this->createNotFoundException();
        }

        // Somebody else's message must not even lend its sender to the form.
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $message);

        return $this->editor($this->draftFromMessage->draft($message));
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET'])]
    public function edit(MailRule $rule): Response
    {
        $this->assertMayEdit($rule);

        return $this->editor($rule, mailbox: $rule->ofMailbox ? $rule->account : null);
    }

    /**
     * The rule list on its own, for the frame's src and for reload() while a
     * run is walking the mailbox.
     */
    #[Route('/list', name: 'list', methods: ['GET'])]
    public function list(): Response
    {
        return $this->render('settings/filters/_list_frame.html.twig', [
            'rules' => $this->ruleRepository->findForUserOrdered($this->getUser()),
            'labels' => $this->labelRepository->findForUserTreeOrdered($this->getUser()),
            'mailboxRuleSections' => $this->mailboxes->sections($this->user()),
        ]);
    }

    /**
     * Rewrite execution order.
     *
     * Order is not cosmetic here the way account order is: combined with
     * stopProcessing it decides which rule wins, so this is CSRF-checked like
     * every other mutation on this page.
     */
    #[Route('/reorder', name: 'reorder', methods: ['POST'])]
    public function reorder(Request $request): JsonResponse
    {
        $this->assertCsrf($request, 'mail_rule_reorder');

        $payload = $request->toArray();
        $ids     = $payload['ids'] ?? null;

        if (false === is_array($ids)) {
            return $this->json(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        // A shared mailbox's own rules have an order of their own (#1016).
        $owner = $this->getUser();

        $mailboxId = $payload['mailbox'] ?? $request->query->get('mailbox');

        if (null !== $mailboxId) {
            $owner = $this->mailboxFrom((string) $mailboxId);

            if (null === $owner) {
                throw $this->createAccessDeniedException();
            }
        }

        $this->ruleRepository->applyOrder(
            $owner,
            array_values(array_filter(array_map('intval', $ids))),
        );
        $this->em->flush();

        return $this->json(['ok' => true]);
    }

    /** Closes the editor frame without saving. */
    #[Route('/cancel', name: 'cancel', methods: ['GET'])]
    public function cancel(): Response
    {
        return $this->render('settings/filters/_editor_empty.html.twig');
    }

    #[Route('/save', name: 'save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        $this->assertCsrf($request, 'mail_rule_save');

        $id = (string) $request->request->get('id', '');
        $rule = '' === $id ? new MailRule() : $this->ruleRepository->find((int) $id);

        if (null === $rule) {
            throw $this->createNotFoundException();
        }

        if (null !== $rule->id) {
            $this->assertMayEdit($rule);
        }

        // A saved rule keeps whose it is; a new one is a shared mailbox's own
        // (#1016) when the account picked is a mailbox whose rules this person
        // edits, and a personal rule otherwise.
        $mailbox = null !== $rule->id
            ? ($rule->ofMailbox ? $rule->account : null)
            : $this->mailboxFrom($request->request->get('account'));

        $name = trim((string) $request->request->get('name', ''));
        $conditions = $this->decode($request->request->get('conditions'));
        $actions = $this->decode($request->request->get('actions'));

        $errors = [];

        if ('' === $name) {
            $errors[] = 'settings.filters.error.name_required';
        }

        try {
            $this->validator->validate($conditions);
        } catch (InvalidFilterException $e) {
            $errors[] = $e->getMessage();
        }

        $actions = $this->sanitizeActions($actions, $mailbox, $rule);

        if (0 === count($actions)) {
            $errors[] = 'settings.filters.error.action_required';
        }

        if (count($errors) > 0) {
            // 422 so Turbo renders the response instead of treating it as a
            // successful navigation — the same reason LabelController does it.
            return $this->editor($rule, $errors, $request, Response::HTTP_UNPROCESSABLE_ENTITY, $mailbox);
        }

        $rule->usr = null === $mailbox ? $this->user() : null;
        $rule->name = $name;
        $rule->account = $mailbox ?? $this->resolveAccount($request->request->get('account'));
        $rule->conditions = $conditions;
        $rule->actions = $actions;
        $rule->isEnabled = '1' === (string) $request->request->get('isEnabled', '1');
        $rule->stopProcessing = '1' === (string) $request->request->get('stopProcessing', '0');

        if (null === $rule->id) {
            $rule->sortOrder = $this->ruleRepository->nextSortOrder($mailbox ?? $this->getUser());
            $this->em->persist($rule);
        }

        $this->em->flush();

        // A filter that no longer files into the built-in tab it did lets go
        // of the mail it put there (#762). Nothing to let go of for a new one.
        $this->builtinTabs->releaseChanged($rule);

        return $this->listStream('settings.filters.saved');
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, MailRule $rule): Response
    {
        $this->assertMayEdit($rule);
        $this->assertCsrf($request, 'mail_rule_delete' . $rule->id);

        // Before the delete, while the mail still names the filter (#762).
        $this->builtinTabs->releaseDeleted($rule);

        $this->em->remove($rule);
        $this->em->flush();

        return $this->listStream('settings.filters.deleted');
    }

    #[Route('/{id}/toggle', name: 'toggle', methods: ['POST'])]
    public function toggle(Request $request, MailRule $rule): Response
    {
        $this->assertMayEdit($rule);
        $this->assertCsrf($request, 'mail_rule_toggle' . $rule->id);

        $rule->isEnabled = false === $rule->isEnabled;
        $this->em->flush();

        return $this->listStream(null);
    }

    /**
     * Live "how many messages would this catch" while the rule is being
     * written. Answering as the author types is what turns a filter from
     * something you write and hope about into something you can see.
     */
    #[Route('/preview', name: 'preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $payload = $request->toArray();
        $conditions = $payload['conditions'] ?? null;

        if (false === is_array($conditions)) {
            return $this->json(['ok' => false, 'error' => 'Invalid conditions.']);
        }

        // Read once and used twice: the count and the sentence under it have
        // to be describing the same rule.
        $mailbox = $this->mailboxFrom($payload['account'] ?? null);
        $account = $mailbox ?? $this->resolveAccount($payload['account'] ?? null);
        // A mailbox's rule counts and reads in its owner's terms (#1016).
        $subject = null !== $mailbox ? $mailbox->usr : $this->getUser();

        try {
            $this->validator->validate($conditions);
            // Scoped to the account the rule is being written for: it only
            // ever acts there, and counting every account would be most wrong
            // exactly where it matters most — a rule with no conditions.
            $result = $this->messageFilterRepository->countMatchingForUser(
                $subject,
                $this->compiler->compile($conditions),
                account: $account,
            );
        } catch (InvalidFilterException $e) {
            return $this->json(['ok' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable) {
            return $this->json(['ok' => false, 'error' => 'That filter could not be evaluated.']);
        }

        return $this->json([
            'ok' => true,
            'count' => $result['count'],
            'capped' => $result['capped'],
            // Described here rather than in the browser: one implementation of
            // "what this rule says", properly translated.
            'description' => $this->describer->describe(
                $conditions,
                is_array($payload['actions'] ?? null) ? $payload['actions'] : [],
                $subject,
                // The same account the count is scoped to, so the sentence and
                // the number under it cannot describe different rules.
                $account,
            ),
        ]);
    }

    /**
     * Apply an existing rule to mail that arrived before it did.
     *
     * Queued, not run here: this has to reach every matching message, which
     * over a real mailbox is far more than a request should attempt. The rule
     * row carries the progress so the answer to "is it done?" survives a
     * reload — see ApplyMailRuleHandler.
     */
    #[Route('/{id}/run', name: 'run', methods: ['POST'])]
    public function run(Request $request, MailRule $rule): Response
    {
        $this->assertMayEdit($rule);
        $this->assertCsrf($request, 'mail_rule_run' . $rule->id);

        // Re-running while a run is in flight would double-count progress and
        // race the handler's writes.
        if (true === $rule->runState->isBusy()) {
            return $this->listStream('settings.filters.already_running');
        }

        $rule->runState = RuleRunState::Queued;
        $rule->runProcessed = 0;
        $rule->runStartedAt = null;
        $rule->runFinishedAt = null;
        $this->em->flush();

        $this->bus->dispatch(new ApplyMailRuleMessage((int) $rule->id));

        return $this->listStream('settings.filters.queued');
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * @param list<string> $errors
     */
    private function editor(MailRule $rule, array $errors = [], ?Request $request = null, int $status = Response::HTTP_OK, ?Account $mailbox = null): Response
    {
        $user = $this->user();

        // A shared mailbox's own rule (#1016) names the mailbox's labels, and
        // its owner's categories and connections, which only the owner may
        // add (the inbox tabs stay theirs).
        //
        // An organisation mailbox's tabs are the mailbox's (#1112): those who
        // may edit its rules file into them, the built-ins and its own.
        $personal     = null === $mailbox || $mailbox->usr === $user;
        $organisation = null !== $mailbox && null !== $mailbox->usr && true === $mailbox->isOrganisation;
        $categories   = match (true) {
            $personal     => $this->categoryRepository->findForUserOrdered($user),
            $organisation => $this->categoryRepository->findForUserOrdered($mailbox->usr),
            default       => [],
        };
        $sorting    = (null !== $mailbox && null !== $mailbox->usr ? $mailbox->usr : $user)->categorySorting;

        return $this->render('settings/filters/_editor.html.twig', [
            'rule' => $rule,
            'errors' => $errors,
            // On a rejected save, re-render what was typed rather than what is
            // stored — losing a half-built tree to a missing name is the
            // fastest way to make someone stop trusting the editor.
            'submittedName' => $request?->request->get('name'),
            'submittedConditions' => $request?->request->get('conditions'),
            'submittedActions' => $request?->request->get('actions'),
            'labels' => null === $mailbox ? $this->labelRepository->findForUserTreeOrdered($user) : $this->mailboxes->labelsFor($mailbox),
            'mailbox' => $mailbox,
            // The user's own arrangement, as everywhere else mail accounts are
            // offered to pick from — see findActiveForUserOrdered(). Not a
            // mailbox that owns its rules: a personal rule does not run there.
            'accounts' => null !== $mailbox ? [$mailbox] : array_values(array_filter(
                $this->accountRepository->findForUserOrdered($user),
                static fn (Account $account): bool => false === $account->ownsLabels,
            )),
            'actionTypes' => $this->offeredActionTypes($rule, $categories, $sorting->tabs, $personal, $organisation),
            // The built-in tabs "File in category" can file into, keyed the way
            // InboxTab keys them and named by the template through `tabs.*`.
            // All five, each saying whether the reader switched it off: the
            // editor offers only the ones that are on — mail filed into one
            // that is off lands in Primary — but keeps a stored one listed.
            'builtInCategories' => array_map(
                static fn (MessageCategory $category): array => [
                    'key' => $category->value,
                    'off' => $sorting->isSwitchedOff($category),
                ],
                MessageCategory::cases(),
            ),
            // What "File in category" can file into, as the editor needs it to
            // draw the choice: id and name, nothing else.
            'categories' => array_map(
                static fn ($category): array => ['id' => $category->id, 'name' => $category->name],
                $categories,
            ),
            // Upload-capable only: a rule cannot save an attachment to a
            // service that can only be read from.
            'integrations' => true === $personal ? $this->integrationRepository->findSupportingForUser(
                $user,
                Capability::Upload,
            ) : [],
        ], new Response(status: $status));
    }

    /**
     * The action types the editor's dropdown offers.
     *
     * "File in category" is left out for somebody with the inbox tabs switched
     * off and no category of their own: there is no tab for it to file into
     * that they would ever see. It stays in when the rule being edited already carries one — the category
     * may have been deleted since, and a dropdown that no longer lists the
     * action's own type would show some other action while the form went on
     * submitting this one.
     *
     * @param list<\App\Entity\Mail\InboxCategory> $categories
     *
     * @return list<string>
     */
    private function offeredActionTypes(MailRule $rule, array $categories, bool $tabs, bool $personal = true, bool $organisation = false): array
    {
        $carriesOne = [] !== array_filter(
            $rule->actions,
            static fn (mixed $action): bool => true === is_array($action)
                && RuleActionExecutor::FILE_IN_CATEGORY === ($action['type'] ?? null),
        );

        // A member editing a mailbox's rule (#1016): the owner's categories
        // and connections are not theirs to add, but one the rule carries
        // stays listed, for the reason below.
        //
        // An organisation mailbox's tabs are its own (#1112), so filing into
        // them is offered there; connections still are nobody's to add.
        if (false === $personal) {
            $carried = array_map(static fn (mixed $action): mixed => is_array($action) ? ($action['type'] ?? null) : null, $rule->actions);
            $closed  = true === $organisation && (true === $tabs || [] !== $categories)
                ? [RuleActionExecutor::SAVE_TO_INTEGRATION]
                : [RuleActionExecutor::FILE_IN_CATEGORY, RuleActionExecutor::SAVE_TO_INTEGRATION];

            return array_values(array_filter(
                RuleActionExecutor::TYPES,
                static fn (string $type): bool => false === in_array($type, $closed, true)
                    || true === in_array($type, $carried, true),
            ));
        }

        if (true === $tabs || [] !== $categories || true === $carriesOne) {
            return RuleActionExecutor::TYPES;
        }

        return array_values(array_diff(RuleActionExecutor::TYPES, [RuleActionExecutor::FILE_IN_CATEGORY]));
    }

    private function listStream(?string $toastMessage): Response
    {
        return $this->render('settings/filters/_saved.stream.html.twig', [
            'toastMessage' => $toastMessage,
            'rules' => $this->ruleRepository->findForUserOrdered($this->getUser()),
            'labels' => $this->labelRepository->findForUserTreeOrdered($this->getUser()),
            'mailboxRuleSections' => $this->mailboxes->sections($this->user()),
        ], new Response(headers: ['Content-Type' => 'text/vnd.turbo-stream.html']));
    }

    /**
     * @return array<string,mixed>
     */
    private function decode(mixed $raw): array
    {
        if (false === is_string($raw) || '' === $raw) {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return true === is_array($decoded) ? $decoded : [];
    }

    /**
     * Keep only well-formed actions of a known type. Unlike conditions — which
     * are rejected loudly, because a dropped condition silently widens a rule —
     * a malformed action can only ever be a client bug, and dropping it is the
     * conservative outcome.
     *
     * @param array<mixed> $actions
     *
     * @return list<array<string,mixed>>
     */
    private function sanitizeActions(array $actions, ?Account $mailbox = null, ?MailRule $rule = null): array
    {
        $clean = [];

        foreach ($actions as $action) {
            if (false === is_array($action)) {
                continue;
            }

            $type = (string) ($action['type'] ?? '');

            if (false === in_array($type, RuleActionExecutor::TYPES, true)) {
                continue;
            }

            // A mailbox's own rule (#1016) is checked against the mailbox.
            if (null !== $mailbox) {
                $entry = $this->mailboxAction($action, $type, $mailbox, $rule);

                if (null !== $entry) {
                    $clean[] = $entry;
                }

                continue;
            }

            $entry = ['type' => $type];

            if (true === in_array($type, [RuleActionExecutor::APPLY_LABEL, RuleActionExecutor::REMOVE_LABEL, RuleActionExecutor::MOVE_TO_FOLDER], true)) {
                $labelId = $action['labelId'] ?? null;

                if (false === is_int($labelId)) {
                    continue;
                }

                $label = $this->labelRepository->find($labelId);

                if (null === $label || false === $this->isGranted(LabelVoter::SEE, $label)) {
                    continue;
                }

                $entry['labelId'] = $labelId;
            }

            if (RuleActionExecutor::FILE_IN_CATEGORY === $type && true === is_string($action['builtIn'] ?? null)) {
                // One of the five built-in tabs: nothing to own, only a name
                // to recognise.
                $builtIn = MessageCategory::tryFrom($action['builtIn']);

                if (null === $builtIn) {
                    continue;
                }

                $entry['builtIn'] = $builtIn->value;
            } elseif (RuleActionExecutor::FILE_IN_CATEGORY === $type) {
                $categoryId = $action['categoryId'] ?? null;

                if (false === is_int($categoryId)) {
                    continue;
                }

                // Same ownership check as labels and integrations: an id from
                // another person's categories must not be storable, although
                // RuleCategoryFiler checks it again at run time.
                $category = $this->categoryRepository->find($categoryId);

                if (null === $category || false === $this->isGranted(OwnershipVoter::OWN, $category)) {
                    continue;
                }

                $entry['categoryId'] = $categoryId;
            }

            if (RuleActionExecutor::SAVE_TO_INTEGRATION === $type) {
                $integrationId = $action['integrationId'] ?? null;

                if (false === is_int($integrationId)) {
                    continue;
                }

                // Same ownership check as labels — an action is user input, and
                // an id from another user's account must not be storable even
                // though the executor re-checks it again at run time.
                $integration = $this->integrationRepository->find($integrationId);

                if (null === $integration || false === $this->isGranted(OwnershipVoter::OWN, $integration)) {
                    continue;
                }

                $entry['integrationId'] = $integrationId;

                $folder = $action['folder'] ?? null;

                if (true === is_string($folder) && '' !== trim($folder)) {
                    $entry['folder'] = trim($folder);
                }
            }

            $clean[] = $entry;
        }

        return $clean;
    }

    private function resolveAccount(mixed $id): ?Account
    {
        if (false === is_string($id) || '' === $id) {
            return null;
        }

        $account = $this->accountRepository->find((int) $id);

        // Nor a mailbox that owns its rules (#1016): a personal rule does not
        // run there.
        if (null === $account || true === $account->ownsLabels || false === $this->isGranted(OwnershipVoter::OWN, $account)) {
            return null;
        }

        return $account;
    }

    /** A shared mailbox whose own rules (#1016) this person edits, by id. */
    private function mailboxFrom(mixed $id): ?Account
    {
        if (false === is_string($id) && false === is_int($id)) {
            return null;
        }

        $account = '' === (string) $id ? null : $this->accountRepository->find((int) $id);

        return null !== $account && true === $this->mailboxes->mayEdit($this->user(), $account) ? $account : null;
    }

    private function assertMayEdit(MailRule $rule): void
    {
        if (true === $rule->ofMailbox) {
            if (null === $rule->account || false === $this->mailboxes->mayEdit($this->user(), $rule->account)) {
                throw $this->createAccessDeniedException();
            }

            return;
        }

        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $rule);
    }

    /**
     * One action of a mailbox's own rule: a label of the mailbox's, or one of
     * its owner's system labels; a category or connection only the owner may
     * add, and one the rule already carries is kept as it is.
     *
     * @param array<mixed> $action
     *
     * @return array<string, mixed>|null
     */
    private function mailboxAction(array $action, string $type, Account $mailbox, ?MailRule $rule): ?array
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

        if ($mailbox->usr === $this->getUser()) {
            return $this->sanitizeActions([$action])[0] ?? null;
        }

        // An organisation mailbox's own tabs (#1112): a built-in, or one of
        // its holder's categories, never anybody else's.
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

    private function user(): User
    {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

}

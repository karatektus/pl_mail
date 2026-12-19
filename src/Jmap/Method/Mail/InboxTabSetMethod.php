<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Exception\InvalidInboxCategoryException;
use App\Entity\User\User;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Service\Mail\InboxCategoryManager;
use App\Service\Mail\InboxTabs;
use App\Service\Mail\InboxTabSettings;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "InboxTab/set" — plMail extension, `urn:plmail:params:jmap:inboxtabs`
 * (#1124).
 *
 * Settings → Categories for the apps, through the services that page uses:
 *
 *   create   a tab of the reader's own: `name`
 *   update   `name` of one of their own; `isEnabled` of a built-in, which
 *            unpins and re-sorts as the page's switch does; `sortOrder` of
 *            any but Primary, which stays first
 *   destroy  one of their own; its conversations are re-sorted
 *
 * The `accountId` is handled as /get handles it: every account answers with
 * the same tabs. A refusal the page would show as a toast comes back as a
 * SetError carrying the same sentence, in the reader's language.
 */
final class InboxTabSetMethod implements JmapMethod
{
    public function __construct(
        private readonly AccountResolver         $accountResolver,
        private readonly InboxTabs               $tabs,
        private readonly InboxTabSettings        $settings,
        private readonly InboxCategoryManager    $manager,
        private readonly InboxCategoryRepository $categories,
        private readonly StateManager            $stateManager,
        private readonly TranslatorInterface     $translator,
    ) {
    }

    public function name(): string
    {
        return 'InboxTab/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account  = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);
        $oldState = $this->stateManager->stateFor($account->id, JmapObjectType::InboxTab);
        $user     = $context->user;

        if (null !== ($arguments['ifInState'] ?? null) && $arguments['ifInState'] !== $oldState) {
            throw new MethodException('stateMismatch', 'The tabs have changed since ifInState was issued.');
        }

        $created = $notCreated = $updated = $notUpdated = $notDestroyed = [];
        $destroyed = [];
        $moves = [];

        foreach ($this->map($arguments['create'] ?? null, 'create') as $creationId => $properties) {
            $creationId = (string) $creationId;
            $unknown    = is_array($properties) ? array_diff(array_keys($properties), ['name']) : ['(not an object)'];

            if ([] !== $unknown) {
                $notCreated[$creationId] = ['type' => 'invalidProperties', 'description' => 'A new tab takes a "name" and nothing else.'];

                continue;
            }

            try {
                $category = $this->manager->create($user, is_string($properties['name'] ?? null) ? $properties['name'] : '');
            } catch (InvalidInboxCategoryException $e) {
                $notCreated[$creationId] = $this->refusal($e, $context);

                continue;
            }

            $context->recordCreatedId($creationId, $category->tabKey());
            $created[$creationId] = ['id' => $category->tabKey(), 'name' => $category->name, 'builtIn' => null, 'isEnabled' => true];
        }

        $this->tabs->reset();

        foreach ($this->map($arguments['update'] ?? null, 'update') as $id => $patch) {
            $id  = (string) $id;
            $tab = $this->managed($user, $context->resolveId($id) ?? $id);

            if (null === $tab) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such InboxTab of yours.'];

                continue;
            }

            if (false === is_array($patch)) {
                $notUpdated[$id] = ['type' => 'invalidPatch', 'description' => 'Each update must be an object.'];

                continue;
            }

            $error = $this->refuseFor($tab, $patch);

            if (null !== $error) {
                $notUpdated[$id] = ['type' => 'invalidProperties', 'description' => $error];

                continue;
            }

            try {
                if (true === array_key_exists('name', $patch)) {
                    $category = $this->categories->find((int) $tab->categoryId);

                    if (null === $category) {
                        throw new InvalidInboxCategoryException('settings.categories.not_found');
                    }

                    $this->manager->rename($category, $patch['name']);
                }
            } catch (InvalidInboxCategoryException $e) {
                $notUpdated[$id] = $this->refusal($e, $context);

                continue;
            }

            if (true === array_key_exists('isEnabled', $patch) && null !== $tab->builtIn) {
                $this->settings->switch($user, $tab->builtIn, $patch['isEnabled']);
            }

            if (true === array_key_exists('sortOrder', $patch)) {
                $moves[$tab->value] = $patch['sortOrder'];
            }

            $updated[$id] = null;
        }

        if ([] !== $moves) {
            $this->settings->arrange($user, $this->ordered($user, $moves));
        }

        $destroy = $arguments['destroy'] ?? [];

        if (false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        foreach ($destroy as $id) {
            $id       = (string) $id;
            $tab      = $this->managed($user, $context->resolveId($id) ?? $id);
            $category = null !== $tab && null === $tab->builtIn ? $this->categories->find((int) $tab->categoryId) : null;

            if (null === $category || $category->usr?->id !== $user->id) {
                $notDestroyed[$id] = null !== $tab?->builtIn
                    ? ['type' => 'forbidden', 'description' => 'A built-in tab cannot be removed; switch it off with isEnabled.']
                    : ['type' => 'notFound', 'description' => 'No such InboxTab of yours.'];

                continue;
            }

            $this->manager->remove($category);
            $destroyed[] = $tab->value;
        }

        $this->tabs->reset();

        return [
            'accountId'    => (string) $account->id,
            'oldState'     => $oldState,
            'newState'     => $this->stateManager->stateFor($account->id, JmapObjectType::InboxTab),
            'created'      => $this->object($created),
            'notCreated'   => $this->object($notCreated),
            'updated'      => $this->object($updated),
            'notUpdated'   => $this->object($notUpdated),
            'destroyed'    => $destroyed,
            'notDestroyed' => $this->object($notDestroyed),
        ];
    }

    /**
     * One of the reader's own tabs by key, switched off or not: what the
     * settings page lists. A shared mailbox's tab is not theirs (#1096).
     */
    private function managed(User $user, string $key): ?InboxTab
    {
        foreach ($this->tabs->managedFor($user) as $tab) {
            if ($tab->value === $key) {
                return $tab;
            }
        }

        return null;
    }

    /**
     * What a patch may not say to this tab, or null.
     *
     * @param array<mixed> $patch
     */
    private function refuseFor(InboxTab $tab, array $patch): ?string
    {
        $unknown = array_diff(array_map('strval', array_keys($patch)), ['name', 'isEnabled', 'sortOrder']);

        return match (true) {
            [] !== $unknown                                                    => sprintf('Not settable: %s. Settable: name, isEnabled, sortOrder.', implode(', ', $unknown)),
            array_key_exists('name', $patch) && null !== $tab->builtIn          => 'A built-in tab is named by the app, in its own language.',
            array_key_exists('name', $patch) && false === is_string($patch['name']) => '"name" must be a string.',
            array_key_exists('isEnabled', $patch) && null === $tab->builtIn     => 'A tab of your own is always on; destroy it to remove it.',
            array_key_exists('isEnabled', $patch) && false === is_bool($patch['isEnabled']) => '"isEnabled" must be true or false.',
            array_key_exists('isEnabled', $patch) && MessageCategory::Primary === $tab->builtIn && false === $patch['isEnabled'] => 'Primary cannot be switched off.',
            array_key_exists('sortOrder', $patch) && MessageCategory::Primary === $tab->builtIn && 0 !== $patch['sortOrder'] => 'Primary stays first.',
            array_key_exists('sortOrder', $patch) && (false === is_int($patch['sortOrder']) || $patch['sortOrder'] < 0) => '"sortOrder" must be a whole number, 0 or more.',
            default                                                            => null,
        };
    }

    /**
     * The keys after Primary in their new order: each moved tab at the place
     * it asked for, the rest keeping theirs around them.
     *
     * @param array<string, int> $moves
     *
     * @return list<string>
     */
    private function ordered(User $user, array $moves): array
    {
        $current = array_map(static fn (InboxTab $tab): string => $tab->value, $this->tabs->managedFor($user));
        $rank    = [];

        foreach ($current as $position => $key) {
            // A moved tab sorts just before the one already at its place.
            $rank[$key] = true === isset($moves[$key]) ? $moves[$key] - 0.5 : (float) $position;
        }

        uasort($rank, static fn (float $a, float $b): int => $a <=> $b);

        return array_values(array_filter(array_keys($rank), static fn (string $key): bool => MessageCategory::Primary->value !== $key));
    }

    /**
     * @return array{type: string, description: string}
     */
    private function refusal(InvalidInboxCategoryException $e, JmapContext $context): array
    {
        return ['type' => 'invalidProperties', 'description' => $this->translator->trans($e->translationKey, [], null, $context->user->locale)];
    }

    /**
     * @return array<array-key, mixed>
     */
    private function map(mixed $value, string $argument): array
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
     * @param array<array-key, mixed> $map
     */
    private function object(array $map): array|\stdClass
    {
        return [] === $map ? new \stdClass() : $map;
    }
}

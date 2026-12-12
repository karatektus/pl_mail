<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Domain\Exception\InvalidUnifiedInboxException;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\User\User;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Mail\UnifiedInboxes;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "UnifiedInbox/set" — plMail extension,
 * `urn:plmail:params:jmap:unifiedinboxes` (#1124).
 *
 * Settings → Inboxes for the apps, through UnifiedInboxes, the service that
 * page uses:
 *
 *   create   `name`, `icon`, and optionally `accountIds`
 *   update   `name` and `icon` (Other keeps no name), `accountIds` — the
 *            reader's own accounts it lists; an account taken out of its last
 *            inbox goes to Other, and Other's list is never set directly —
 *            and `sortOrder`
 *   destroy  any but Other and the last of the reader's own; its accounts go
 *            to Other
 *
 * An icon outside the capability's list is stored as the inbox tray, as on
 * the page, and reported back. A refusal the page would show as a toast
 * comes back as a SetError with the same sentence, in the reader's language.
 */
final class UnifiedInboxSetMethod implements JmapMethod
{
    private const array SETTABLE = ['name', 'icon', 'accountIds', 'sortOrder'];

    public function __construct(
        private readonly AccountResolver     $accountResolver,
        private readonly UnifiedInboxes      $inboxes,
        private readonly AccountRepository   $accounts,
        private readonly StateManager        $stateManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function name(): string
    {
        return 'UnifiedInbox/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account  = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);
        $oldState = $this->stateManager->stateFor($account->id, JmapObjectType::UnifiedInbox);
        $user     = $context->user;

        if (null !== ($arguments['ifInState'] ?? null) && $arguments['ifInState'] !== $oldState) {
            throw new MethodException('stateMismatch', 'The inboxes have changed since ifInState was issued.');
        }

        $created = $notCreated = $updated = $notUpdated = $notDestroyed = [];
        $destroyed = $moves = [];

        foreach ($this->map($arguments['create'] ?? null, 'create') as $creationId => $properties) {
            $creationId = (string) $creationId;

            try {
                $properties = $this->checked($properties);
                $inbox      = $this->inboxes->create($user, $this->text($properties, 'name'), $this->text($properties, 'icon'));

                if (true === array_key_exists('accountIds', $properties)) {
                    $this->setAccounts($user, $inbox, $properties['accountIds']);
                }
            } catch (MethodException $e) {
                $notCreated[$creationId] = $e->toError();

                continue;
            } catch (InvalidUnifiedInboxException $e) {
                $notCreated[$creationId] = $this->refusal($e, $user);

                continue;
            }

            $context->recordCreatedId($creationId, (string) $inbox->id);

            if (true === array_key_exists('sortOrder', $properties)) {
                $moves[(int) $inbox->id] = $properties['sortOrder'];
            }

            $created[$creationId] = ['id' => (string) $inbox->id, 'icon' => $inbox->iconCase()->value];
        }

        foreach ($this->map($arguments['update'] ?? null, 'update') as $id => $patch) {
            $id    = (string) $id;
            $real  = $context->resolveId($id) ?? $id;
            $inbox = 1 === preg_match('/^\d{1,9}$/', $real) ? $this->inboxes->find($user, (int) $real) : null;

            if (null === $inbox) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such UnifiedInbox.'];

                continue;
            }

            try {
                $patch = $this->checked($patch);

                if (true === array_key_exists('name', $patch) || true === array_key_exists('icon', $patch)) {
                    $this->inboxes->update(
                        $user,
                        $inbox,
                        array_key_exists('name', $patch) ? $this->text($patch, 'name') : (string) $inbox->name,
                        array_key_exists('icon', $patch) ? $this->text($patch, 'icon') : $inbox->iconCase()->value,
                    );
                }

                if (true === array_key_exists('accountIds', $patch)) {
                    $this->setAccounts($user, $inbox, $patch['accountIds']);
                }
            } catch (MethodException $e) {
                $notUpdated[$id] = $e->toError();

                continue;
            } catch (InvalidUnifiedInboxException $e) {
                $notUpdated[$id] = $this->refusal($e, $user);

                continue;
            }

            if (true === array_key_exists('sortOrder', $patch)) {
                $moves[(int) $inbox->id] = $patch['sortOrder'];
            }

            $updated[$id] = array_key_exists('icon', $patch) && $patch['icon'] !== $inbox->iconCase()->value
                ? ['icon' => $inbox->iconCase()->value]
                : null;
        }

        if ([] !== $moves) {
            $this->inboxes->arrange($user, $this->ordered($user, $moves));
        }

        $destroy = $arguments['destroy'] ?? [];

        if (false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        foreach ($destroy as $id) {
            $id    = (string) $id;
            $real  = $context->resolveId($id) ?? $id;
            $inbox = 1 === preg_match('/^\d{1,9}$/', $real) ? $this->inboxes->find($user, (int) $real) : null;

            if (null === $inbox) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such UnifiedInbox.'];

                continue;
            }

            try {
                $this->inboxes->remove($user, $inbox);
            } catch (InvalidUnifiedInboxException $e) {
                $notDestroyed[$id] = ['type' => 'forbidden'] + ['description' => $this->refusal($e, $user)['description']];

                continue;
            }

            $destroyed[] = $real;
        }

        return [
            'accountId'    => (string) $account->id,
            'oldState'     => $oldState,
            'newState'     => $this->stateManager->stateFor($account->id, JmapObjectType::UnifiedInbox),
            'created'      => $this->object($created),
            'notCreated'   => $this->object($notCreated),
            'updated'      => $this->object($updated),
            'notUpdated'   => $this->object($notUpdated),
            'destroyed'    => $destroyed,
            'notDestroyed' => $this->object($notDestroyed),
        ];
    }

    /**
     * The inbox lists exactly these of the reader's accounts: each one added
     * or taken out through the service, which sends an account out of its
     * last inbox to Other.
     */
    private function setAccounts(User $user, UnifiedInbox $inbox, mixed $ids): void
    {
        if (false === is_array($ids) || false === array_is_list($ids)) {
            throw new MethodException('invalidProperties', '"accountIds" must be a list of account ids.');
        }

        $wanted  = array_values(array_unique(array_map('strval', $ids)));
        $current = array_map('strval', $this->inboxes->accountIdsOf($user, $inbox));

        foreach (array_diff($wanted, $current) as $accountId) {
            $account = 1 === preg_match('/^\d{1,9}$/', $accountId) ? $this->accounts->find((int) $accountId) : null;

            if (null === $account || $account->usr?->id !== $user->id) {
                throw new MethodException('invalidProperties', sprintf('"%s" is not one of your mail accounts.', $accountId));
            }

            $this->inboxes->addAccount($user, $account, $inbox);
        }

        foreach (array_diff($current, $wanted) as $accountId) {
            $account = $this->accounts->find((int) $accountId);

            if (null !== $account) {
                $this->inboxes->removeAccount($user, $account, $inbox);
            }
        }
    }

    /**
     * The inbox ids in their new order: each moved inbox at the place it asked
     * for, the rest keeping theirs around them.
     *
     * @param array<int, int> $moves
     *
     * @return list<int>
     */
    private function ordered(User $user, array $moves): array
    {
        $rank = [];

        foreach ($this->inboxes->all($user) as $position => $inbox) {
            $rank[(int) $inbox->id] = true === isset($moves[(int) $inbox->id]) ? $moves[(int) $inbox->id] - 0.5 : (float) $position;
        }

        asort($rank);

        return array_map('intval', array_keys($rank));
    }

    /**
     * @return array<string, mixed>
     */
    private function checked(mixed $properties): array
    {
        if (false === is_array($properties)) {
            throw new MethodException('invalidProperties', 'Each create and update must be an object.');
        }

        $unknown = array_diff(array_map('strval', array_keys($properties)), self::SETTABLE);

        if ([] !== $unknown) {
            throw new MethodException('invalidProperties', sprintf('Not settable: %s. Settable: %s.', implode(', ', $unknown), implode(', ', self::SETTABLE)));
        }

        if (true === array_key_exists('sortOrder', $properties) && (false === is_int($properties['sortOrder']) || $properties['sortOrder'] < 0)) {
            throw new MethodException('invalidProperties', '"sortOrder" must be a whole number, 0 or more.');
        }

        return $properties;
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function text(array $properties, string $property): string
    {
        $value = $properties[$property] ?? '';

        if (false === is_string($value)) {
            throw new MethodException('invalidProperties', sprintf('"%s" must be a string.', $property));
        }

        return $value;
    }

    /**
     * @return array{type: string, description: string}
     */
    private function refusal(InvalidUnifiedInboxException $e, User $user): array
    {
        return ['type' => 'invalidProperties', 'description' => $this->translator->trans($e->translationKey, [], null, $user->locale)];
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

<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Domain\Enum\Mail\LabelColor;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Label\Label;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Account;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Label\LabelBinding\LabelBindingRepository;
use App\Service\Label\LabelResolver;
use App\Service\Label\LabelSplitter;
use App\Service\Label\LabelStructurePropagator;
use App\Service\Policy\PolicyResolver;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Mailbox/set" (RFC 8621 §2.5) — create, rename, re-parent and destroy
 * Mailboxes, which are plMail Labels.
 *
 * Provider mirroring goes through LabelStructurePropagator, the same seam the
 * web LabelController uses, and is opt-in per account. With the toggle off this
 * is a purely local operation, which is what plMail did before.
 *
 * System labels (role !== null) are immutable: they map onto provider built-ins
 * like INBOX and SENT that cannot be renamed or deleted through any API, and
 * Mailbox/get already advertises that via myRights.mayRename/mayDelete.
 *
 * A rename is of the label, on every account it is on, unless the update says
 * `"plmail:renameScope": "account"` (#698): then it is of this account's part
 * alone, as the pencil under an account on the web renames it (#690) — split
 * off when the label is on other accounts too, or joined to the label that
 * already has the new name. The Mailbox keeps its id either way.
 */
final class MailboxSetMethod implements JmapMethod
{
    /**
     * The error for a label change the person's policy forbids (#596). Not a
     * method-level "forbidden" as the switched-off features get: a client
     * still has to be able to hide a label and to make the six role
     * mailboxes, so only the objects that change labels are refused.
     */
    private const array LABELS_OFF = ['type' => 'forbidden', 'description' => 'Creating and editing labels is switched off for this account.'];

    /** @var list<string> */
    private const array VIEW_PROPERTIES = ['isSubscribed', 'sortOrder'];

    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly LabelRepository $labelRepository,
        private readonly LabelBindingRepository $bindingRepository,
        private readonly LabelResolver $labelResolver,
        private readonly LabelStructurePropagator $propagator,
        private readonly LabelSplitter $splitter,
        private readonly StateManager $stateManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly PolicyResolver $policies,
    ) {
    }

    public function name(): string
    {
        return 'Mailbox/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null);
        $accountId = $account->id;

        $oldState = $this->stateManager->stateFor($accountId, JmapObjectType::Mailbox);
        $ifInState = $arguments['ifInState'] ?? null;

        if (null !== $ifInState && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The account has changed since ifInState was issued.');
        }

        $created = [];
        $notCreated = [];
        $updated = [];
        $notUpdated = [];
        $destroyed = [];
        $notDestroyed = [];

        $this->applyCreates($account, $arguments['create'] ?? null, $context, $created, $notCreated);
        $this->applyUpdates($account, $arguments['update'] ?? null, $context, $updated, $notUpdated);
        $this->applyDestroys(
            $account,
            $arguments['destroy'] ?? null,
            true === ($arguments['onDestroyRemoveEmails'] ?? false),
            $context,
            $destroyed,
            $notDestroyed,
        );

        $this->entityManager->flush();

        return [
            'accountId' => (string) $accountId,
            'oldState' => $oldState,
            'newState' => $this->stateManager->stateFor($accountId, JmapObjectType::Mailbox),
            'created' => 0 === count($created) ? new \stdClass() : $created,
            'notCreated' => 0 === count($notCreated) ? new \stdClass() : $notCreated,
            'updated' => 0 === count($updated) ? new \stdClass() : $updated,
            'notUpdated' => 0 === count($notUpdated) ? new \stdClass() : $notUpdated,
            'destroyed' => array_values($destroyed),
            'notDestroyed' => 0 === count($notDestroyed) ? new \stdClass() : $notDestroyed,
        ];
    }

    /**
     * @param array<string,mixed> $created
     * @param array<string,mixed> $notCreated
     */
    private function applyCreates(
        Account $account,
        mixed $create,
        JmapContext $context,
        array &$created,
        array &$notCreated,
    ): void {
        if (null === $create) {
            return;
        }

        if (false === is_array($create)) {
            throw new MethodException('invalidArguments', '"create" must be an object.');
        }

        foreach ($create as $creationId => $properties) {
            $creationId = (string) $creationId;

            if (false === is_array($properties)) {
                $notCreated[$creationId] = ['type' => 'invalidProperties', 'description' => 'Each create must be an object.'];
                continue;
            }

            if (null === ($properties['role'] ?? null) && false === $this->labelsAllowed($context)) {
                $notCreated[$creationId] = self::LABELS_OFF;
                continue;
            }

            if (null !== ($properties['role'] ?? null)) {
                $this->createWithRole($account, $creationId, $properties['role'], $context, $created, $notCreated);
                continue;
            }

            try {
                $name = $this->requireName($properties['name'] ?? null);
                $parent = $this->resolveParent($account, $properties['parentId'] ?? null, $context);
                $this->assertNameFree($account, $parent, $name);
                // Resolved before the Label is constructed, so an unusable
                // colour fails the create outright. Accepting the create and
                // dropping the colour is what this method used to do, and it is
                // the worst of the three options: the client is told the label
                // is exactly what it asked for.
                $color = $this->requireColor($properties['color'] ?? null);
            } catch (MethodException $exception) {
                $notCreated[$creationId] = $exception->toError();
                continue;
            }

            $label            = new Label();
            $label->owner     = $account->labelOwner;
            $label->name      = $name;

            // Through addChild rather than by assigning parent, so the parent's
            // children collection knows about this one immediately. Doctrine
            // only needs the owning side to persist it, which is why writing
            // parent alone looks sufficient and is not: destroy() refuses a
            // parent by counting children, and JMAP lets a client create a
            // mailbox and destroy its parent in the same request. With a stale
            // collection that guard sees nothing and the destroy goes through.
            $parent?->addChild($label);
            $label->color     = $color?->value;
            $label->isVisible = true !== ($properties['isSubscribed'] ?? true) ? false : true;

            if (true === is_int($properties['sortOrder'] ?? null)) {
                $label->sortOrder = $properties['sortOrder'];
            }

            $this->entityManager->persist($label);
            // The id is needed for the response and the propagator, and the
            // Mailbox state token must move before this method returns.
            $this->entityManager->flush();

            // A JMAP Mailbox is a binding, so creating one materializes the
            // label on this account; the binding's id is the Mailbox id.
            // LabelResolver::binding() records the state change itself.
            $binding = $this->labelResolver->binding($label, $account);

            $this->propagator->created($label);
            $context->recordCreatedId($creationId, (string) $binding->id);

            $created[$creationId] = [
                'id' => (string) $binding->id,
                'sortOrder' => $label->sortOrder ?? 0,
                'role' => null,
                'totalEmails' => 0,
                'unreadEmails' => 0,
                'totalThreads' => 0,
                'unreadThreads' => 0,
            ];
        }
    }

    /**
     * A create that names a role: the user's system label for it, put on this
     * account.
     *
     * System labels are made lazily, so an account has no Trash mailbox until
     * something needs one — and a JMAP client that finds none and creates it
     * is something needing one. Another plMail does exactly that when it
     * syncs this one over JMAP. A custom label called "Trash" would be the
     * wrong answer: the role would be dropped, the client told it got what it
     * asked for, and the next delete filed nowhere. So the role is honoured
     * or refused, never ignored, as `color` is above.
     *
     * The name is the role's own, whatever the client sent: a system label's
     * name is not the client's to choose, and the response says which role
     * it got so the client can bind it.
     *
     * @param array<string,mixed> $created
     * @param array<string,mixed> $notCreated
     */
    private function createWithRole(
        Account $account,
        string $creationId,
        mixed $jmapRole,
        JmapContext $context,
        array &$created,
        array &$notCreated,
    ): void {
        $role = match ($jmapRole) {
            'inbox'   => LabelRole::Inbox,
            'sent'    => LabelRole::Sent,
            'drafts'  => LabelRole::Drafts,
            'trash'   => LabelRole::Trash,
            'junk'    => LabelRole::Spam,
            'archive' => LabelRole::Archive,
            default   => null,
        };

        if (null === $role) {
            $notCreated[$creationId] = ['type' => 'invalidProperties', 'properties' => ['role'], 'description' => 'This server makes mailboxes only for the roles inbox, sent, drafts, trash, junk and archive.'];

            return;
        }

        $label = $this->labelResolver->userSystemLabel($role, $account->usr);

        if (null !== $label->bindingFor($account)) {
            $notCreated[$creationId] = ['type' => 'invalidProperties', 'properties' => ['role'], 'description' => sprintf('This account already has a mailbox with the role "%s".', (string) $jmapRole)];

            return;
        }

        $binding = $this->labelResolver->binding($label, $account);
        $this->entityManager->flush();

        $context->recordCreatedId($creationId, (string) $binding->id);

        $created[$creationId] = [
            'id' => (string) $binding->id,
            'name' => $label->name,
            'role' => $jmapRole,
            'sortOrder' => $label->sortOrder ?? 0,
            'totalEmails' => 0,
            'unreadEmails' => 0,
            'totalThreads' => 0,
            'unreadThreads' => 0,
        ];
    }

    /**
     * @param array<string,mixed> $updated
     * @param array<string,mixed> $notUpdated
     */
    private function applyUpdates(
        Account $account,
        mixed $update,
        JmapContext $context,
        array &$updated,
        array &$notUpdated,
    ): void {
        if (null === $update) {
            return;
        }

        if (false === is_array($update)) {
            throw new MethodException('invalidArguments', '"update" must be an object.');
        }

        foreach ($update as $id => $patch) {
            $id = (string) $id;

            if (false === is_array($patch)) {
                $notUpdated[$id] = ['type' => 'invalidPatch', 'description' => 'Each update must be an object.'];
                continue;
            }

            $binding = $this->findBinding($account, $context->resolveId($id) ?? $id);

            if (null === $binding) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such Mailbox in this account.'];
                continue;
            }

            // Showing, hiding and ordering are the person's own view of their
            // labels and stay theirs; renaming and moving are what the policy
            // switches off.
            if ([] !== array_diff(array_keys($patch), self::VIEW_PROPERTIES) && false === $this->labelsAllowed($context)) {
                $notUpdated[$id] = self::LABELS_OFF;
                continue;
            }

            $label = $binding->label;

            // Read before the patch, because an Exchange master category is
            // addressed at the provider by its display name and there is no
            // second chance to learn what it was. See
            // LabelStructurePropagator::renamed().
            $previousFullName = $label->fullName;

            try {
                if (true === $this->renamesOnAccountAlone($account, $label, $patch, $context)) {
                    $this->recordMovedOn($account, $binding);
                    $updated[$id] = null;
                    continue;
                }

                unset($patch['plmail:renameScope']);
                $renamed = $this->applyPatch($account, $label, $patch, $context);
            } catch (MethodException $exception) {
                $notUpdated[$id] = $exception->toError();
                continue;
            }

            if (true === $renamed) {
                $this->propagator->renamed($label, $previousFullName);
            }

            $this->stateManager->recordUpdated($account->id, JmapObjectType::Mailbox, (string) $binding->id);
            $updated[$id] = null;
        }
    }

    /**
     * A rename of this account's part of the label (#698), made here and told
     * to this account's server only. False when the patch does not ask for one,
     * and when it asks but the label is on this account alone and takes no
     * other label's name: then it is an ordinary rename, which the caller makes.
     *
     * The rules are the web's (LabelController::renameOnAccount()): a name
     * another label has is joined unless that label is on this account already,
     * and a new label may not differ from an existing one in capitals alone.
     *
     * @param array<string,mixed> $patch
     */
    private function renamesOnAccountAlone(Account $account, Label $label, array $patch, JmapContext $context): bool
    {
        if (false === array_key_exists('plmail:renameScope', $patch)) {
            return false;
        }

        $scope = $patch['plmail:renameScope'];

        if ('label' === $scope) {
            return false;
        }

        if ('account' !== $scope) {
            throw new MethodException('invalidProperties', '"plmail:renameScope" must be "account" or "label".');
        }

        foreach (array_keys($patch) as $property) {
            if (false === in_array((string) $property, ['plmail:renameScope', 'name', 'parentId', 'color'], true)) {
                throw new MethodException('invalidPatch', sprintf(
                    'Property "%s" cannot be updated in a rename for one account; send it in an update of its own.',
                    $property,
                ));
            }
        }

        $this->assertMutable($label);

        $name   = array_key_exists('name', $patch) ? $this->requireName($patch['name']) : (string) $label->name;
        $parent = array_key_exists('parentId', $patch) ? $this->resolveParent($account, $patch['parentId'], $context) : $label->parent;
        $color  = array_key_exists('color', $patch) ? $this->requireColor($patch['color'])?->value : $label->color;

        $into = $this->splitter->joins($label, $parent, $name);

        if (null === $into && false === $this->splitter->splits($label, $account)) {
            return false;
        }

        if (null !== $parent) {
            $this->assertNoCycle($label, $parent);
        }

        if (null === $into && null !== $this->labelRepository->findNameConflict($account->labelOwner, $parent, $name, $label)) {
            $this->assertNameFree($account, $parent, $name, $label);
        }

        if (false === $this->splitter->canMove($label, $account, $parent, $name)) {
            throw new MethodException(
                'invalidProperties',
                sprintf('"%s" is already a label on this account.', $name),
                ['properties' => ['name']],
            );
        }

        $this->splitter->renameOnAccount($label, $account, $name, $parent, $color);

        return true;
    }

    /**
     * This account's Mailbox, and those below it, after a rename for this
     * account alone: their names and parents are this account's to see change.
     */
    private function recordMovedOn(Account $account, LabelBinding $binding): void
    {
        $pending = [$binding->label];

        while ([] !== $pending) {
            $label = array_shift($pending);
            $mine  = $label->bindingFor($account);

            if (null !== $mine) {
                $this->stateManager->recordUpdated($account->id, JmapObjectType::Mailbox, (string) $mine->id);
            }

            foreach ($label->children as $child) {
                $pending[] = $child;
            }
        }
    }

    /**
     * @param array<string,mixed> $patch
     *
     * @return bool whether the change is one the provider needs to hear about
     */
    private function applyPatch(Account $account, Label $label, array $patch, JmapContext $context): bool
    {
        $structural = false;

        foreach ($patch as $property => $value) {
            switch ((string) $property) {
                case 'name':
                    $this->assertMutable($label);
                    $name = $this->requireName($value);
                    $this->assertNameFree($account, $label->parent, $name, $label);
                    $label->name = $name;
                    $structural = true;
                    break;

                case 'parentId':
                    $this->assertMutable($label);
                    $parent = $this->resolveParent($account, $value, $context);
                    $this->assertNoCycle($label, $parent);
                    $this->assertNameFree($account, $parent, (string) $label->name, $label);
                    $label->parent = $parent;
                    $structural = true;
                    break;

                case 'isSubscribed':
                    if (false === is_bool($value)) {
                        throw new MethodException('invalidProperties', '"isSubscribed" must be a boolean.');
                    }

                    $label->isVisible = $value;
                    break;

                case 'sortOrder':
                    if (false === is_int($value)) {
                        throw new MethodException('invalidProperties', '"sortOrder" must be an integer.');
                    }

                    $label->sortOrder = $value;
                    break;

                case 'color':
                    // Not guarded by assertMutable: a system label's colour is
                    // the one thing about it the user may choose. Renaming or
                    // deleting Inbox would break the invariants that depend on
                    // the role; recolouring its chip breaks nothing.
                    //
                    // Null clears the colour, which is why this reads the value
                    // rather than testing it for emptiness — "no colour" is a
                    // choice a user can make and has to be expressible.
                    $label->color = $this->requireColor($value)?->value;
                    break;

                default:
                    throw new MethodException('invalidPatch', sprintf('Property "%s" cannot be updated.', $property));
            }
        }

        return $structural;
    }

    /**
     * @param list<string>        $destroyed
     * @param array<string,mixed> $notDestroyed
     */
    private function applyDestroys(
        Account $account,
        mixed $destroy,
        bool $removeEmails,
        JmapContext $context,
        array &$destroyed,
        array &$notDestroyed,
    ): void {
        if (null === $destroy) {
            return;
        }

        if (false === is_array($destroy)) {
            throw new MethodException('invalidArguments', '"destroy" must be an array of ids.');
        }

        foreach ($destroy as $id) {
            $id = (string) $id;
            $binding = $this->findBinding($account, $context->resolveId($id) ?? $id);

            if (null === $binding) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such Mailbox in this account.'];
                continue;
            }

            if (false === $this->labelsAllowed($context)) {
                $notDestroyed[$id] = self::LABELS_OFF;
                continue;
            }

            $label = $binding->label;

            if (true === $label->isSystem) {
                $notDestroyed[$id] = [
                    'type' => 'forbidden',
                    'description' => 'System mailboxes cannot be destroyed.',
                ];
                continue;
            }

            if (count($label->children) > 0) {
                $notDestroyed[$id] = [
                    'type' => 'mailboxHasChild',
                    'description' => 'Destroy the child mailboxes first.',
                ];
                continue;
            }

            // plMail never deletes mail as a side effect of removing a label —
            // detaching the label leaves every message in place. Honouring
            // onDestroyRemoveEmails would mean destroying mail the provider
            // still holds, so it is refused rather than silently ignored.
            if (true === $removeEmails) {
                $notDestroyed[$id] = [
                    'type' => 'forbidden',
                    'description' => 'onDestroyRemoveEmails is not supported; Emails are always kept.',
                ];
                continue;
            }

            // Dispatch before removal: the propagator reads the remote id and
            // name off the bindings, and there is nothing to read afterwards.
            $this->propagator->deleted($label);
            $this->stateManager->recordDestroyed($account->id, JmapObjectType::Mailbox, (string) $binding->id);

            // A Mailbox is per-account, so destroying one un-materializes the
            // label HERE — it must not vanish from the user's other accounts.
            // The label row only goes when its last binding does; that is also
            // what drops the message_label rows, so mail stays labelled as long
            // as any account still uses the label.
            $this->labelRepository->unlabelAccountMessagesAndThreads($account, $label);
            $this->entityManager->remove($binding);
            $label->removeBinding($binding);

            if (count($label->bindings) === 0) {
                $this->entityManager->remove($label);
            }

            $destroyed[] = $id;
        }
    }

    private function labelsAllowed(JmapContext $context): bool
    {
        return $this->policies->allows($context->user, PolicyKey::Labels);
    }

    private function requireName(mixed $name): string
    {
        if (false === is_string($name)) {
            throw new MethodException('invalidProperties', 'A string "name" is required.');
        }

        $name = trim($name);

        if ('' === $name) {
            throw new MethodException('invalidProperties', '"name" cannot be empty.');
        }

        // Gmail encodes hierarchy in the name, so a slash in a leaf name would
        // silently create a nested label on the provider.
        if (true === str_contains($name, '/')) {
            throw new MethodException('invalidProperties', '"name" cannot contain "/"; use parentId for nesting.');
        }

        return $name;
    }

    /**
     * A colour token, or null for "no colour".
     *
     * Rejects rather than ignores. The vocabulary is closed on purpose — a
     * Tailwind token resolves per theme where a hex value does not — so a
     * client sending "#ff0000" is asking for something this server cannot
     * store, and the useful answer says so. Silently keeping null would leave
     * that client redrawing an uncoloured chip forever with nothing to debug,
     * which is precisely the bug this method is being fixed for.
     *
     * The error names the accepted values, because a closed vocabulary the
     * caller cannot discover is only marginally better than no vocabulary.
     */
    private function requireColor(mixed $color): ?LabelColor
    {
        if (null === $color) {
            return null;
        }

        if (false === is_string($color)) {
            throw new MethodException('invalidProperties', '"color" must be a string or null.');
        }

        $resolved = LabelColor::tryFrom($color);

        if (null === $resolved) {
            throw new MethodException('invalidProperties', sprintf(
                '"%s" is not a known color. Use one of: %s, or null for none.',
                $color,
                implode(', ', array_column(LabelColor::cases(), 'value')),
            ));
        }

        return $resolved;
    }

    private function resolveParent(Account $account, mixed $parentId, JmapContext $context): ?Label
    {
        if (null === $parentId) {
            return null;
        }

        if (false === is_string($parentId)) {
            throw new MethodException('invalidProperties', '"parentId" must be a Mailbox id or null.');
        }

        $parent = $this->findLabel($account, $context->resolveId($parentId) ?? $parentId);

        if (null === $parent) {
            throw new MethodException('invalidProperties', sprintf('No such parent Mailbox "%s".', $parentId));
        }

        return $parent;
    }

    private function assertMutable(Label $label): void
    {
        if (true === $label->isSystem) {
            throw new MethodException('forbidden', 'System mailboxes cannot be renamed or moved.');
        }
    }

    /**
     * Siblings must have distinct names — the same rule LabelResolver relies on
     * when it does find-or-create by (parent, name) — and names that differ
     * only in capitals are not distinct. The rule itself is
     * LabelRepository::findNameConflict(), which the browser's form asks too;
     * this only words the refusal.
     *
     * The description is written for a person, because a client shows it to
     * one: there is no error type for "taken", `invalidProperties` is what the
     * spec offers, and the sentence is the only part that says which label is
     * in the way. When the capitals are the whole difference it names the
     * existing label as it is actually spelled — somebody who typed "work" and
     * is told "work already exists" goes looking for a label that is not there.
     */
    private function assertNameFree(Account $account, ?Label $parent, string $name, ?Label $ignore = null): void
    {
        $existing = $this->labelRepository->findNameConflict($account->labelOwner, $parent, $name, $ignore);

        if (null === $existing) {
            return;
        }

        if ($existing->name === $name) {
            throw new MethodException(
                'invalidProperties',
                sprintf('A label named "%s" already exists here.', $name),
                ['properties' => ['name']],
            );
        }

        throw new MethodException(
            'invalidProperties',
            sprintf(
                'You already have a label named "%s". Names that differ only in capitals count as the same, so "%s" is taken.',
                (string) $existing->name,
                $name,
            ),
            ['properties' => ['name']],
        );
    }

    /**
     * A mailbox cannot become its own ancestor — that would orphan the subtree
     * from the root and make the fullName accessor recurse forever.
     */
    private function assertNoCycle(Label $label, ?Label $parent): void
    {
        $cursor = $parent;

        while (null !== $cursor) {
            if ($cursor->id === $label->id) {
                throw new MethodException('invalidProperties', 'A mailbox cannot be moved inside itself.');
            }

            $cursor = $cursor->parent;
        }
    }

    /**
     * JMAP Mailbox ids are LabelBinding ids, so an id only resolves when the
     * label is actually materialized on the requesting account.
     */
    private function findBinding(Account $account, string $id): ?LabelBinding
    {
        if (false === ctype_digit($id)) {
            return null;
        }

        $bindings = $this->bindingRepository->findForAccountAndIds((int) $account->id, [(int) $id]);

        return $bindings[0] ?? null;
    }

    private function findLabel(Account $account, string $id): ?Label
    {
        return $this->findBinding($account, $id)?->label;
    }
}

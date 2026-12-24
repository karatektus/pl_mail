<?php

declare(strict_types=1);

namespace App\Jmap\Method\Mail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Mail\IdentityResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\EmailAlias\EmailAliasRepository;
use App\Service\Mail\DefaultAddressList;
use App\Service\Mail\DefaultBccProvider;
use App\Service\Mail\SignatureProvider;
use App\Service\Policy\PolicyResolver;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Identity/set" (RFC 8621 §6.3). An Identity is a plMail EmailAlias.
 *
 * Same rules the web UI enforces in AliasController: an address must be a
 * valid mailbox and unique on the account, the primary address cannot be
 * removed, and provider-discovered aliases are not the client's to delete —
 * they come back on the next sync.
 *
 * Signatures ARE stored — in the same per-alias setting the composer and the
 * settings panel read, so a signature written on a phone is the signature the
 * browser signs with and the other way round. `htmlSignature` is the value;
 * `textSignature` is accepted as a convenience for clients that only offer a
 * plain-text field, and is escaped into HTML when it arrives without one.
 *
 * bcc is the address's default Bcc (#692), the same setting the web's
 * Settings page writes. It has three states — the account's list, a list of
 * the address's own, deliberately none — and the spec's one value cannot tell
 * the first from the last, so plMail adds `bccInherited`:
 *
 *   {"bcc": [{"email": …}, …]}  this address's own list
 *   {"bcc": null} or []         this address Bccs nobody
 *   {"bccInherited": true}      the account's list applies again
 *
 * A client that knows nothing of the flag gets the spec's meaning from bcc
 * alone. replyTo is the address's default Reply-To (#1237) and works the same
 * way, with `replyToInherited`; null or [] there means replies go to the
 * identity's own address.
 *
 * ANOTHER NAME FOR AN ADDRESS (#764)
 *
 * Creating an identity for an address the account already has, under a name
 * that address does not send under yet, adds that name to it — which is what
 * the web's "Other names" does — rather than being refused as a duplicate. The
 * new identity's id is the one IdentityResolver publishes for the name.
 * Updating such an identity's `name` renames it, and destroying it takes the
 * name off; its signature, Bcc and Reply-To are the address's, and a patch
 * to them changes them for every name of the address, as the settings page
 * does.
 *
 * @phpstan-type AddressLists array{bcc: 'inherit'|'own'|list<string>|null, replyTo: 'inherit'|'own'|list<string>|null}
 */
final class IdentitySetMethod implements JmapMethod
{
    /**
     * The identity properties that are an address's default list, each with
     * its `…Inherited` flag: Bcc (#692) and Reply-To (#1237).
     */
    private const array ADDRESS_LIST_PROPERTIES = ['bcc', 'bccInherited', 'replyTo', 'replyToInherited'];

    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly EmailAliasRepository $aliasRepository,
        private readonly StateManager $stateManager,
        private readonly EntityManagerInterface $entityManager,
        private readonly SignatureProvider $signatures,
        private readonly PolicyResolver $policies,
    ) {
    }

    public function name(): string
    {
        return 'Identity/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Manage);
        $accountId = $account->id;

        $oldState = $this->stateManager->stateFor($accountId, JmapObjectType::Identity);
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
        $this->applyDestroys($account, $arguments['destroy'] ?? null, $context, $destroyed, $notDestroyed);

        $this->entityManager->flush();

        return [
            'accountId' => (string) $accountId,
            'oldState' => $oldState,
            'newState' => $this->stateManager->stateFor($accountId, JmapObjectType::Identity),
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

            try {
                $address = $this->requireAddress($properties['email'] ?? null);
                $this->rejectUnsupported(
                    $properties,
                    ['email', 'name', 'htmlSignature', 'textSignature', ...self::ADDRESS_LIST_PROPERTIES],
                );
                // Checked before anything is stored: a create refused for its
                // Bcc or Reply-To must not leave the alias behind.
                $lists = $this->addressListsIn($properties);

                $existing = $this->aliasRepository->findOneByAccountAndAddress($account, $address);

                if (null !== $existing) {
                    $created[$creationId] = $this->createName($account, $existing, $properties, $lists, $creationId, $context);
                    continue;
                }
            } catch (MethodException $exception) {
                $notCreated[$creationId] = $exception->toError();
                continue;
            }

            $alias = new EmailAlias(
                account: $account,
                address: $address,
                source: EmailAliasSource::Manual,
                status: EmailAliasStatus::Active,
                displayName: $this->nameOrNull($properties['name'] ?? null),
            );

            $account->addAlias($alias);
            $this->entityManager->persist($alias);
            // The id is needed for the response and for "#creationId" — and
            // for the signature, whose settings key IS the alias id.
            $this->entityManager->flush();

            $this->applySignature($account, $alias, $properties);
            $this->applyAddressLists($account, $alias, $lists);

            $this->stateManager->recordCreated($account->id, JmapObjectType::Identity, (string) $alias->id);
            $context->recordCreatedId($creationId, (string) $alias->id);

            $created[$creationId] = [
                'id' => (string) $alias->id,
                'mayDelete' => true,
            ];
        }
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

            $resolved = $context->resolveId($id) ?? $id;
            $alias    = $this->findAlias($account, $resolved);
            $named    = null === $alias ? $this->findNamed($account, $resolved) : null;
            $alias  ??= $named[0] ?? null;

            if (null === $alias) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such Identity in this account.'];
                continue;
            }

            try {
                // "email" is create-only in the spec: changing it would mean
                // silently repointing an identity at a different mailbox.
                $this->rejectUnsupported($patch, ['name', 'htmlSignature', 'textSignature', ...self::ADDRESS_LIST_PROPERTIES]);
                $lists = $this->addressListsIn($patch);

                // A rename of another name, refused before anything is
                // written: an empty name, the address's own, or one it has.
                if (null !== $named && true === array_key_exists('name', $patch)
                    && false === $alias->renameOtherName($named[1], $this->nameOrNull($patch['name']))) {
                    throw new MethodException('invalidProperties', 'That name is empty, or this address already sends under it.');
                }
            } catch (MethodException $exception) {
                $notUpdated[$id] = $exception->toError();
                continue;
            }

            if (null === $named && true === array_key_exists('name', $patch)) {
                $alias->displayName = $this->nameOrNull($patch['name']) ?? '';

                if (null !== $alias->displayName) {
                    $alias->removeOtherName($alias->displayName);
                }
            }

            $this->applySignature($account, $alias, $patch);
            $this->applyAddressLists($account, $alias, $lists);

            $this->stateManager->recordUpdated($account->id, JmapObjectType::Identity, (string) $alias->id);

            // A renamed name has a new id: the old one names nothing now, and
            // a client is told which to use instead (RFC 8620 §5.3 lets an
            // update answer with properties the server changed).
            $updated[$id] = null !== $named && true === array_key_exists('name', $patch)
                ? ['id' => IdentityResolver::nameIdentityId($alias, (string) EmailAlias::cleanName((string) $patch['name']))]
                : null;
        }
    }

    /**
     * @param list<string>        $destroyed
     * @param array<string,mixed> $notDestroyed
     */
    private function applyDestroys(
        Account $account,
        mixed $destroy,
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
            $alias = $this->findAlias($account, $context->resolveId($id) ?? $id);

            // Another name of an address: taken off, whoever the address came
            // from — the names are plMail's own and no sync brings one back.
            $named = null === $alias ? $this->findNamed($account, $context->resolveId($id) ?? $id) : null;

            if (null !== $named) {
                $named[0]->removeOtherName($named[1]);
                $this->stateManager->recordDestroyed($account->id, JmapObjectType::Identity, $id);
                $destroyed[] = $id;
                continue;
            }

            if (null === $alias) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such Identity in this account.'];
                continue;
            }

            if (EmailAliasStatus::Primary === $alias->status) {
                $notDestroyed[$id] = [
                    'type' => 'forbidden',
                    'description' => 'The primary identity cannot be destroyed.',
                ];
                continue;
            }

            if (EmailAliasSource::Manual !== $alias->source) {
                $notDestroyed[$id] = [
                    'type' => 'forbidden',
                    'description' => 'This identity comes from the provider and would return on the next sync.',
                ];
                continue;
            }

            $this->stateManager->recordDestroyed($account->id, JmapObjectType::Identity, (string) $alias->id);

            $account->removeAlias($alias);
            $this->entityManager->remove($alias);

            $destroyed[] = $id;
        }
    }

    /**
     * Store the signature a patch or a create carries, if it carries one.
     *
     * Absence of both keys means "leave it alone" — this is a patch, and a
     * client renaming an identity has said nothing about its signature. An
     * explicitly empty htmlSignature is a different statement and IS stored:
     * it means this address signs with nothing, which on an account that has a
     * signature is not the same as inheriting it. That is exactly the
     * presence-versus-value distinction Account::signatureAliasSetting()
     * documents, reached here from the other client.
     *
     * SANITISED, like every other way a signature can be written. This one is
     * the least trusted of the lot: it arrives over the API from whatever a
     * client chose to send.
     *
     * @param array<string,mixed> $properties
     */
    private function applySignature(Account $account, EmailAlias $alias, array $properties): void
    {
        $hasHtml = array_key_exists('htmlSignature', $properties);
        $hasText = array_key_exists('textSignature', $properties);

        if (false === $hasHtml && false === $hasText) {
            return;
        }

        // The person's policy can leave the signature to the administrator
        // (#596); a client is told so, as the settings page answers 403.
        if (null !== $account->usr && false === $this->policies->allows($account->usr, PolicyKey::Signature)) {
            throw new MethodException('forbidden', 'Editing the signature is switched off for this account.');
        }

        // htmlSignature wins when both are given: it is the richer of the two
        // renderings of one value, and a client sending both is sending the
        // text form for readers that cannot show HTML.
        if (true === $hasHtml) {
            $html = $properties['htmlSignature'];

            if (false === is_string($html) && null !== $html) {
                throw new MethodException('invalidProperties', '"htmlSignature" must be a string.');
            }

            $account->setSetting(
                Account::signatureAliasSetting((int) $alias->id),
                $this->signatures->sanitize(null === $html ? '' : $html),
            );

            return;
        }

        $text = $properties['textSignature'];

        if (false === is_string($text) && null !== $text) {
            throw new MethodException('invalidProperties', '"textSignature" must be a string.');
        }

        // Escaped, never parsed: a plain-text signature that happened to
        // contain "<b>" is a signature containing those five characters.
        $html = '' === trim((string) $text)
            ? ''
            : nl2br(htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));

        $account->setSetting(
            Account::signatureAliasSetting((int) $alias->id),
            $this->signatures->sanitize($html),
        );
    }

    /**
     * Both default lists a create or patch speaks of, read before anything
     * is stored.
     *
     * @param array<string,mixed> $properties
     *
     * @return AddressLists
     */
    private function addressListsIn(array $properties): array
    {
        return [
            'bcc'     => $this->addressListIn($properties, 'bcc'),
            'replyTo' => $this->addressListIn($properties, 'replyTo'),
        ];
    }

    /**
     * What a create or patch says about one default list: null for nothing,
     * `inherit`, `own` (start a list of its own from what is in force), or the
     * address's own list (empty for none). Validated the way the Settings
     * page validates the same list.
     *
     * @param array<string,mixed> $properties
     * @param 'bcc'|'replyTo'     $property
     *
     * @return 'inherit'|'own'|list<string>|null
     */
    private function addressListIn(array $properties, string $property): string|array|null
    {
        $flag      = $property . 'Inherited';
        $hasList   = array_key_exists($property, $properties);
        $inherited = $properties[$flag] ?? null;

        if (array_key_exists($flag, $properties) && false === is_bool($inherited)) {
            throw new MethodException('invalidProperties', sprintf('"%s" must be a boolean.', $flag));
        }

        if (true === $inherited) {
            if (true === $hasList && null !== $properties[$property] && [] !== $properties[$property]) {
                throw new MethodException('invalidProperties', sprintf(
                    '"%s" cannot be given with "%s": true; the account\'s list applies.',
                    $property,
                    $flag,
                ));
            }

            return 'inherit';
        }

        if (false === $hasList) {
            // `…Inherited: false` alone: an own list starting from what is in
            // force, as the Settings page's "override" does.
            return false === $inherited ? 'own' : null;
        }

        $value = $properties[$property];

        if (null === $value) {
            return [];
        }

        if (false === is_array($value) || false === array_is_list($value)) {
            throw new MethodException('invalidProperties', sprintf('"%s" must be a list of EmailAddress objects, or null.', $property));
        }

        $addresses = [];

        foreach ($value as $entry) {
            $email = is_array($entry) ? ($entry['email'] ?? null) : null;

            if (false === is_string($email) || false === AddressHelper::isValidEmail($email)) {
                throw new MethodException('invalidProperties', sprintf(
                    '"%s" holds an address that is not one: %s.',
                    $property,
                    is_string($email) ? $email : json_encode($entry),
                ));
            }

            $addresses[AddressHelper::email($email)] = true;
        }

        if (count($addresses) > DefaultBccProvider::MAX_ADDRESSES) {
            throw new MethodException('invalidProperties', sprintf(
                '"%s" may hold at most %d addresses.',
                $property,
                DefaultBccProvider::MAX_ADDRESSES,
            ));
        }

        return array_map('strval', array_keys($addresses));
    }

    /**
     * Store what addressListsIn() read, through the lists the Settings page
     * writes with.
     *
     * @param AddressLists $lists
     */
    private function applyAddressLists(Account $account, EmailAlias $alias, array $lists): void
    {
        foreach (['bcc' => DefaultAddressList::bcc(), 'replyTo' => DefaultAddressList::replyTo()] as $property => $list) {
            if (null !== $lists[$property]) {
                $list->storeForAlias($account, (int) $alias->id, $lists[$property]);
            }
        }
    }

    private function requireAddress(mixed $email): string
    {
        if (false === is_string($email)) {
            throw new MethodException('invalidProperties', 'A string "email" is required.');
        }

        $address = EmailAlias::normalize($email);

        if ('' === $address || false === filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new MethodException('invalidProperties', sprintf('"%s" is not a valid email address.', $email));
        }

        return $address;
    }

    /**
     * @param array<string,mixed> $properties
     * @param list<string>        $allowed
     */
    private function rejectUnsupported(array $properties, array $allowed): void
    {
        foreach (array_keys($properties) as $property) {
            if (true === in_array((string) $property, $allowed, true)) {
                continue;
            }

            throw new MethodException('invalidProperties', sprintf(
                'Property "%s" is not supported.',
                $property,
            ));
        }
    }

    private function nameOrNull(mixed $name): ?string
    {
        if (null === $name) {
            return null;
        }

        if (false === is_string($name)) {
            throw new MethodException('invalidProperties', '"name" must be a string.');
        }

        return $name;
    }

    /**
     * Add a name to an address the account already has, from a create that
     * names that address (#764). Refused when the create names no name, or
     * one the address already sends under — that create would be a duplicate,
     * which is what it was always refused as.
     *
     * @param array<string,mixed>                $properties
     * @param AddressLists $lists
     *
     * @return array{id: string, mayDelete: true}
     */
    private function createName(
        Account     $account,
        EmailAlias  $alias,
        array       $properties,
        array       $lists,
        string      $creationId,
        JmapContext $context,
    ): array
    {
        $name = EmailAlias::cleanName($this->nameOrNull($properties['name'] ?? null));

        if (null === $name || true === $alias->sendsUnder($name) || ($name === $account->name && null === $alias->displayName)) {
            throw new MethodException('invalidProperties', sprintf('"%s" is already an identity on this account.', $alias->address));
        }

        if (false === $alias->addOtherName($name)) {
            throw new MethodException('invalidProperties', sprintf(
                '"%s" already has %d other names, which is as many as it may have.',
                $alias->address,
                EmailAlias::MAX_OTHER_NAMES,
            ));
        }

        $this->applySignature($account, $alias, $properties);
        $this->applyAddressLists($account, $alias, $lists);

        $id = IdentityResolver::nameIdentityId($alias, $name);

        $this->stateManager->recordCreated($account->id, JmapObjectType::Identity, $id);
        $context->recordCreatedId($creationId, $id);

        return ['id' => $id, 'mayDelete' => true];
    }

    /**
     * The alias and name a name identity's id names, when the alias still has
     * that name. See IdentityResolver::nameIdentityParts().
     *
     * @return array{0: EmailAlias, 1: string}|null
     */
    private function findNamed(Account $account, string $id): ?array
    {
        $parts = IdentityResolver::nameIdentityParts($id);

        if (null === $parts) {
            return null;
        }

        $alias = $this->findAlias($account, $parts[0]);

        if (null === $alias || false === in_array($parts[1], $alias->otherNames, true)) {
            return null;
        }

        return [$alias, $parts[1]];
    }

    private function findAlias(Account $account, string $id): ?EmailAlias
    {
        if (false === ctype_digit($id)) {
            return null;
        }

        foreach ($account->aliases as $alias) {
            if ((string) $alias->id === $id) {
                return $alias;
            }
        }

        return null;
    }
}

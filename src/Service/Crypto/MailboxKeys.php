<?php

declare(strict_types=1);

namespace App\Service\Crypto;

use App\Domain\Enum\Crypto\AddressKeyStatus;
use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Crypto\MailboxKeyStatus;
use App\Domain\Exception\KeyringRefused;
use App\Entity\Crypto\AddressKey;
use App\Entity\Crypto\MailboxKey;
use App\Entity\Crypto\MailboxKeyCopy;
use App\Entity\Crypto\ReceivingKey;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Crypto\AddressKey\AddressKeyRepository;
use App\Repository\Crypto\MailboxKey\MailboxKeyRepository;
use App\Repository\Crypto\MailboxKeyCopy\MailboxKeyCopyRepository;
use App\Repository\Crypto\ReceivingKey\ReceivingKeyRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\User\User\UserRepository;
use App\Service\System\InstanceSwitches;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The keys of shared mailboxes and who holds them (#1032).
 *
 * A shared mailbox has one OpenPGP key (and the ones it replaced), and each
 * holder has a copy: its token, encrypted to their receiving key by a browser
 * that held it. The holders are the mailbox's owner, every admin, and every
 * person the mailbox is shared with — directly or through a group, while team
 * features are on. Admins can already give themselves access, so holding the
 * key gives them nothing they could not take.
 *
 * Nothing here opens anything. It decides who may be given a copy, refuses
 * copies for anybody else, says who is still waiting, and hands each person
 * only the copies of mailboxes they still hold. The cryptography is the
 * browser's (assets/crypto/keyring.js).
 *
 * The key is handed over where a person acts, never in a background session:
 * most sessions start with the keyring locked. The owner adopts their own key
 * for the mailbox's address when asked (requestsFor()); an admin's browser
 * wraps it for a new member when access is granted, and for anybody still
 * waiting when the admin opens the mailbox's access page (pendingFor()).
 */
final class MailboxKeys implements ResetInterface
{
    private const int MAX_WRAPPED = 16384;

    private const int MAX_KEY = 262144;

    /** @var array<int, list<int>> account id => holder user ids */
    private array $holders = [];

    /** @var list<int>|null */
    private ?array $keyed = null;

    public function __construct(
        private readonly MailboxKeyRepository     $keys,
        private readonly MailboxKeyCopyRepository $copies,
        private readonly ReceivingKeyRepository   $receivingKeys,
        private readonly AddressKeyRepository     $addressKeys,
        private readonly AccountRepository        $accounts,
        private readonly AccountAccessRepository  $access,
        private readonly UserRepository           $users,
        private readonly InstanceSwitches         $switches,
        private readonly EntityManagerInterface   $entityManager,
    ) {
    }

    public function reset(): void
    {
        $this->holders = [];
        $this->keyed   = null;
    }

    // ── Who ─────────────────────────────────────────────────────────────────

    /**
     * Ids of the people who should hold this mailbox's key: its owner, every
     * admin for a managed one, and every member its shares reach.
     *
     * @return list<int>
     */
    public function holderIds(Account $account): array
    {
        $id = (int) $account->id;

        if (isset($this->holders[$id])) {
            return $this->holders[$id];
        }

        $ids = [];

        // Not an organisation mailbox's holder (#1092): it is nobody, and
        // has no keyring to hold anything with.
        if (null !== $account->usr && null === $account->usr->deletedAt && false === $account->usr->mailboxHolder) {
            $ids[] = (int) $account->usr->id;
        }

        // Administrators hold the keys of the mailboxes they set up; a
        // mailbox a person shares themselves (#1094) is theirs and their
        // members' alone.
        if (true === $account->managed) {
            foreach ($this->users->findAdmins() as $admin) {
                $ids[] = (int) $admin->id;
            }
        }

        foreach ($this->access->findMemberIds([$id])[$id] ?? [] as $member) {
            $ids[] = $member;
        }

        return $this->holders[$id] = array_values(array_unique($ids));
    }

    public function isHolder(User $user, Account $account): bool
    {
        return null !== $user->id && in_array((int) $user->id, $this->holderIds($account), true);
    }

    /**
     * Ids of the accounts with a key of their own. No person's keyring covers
     * their addresses any more (Keyring::keyedAddresses()).
     *
     * @return list<int>
     */
    public function keyedAccountIds(): array
    {
        return $this->keyed ??= $this->keys->findAccountIdsWithKey();
    }

    // ── What a person sees ──────────────────────────────────────────────────

    /**
     * The person's copies, for the mailboxes they still hold — for the
     * keyring to open. A copy left behind by a share since removed is not
     * handed out, whether or not prune() has caught up with it.
     *
     * @return list<MailboxKeyCopy>
     */
    public function copiesFor(User $user): array
    {
        return array_values(array_filter(
            $this->copies->findForUser($user),
            fn (MailboxKeyCopy $copy): bool => $this->isHolder($user, $copy->mailboxKey->account),
        ));
    }

    /**
     * The owner's shared mailboxes whose members are waiting for the key the
     * owner already has (#1032): shared now, no key of their own yet, and an
     * address key of the owner's bound to one of their addresses. What the
     * owner is asked to hand over.
     *
     * @return list<array{account: Account, addressKeys: list<AddressKey>, holders: list<array{user: User, receivingKey: ?ReceivingKey}>}>
     */
    public function requestsFor(User $owner): array
    {
        $owned = [];

        // Managed ones while team features are on, and the ones they share
        // themselves (#1094) always: findSharedAmong() says which are shared.
        foreach ($this->accounts->findForUserOrdered($owner) as $account) {
            if (null !== $account->id) {
                $owned[(int) $account->id] = $account;
            }
        }

        if ([] === $owned) {
            return [];
        }

        $shared = array_diff($this->access->findSharedAmong(array_keys($owned)), $this->keyedAccountIds());

        if ([] === $shared) {
            return [];
        }

        $personal = $this->addressKeys->findForUser($owner);
        $requests = [];

        foreach ($shared as $accountId) {
            $account   = $owned[$accountId];
            $addresses = $this->addressesOf($account);
            $matching  = array_values(array_filter(
                $personal,
                static fn (AddressKey $key): bool => [] !== array_intersect($key->addresses(), $addresses),
            ));

            if ([] === $matching) {
                continue;
            }

            $requests[] = [
                'account'     => $account,
                'addressKeys' => $matching,
                'holders'     => $this->holdersWithKeys($account),
            ];
        }

        return $requests;
    }

    /**
     * Where a mailbox stands, for its page in Admin → Mailboxes.
     *
     * `waiting` says who has to act before anybody holds a key: the owner, who
     * has a key for its address to hand over; nobody, when there is a key;
     * or an admin, when the owner has none and a new one has to be made.
     *
     * @return array{keys: list<MailboxKey>, waiting: 'owner'|'admin'|null, addresses: list<string>, holders: list<array{user: User, receivingKey: ?ReceivingKey, copy: ?MailboxKeyCopy}>}
     */
    public function overview(Account $account): array
    {
        $keys      = $this->keys->findForAccount($account);
        $active    = $this->active($keys);
        $addresses = $this->addressesOf($account);
        $copies    = [];

        if (null !== $active) {
            foreach ($this->copies->findForKeys([$active]) as $copy) {
                $copies[(int) $copy->usr->id] = $copy;
            }
        }

        $waiting = null;

        if (null === $active) {
            $waiting = null !== $account->usr && false === $account->isOrganisation && $this->ownerHasKeyFor($account->usr, $addresses) ? 'owner' : 'admin';
        }

        $holders = [];

        foreach ($this->holdersWithKeys($account) as $holder) {
            $holders[] = $holder + ['copy' => $copies[(int) $holder['user']->id] ?? null];
        }

        return ['keys' => $keys, 'waiting' => $waiting, 'addresses' => $addresses, 'holders' => $holders];
    }

    /**
     * The copies the acting person's browser can hand over now: for every key
     * they hold (to their current receiving key), each holder who has a
     * receiving key but no copy made for it. Only for mailboxes they may
     * manage the keys of — an admin, or the owner. One mailbox, or every one.
     *
     * @return list<array{mailboxKey: MailboxKey, user: User, receivingKey: ReceivingKey, actorCopy: MailboxKeyCopy}>
     */
    public function pendingFor(User $actor, ?Account $only = null): array
    {
        $pending = [];

        foreach ($this->copiesFor($actor) as $actorCopy) {
            $key     = $actorCopy->mailboxKey;
            $account = $key->account;

            if (null !== $only && $account !== $only) {
                continue;
            }

            if (false === $this->mayManageKeys($actor, $account) || false === $this->isCurrent($actorCopy)) {
                continue;
            }

            $held = [];

            foreach ($this->copies->findForKeys([$key]) as $copy) {
                $held[(int) $copy->usr->id] = $copy->receivingKey;
            }

            foreach ($this->holdersWithKeys($account) as $holder) {
                $receiving = $holder['receivingKey'];

                if (null === $receiving || ($held[(int) $holder['user']->id] ?? null) === $receiving) {
                    continue;
                }

                $pending[] = ['mailboxKey' => $key, 'user' => $holder['user'], 'receivingKey' => $receiving, 'actorCopy' => $actorCopy];
            }
        }

        return $pending;
    }

    public function mayManageKeys(User $actor, Account $account): bool
    {
        // A mailbox a person shares themselves (#1094) is not an
        // administrator's to touch.
        return ($this->isAdmin($actor) && true === $account->managed) || $actor === $account->usr;
    }

    // ── Writes ──────────────────────────────────────────────────────────────

    /**
     * The owner takes their own keys for the mailbox's addresses over as its
     * keys (#1032): the browser re-locked each under a fresh token and wrapped
     * that token for every holder. The newest active one becomes the mailbox's
     * active key, the rest replaced ones (for older mail). The owner's
     * personal keys for those addresses stop being primary; they stay in the
     * owner's keyring for what they already decrypt.
     *
     * @param list<mixed> $keys   [{addressKeyId, privateKey}]
     * @param list<mixed> $copies [{fingerprint, userId, receivingKeyId, wrapped}]
     */
    public function adopt(User $owner, Account $account, array $keys, array $copies): void
    {
        if ($owner !== $account->usr) {
            throw new KeyringRefused('Only the mailbox\'s owner can hand over its key.');
        }

        if ([] !== $this->keys->findForAccount($account)) {
            throw new KeyringRefused('This mailbox has a key already.');
        }

        $addresses = $this->addressesOf($account);
        $personal  = [];

        foreach ($this->addressKeys->findForUser($owner) as $addressKey) {
            if ([] !== array_intersect($addressKey->addresses(), $addresses)) {
                $personal[(int) $addressKey->id] = $addressKey;
            }
        }

        $made = [];

        foreach ($keys as $raw) {
            $raw = is_array($raw) ? $raw : [];
            $id  = (int) ($raw['addressKeyId'] ?? 0);

            if (false === isset($personal[$id])) {
                throw new KeyringRefused('Not one of your keys for this mailbox.');
            }

            $source = $personal[$id];
            $made[] = $key = new MailboxKey(
                $account,
                $source->fingerprint,
                $source->publicKey,
                $this->armoredKey($raw['privateKey'] ?? null),
                MailboxKeyOrigin::Adopted,
                $source->expiresAt,
                $source->revocationCertificate,
                $owner,
            );

            if (true !== $this->isActivePrimary($source)) {
                $key->markReplaced();
            }

            $this->entityManager->persist($key);
        }

        if ([] === $made) {
            throw new KeyringRefused('No key to hand over.');
        }

        // Exactly one active: the newest active primary, else the newest key.
        $this->settleActive($made);

        $this->persistCopies($owner, $made, $copies, true);

        foreach ($personal as $addressKey) {
            $addressKey->markObsolete();
        }

        $this->entityManager->flush();
        $this->reset();
    }

    /**
     * A new key for a mailbox whose owner had none, made or brought in by an
     * admin's browser and wrapped there for every holder with a receiving key.
     * Also how an admin replaces a key: the one before is kept, replaced.
     *
     * @param array<mixed> $raw    {fingerprint, publicKey, privateKey, expiresAt, revocationCertificate}
     * @param list<mixed>  $copies [{fingerprint, userId, receivingKeyId, wrapped}]
     */
    public function create(User $admin, Account $account, MailboxKeyOrigin $origin, array $raw, array $copies): MailboxKey
    {
        if (false === $this->isAdmin($admin) || MailboxKeyOrigin::Adopted === $origin) {
            throw new KeyringRefused('Only an admin makes a new key for a mailbox.');
        }

        $existing = $this->keys->findForAccount($account);
        $active   = $this->active($existing);

        // While the owner has a key to hand over, a new one would split the
        // mailbox's mail between two keys. Replacing an existing key is fine.
        if (null === $active && null !== $account->usr && $this->ownerHasKeyFor($account->usr, $this->addressesOf($account))) {
            throw new KeyringRefused('The owner has a key for this mailbox to hand over.');
        }

        $fingerprint = strtolower((string) ($raw['fingerprint'] ?? ''));

        if (1 !== preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $fingerprint)) {
            throw new KeyringRefused('Expected a fingerprint.');
        }

        foreach ($existing as $key) {
            if ($key->fingerprint === $fingerprint) {
                throw new KeyringRefused('This mailbox has that key already.');
            }
        }

        $expiresAt = isset($raw['expiresAt']) && is_string($raw['expiresAt']) && '' !== $raw['expiresAt']
            ? new DateTimeImmutable($raw['expiresAt'])
            : null;

        $key = new MailboxKey(
            $account,
            $fingerprint,
            $this->armoredKey($raw['publicKey'] ?? null, 'PUBLIC'),
            $this->armoredKey($raw['privateKey'] ?? null),
            $origin,
            $expiresAt,
            isset($raw['revocationCertificate']) && is_string($raw['revocationCertificate']) ? $raw['revocationCertificate'] : null,
            $admin,
        );

        $this->entityManager->persist($key);
        $active?->markReplaced();

        $this->persistCopies($admin, [$key], $copies, true);

        $this->entityManager->flush();
        $this->reset();

        return $key;
    }

    /**
     * Copies of keys the acting person holds, for holders still waiting —
     * what a browser hands over when access is granted, or with one click on
     * the access page.
     *
     * @param list<mixed> $copies [{mailboxKeyId, userId, receivingKeyId, wrapped}]
     */
    public function handOver(User $actor, array $copies): int
    {
        $byKey = [];

        foreach ($copies as $raw) {
            $raw = is_array($raw) ? $raw : [];
            $key = $this->keys->find((int) ($raw['mailboxKeyId'] ?? 0));

            if (false === $key instanceof MailboxKey || false === $this->mayManageKeys($actor, $key->account)) {
                throw new KeyringRefused('Not a key you can hand over.');
            }

            $own = $this->copies->findOneFor($key, $actor);

            if (null === $own || false === $this->isCurrent($own) || false === $this->isHolder($actor, $key->account)) {
                throw new KeyringRefused('You do not hold this key.');
            }

            $byKey[(int) $key->id] ??= ['key' => $key, 'copies' => []];
            // The key is the one named by id; whatever fingerprint came along
            // with it is not what decides.
            $byKey[(int) $key->id]['copies'][] = ['fingerprint' => $key->fingerprint] + $raw;
        }

        $count = 0;

        foreach ($byKey as $entry) {
            $count += $this->persistCopies($actor, [$entry['key']], $entry['copies'], false);
        }

        $this->entityManager->flush();

        return $count;
    }

    /**
     * Takes copies away from people who no longer hold the mailbox: a share
     * removed, a group left, an admin who is not one any more. Not while team
     * features are off — that pauses shares rather than ending them, and
     * copiesFor() already hands nothing to a paused member.
     */
    public function prune(?Account $account = null): int
    {
        if (false === $this->switches->teamFeatures()) {
            return 0;
        }

        $this->reset();

        $keys   = null === $account ? $this->keys->findAllWithAccounts() : $this->keys->findForAccount($account);
        $pruned = 0;

        foreach ($this->copies->findForKeys($keys) as $copy) {
            if (false === in_array((int) $copy->usr->id, $this->holderIds($copy->mailboxKey->account), true)) {
                $this->entityManager->remove($copy);
                $pruned++;
            }
        }

        if (0 < $pruned) {
            $this->entityManager->flush();
        }

        return $pruned;
    }

    // ── Private ─────────────────────────────────────────────────────────────

    private function isAdmin(User $user): bool
    {
        return in_array(User::ROLE_ADMIN, $user->getRoles(), true);
    }

    /**
     * The mailbox's addresses, lower-cased, that are addresses at all.
     *
     * @return list<string>
     */
    private function addressesOf(Account $account): array
    {
        $addresses = [];

        foreach ($account->ownedAddresses as $address) {
            $address = strtolower($address);

            if (false !== filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }

    /** @param list<string> $addresses */
    private function ownerHasKeyFor(User $owner, array $addresses): bool
    {
        foreach ($this->addressKeys->findForUser($owner) as $key) {
            if ([] !== array_intersect($key->addresses(), $addresses)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Each holder with their current receiving key, or null while they have
     * none yet (never signed in, or no encryption set up).
     *
     * @return list<array{user: User, receivingKey: ?ReceivingKey}>
     */
    private function holdersWithKeys(Account $account): array
    {
        $ids = $this->holderIds($account);

        if ([] === $ids) {
            return [];
        }

        $receiving = $this->receivingKeys->findCurrentFor($ids);
        $holders   = [];

        foreach ($this->users->findBy(['id' => $ids], ['id' => 'ASC']) as $user) {
            if (null !== $user->deletedAt) {
                continue;
            }

            $holders[] = ['user' => $user, 'receivingKey' => $receiving[(int) $user->id] ?? null];
        }

        return $holders;
    }

    /** @param list<MailboxKey> $keys */
    private function active(array $keys): ?MailboxKey
    {
        foreach ($keys as $key) {
            if (MailboxKeyStatus::Active === $key->status) {
                return $key;
            }
        }

        return null;
    }

    /** @param list<MailboxKey> $made */
    private function settleActive(array $made): void
    {
        $active = array_values(array_filter($made, static fn (MailboxKey $key): bool => MailboxKeyStatus::Active === $key->status));
        $chosen = end($active) ?: end($made);

        foreach ($made as $key) {
            if ($key !== $chosen) {
                $key->markReplaced();
            } else {
                $key->restoreStatus(MailboxKeyStatus::Active);
            }
        }
    }

    private function isActivePrimary(AddressKey $key): bool
    {
        if (AddressKeyStatus::Active !== $key->status) {
            return false;
        }

        foreach ($key->bindings as $binding) {
            if (true === $binding->isPrimary) {
                return true;
            }
        }

        return false;
    }

    /** Whether a copy was made for its holder's current receiving key. */
    private function isCurrent(MailboxKeyCopy $copy): bool
    {
        $current = $this->receivingKeys->findCurrentFor([(int) $copy->usr->id])[(int) $copy->usr->id] ?? null;

        return $current === $copy->receivingKey;
    }

    /**
     * Writes copies after checking each one: for a key in hand, for a holder
     * of its mailbox, to that holder's current receiving key. With
     * $mustIncludeActor the acting person's own copy has to be among them —
     * a key nobody can open would be worse than none.
     *
     * @param list<MailboxKey> $keys
     * @param list<mixed>      $copies
     */
    private function persistCopies(User $actor, array $keys, array $copies, bool $mustIncludeActor): int
    {
        $byFingerprint = [];

        foreach ($keys as $key) {
            $byFingerprint[$key->fingerprint] = $key;
        }

        $holderIds = $this->holderIds($keys[0]->account);
        $current   = $this->receivingKeys->findCurrentFor($holderIds);
        $seen      = [];
        $count     = 0;

        foreach ($copies as $raw) {
            $raw    = is_array($raw) ? $raw : [];
            $key    = $byFingerprint[strtolower((string) ($raw['fingerprint'] ?? ''))] ?? null;
            $userId = (int) ($raw['userId'] ?? 0);

            if (null === $key) {
                throw new KeyringRefused('A copy for a key that is not being handed over.');
            }

            if (false === in_array($userId, $holderIds, true)) {
                throw new KeyringRefused('A copy for somebody who does not hold this mailbox.');
            }

            $receiving = $current[$userId] ?? null;

            if (null === $receiving || (int) $receiving->id !== (int) ($raw['receivingKeyId'] ?? 0)) {
                throw new KeyringRefused('A copy for a receiving key that is not the person\'s current one.');
            }

            $wrapped = $raw['wrapped'] ?? null;

            if (false === is_string($wrapped) || strlen($wrapped) > self::MAX_WRAPPED || false === str_starts_with($wrapped, '-----BEGIN PGP MESSAGE-----')) {
                throw new KeyringRefused('Expected a key encrypted to a receiving key.');
            }

            $seenKey = $key->fingerprint . ':' . $userId;

            if (isset($seen[$seenKey])) {
                throw new KeyringRefused('Two copies for one person.');
            }

            $seen[$seenKey] = true;

            $copy = null === $key->id ? null : $this->copies->findOneFor($key, $receiving->usr);

            if (null === $copy) {
                $this->entityManager->persist(new MailboxKeyCopy($key, $receiving, $wrapped, $actor));
            } else {
                $copy->rewrap($receiving, $wrapped, $actor);
            }

            $count++;
        }

        if (true === $mustIncludeActor) {
            foreach ($keys as $key) {
                if (false === isset($seen[$key->fingerprint . ':' . $actor->id])) {
                    throw new KeyringRefused('Your own copy is missing: nobody could open this key.');
                }
            }
        }

        return $count;
    }

    private function armoredKey(mixed $value, string $kind = 'PRIVATE'): string
    {
        if (false === is_string($value) || strlen($value) > self::MAX_KEY || false === str_starts_with($value, sprintf('-----BEGIN PGP %s KEY BLOCK-----', $kind))) {
            throw new KeyringRefused(sprintf('Expected an armored %s key.', strtolower($kind)));
        }

        return $value;
    }
}

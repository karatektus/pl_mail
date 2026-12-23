<?php

declare(strict_types=1);

namespace App\Repository\Mail\SenderException;

use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\SenderException;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The per-sender exceptions: "Always show images from …" (#807) and "Always
 * show … as sent" (#1181). Every method takes the purpose, and reads or
 * writes that list only.
 *
 * An address is trusted by an entry for itself, by a pattern that matches it
 * (`invoice+*@stripe.com`) or by one for its domain (`*@stripe.com`, #807).
 * Addresses and domains are looked up together by value. Patterns cannot be
 * looked up that way, so a user's patterns are read in a second query and
 * tried in PHP, only when an address is left that nothing else trusts. A user
 * has a handful of them at most; they are typed in by hand.
 *
 * @extends ServiceEntityRepository<SenderException>
 */
class SenderExceptionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SenderException::class);
    }

    public function isTrusted(User $user, SenderExceptionPurpose $purpose, ?string $address): bool
    {
        return null !== $this->entryTrusting($user, $purpose, $address);
    }

    /**
     * The entry that trusts an address: the address itself when it has one,
     * else a pattern, else its domain's, else null. The narrowest wins, being
     * the one the line under the message should name.
     */
    public function entryTrusting(User $user, SenderExceptionPurpose $purpose, ?string $address): ?string
    {
        return $this->findTrustedAmong($user, $purpose, [AddressHelper::email($address)])[AddressHelper::email($address)] ?? null;
    }

    /**
     * entryTrusting() for a whole conversation at once — see ThreadSenderFacts.
     *
     * @param list<string> $addresses already normalised with AddressHelper::email()
     *
     * @return array<string, string> trusted address => the entry that trusts it
     */
    public function findTrustedAmong(User $user, SenderExceptionPurpose $purpose, array $addresses): array
    {
        $candidates = [];

        foreach ($addresses as $address) {
            if ('' === $address) {
                continue;
            }

            $candidates[$address] = true;
            $domain               = SenderException::domainEntryFor($address);

            if (null !== $domain) {
                $candidates[$domain] = true;
            }
        }

        if ([] === $candidates) {
            return [];
        }

        $stored = [];

        foreach ($this->findBy(['usr' => $user, 'purpose' => $purpose, 'address' => array_keys($candidates)]) as $sender) {
            $stored[$sender->address] = true;
        }

        $trusted  = [];
        $patterns = null;

        foreach ($addresses as $address) {
            if ('' === $address) {
                continue;
            }

            if (isset($stored[$address])) {
                $trusted[$address] = $address;

                continue;
            }

            $patterns ??= $this->findPatterns($user, $purpose);

            foreach ($patterns as $pattern) {
                if (true === SenderException::patternMatches($pattern, $address)) {
                    $trusted[$address] = $pattern;

                    continue 2;
                }
            }

            $domain = SenderException::domainEntryFor($address);

            if (null !== $domain && isset($stored[$domain])) {
                $trusted[$address] = $domain;
            }
        }

        return $trusted;
    }

    /**
     * A user's pattern entries: a `*` somewhere, and not the `*@` of a domain.
     * The star is no wildcard to LIKE, so it is searched for as itself.
     *
     * @return list<string>
     */
    private function findPatterns(User $user, SenderExceptionPurpose $purpose): array
    {
        return array_map(
            static fn (array $row): string => (string) $row['address'],
            $this->createQueryBuilder('trusted')
                ->select('trusted.address')
                ->andWhere('trusted.usr = :user')
                ->andWhere('trusted.purpose = :purpose')
                ->andWhere("trusted.address LIKE '%*%'")
                ->andWhere("trusted.address NOT LIKE '*@%'")
                ->setParameter('user', $user)
                ->setParameter('purpose', $purpose)
                ->getQuery()
                ->getArrayResult(),
        );
    }

    /**
     * Every entry a user has, for the settings card: domains first, since one
     * of those covers the most, then patterns, then addresses, each
     * alphabetical.
     *
     * @return list<SenderException>
     */
    public function findForUser(User $user, SenderExceptionPurpose $purpose): array
    {
        $entries = $this->findBy(['usr' => $user, 'purpose' => $purpose], ['address' => 'ASC']);
        $rank    = static fn (SenderException $entry): int => $entry->isDomain ? 0 : ($entry->isPattern ? 1 : 2);

        usort($entries, static fn (SenderException $a, SenderException $b): int => $rank($a) <=> $rank($b));

        return $entries;
    }

    /** Whether a user's list for a purpose holds this exact entry, as stored. */
    public function hasEntry(User $user, SenderExceptionPurpose $purpose, string $entry): bool
    {
        return null !== $this->findOneBy(['usr' => $user, 'purpose' => $purpose, 'address' => $entry]);
    }

    /** The sender of a message, trusted. */
    public function trust(User $user, SenderExceptionPurpose $purpose, ?string $address): void
    {
        if (null === $address || false === AddressHelper::isValidEmail($address)) {
            return;
        }

        $this->add($user, $purpose, $address);
    }

    /** Everyone at the sender's domain, trusted. */
    public function trustDomain(User $user, SenderExceptionPurpose $purpose, ?string $address): void
    {
        $entry = SenderException::domainEntryFor($address);

        if (null !== $entry) {
            $this->add($user, $purpose, $entry);
        }
    }

    /**
     * An entry as typed into the settings card, or as built by the two above.
     * False when the input means no entry at all.
     *
     * Idempotent by construction. The unique constraint is the arbiter rather
     * than a preceding SELECT: two tabs on the same message, or a double click,
     * both reach here and one of them loses the race — which is a caught
     * exception and a no-op, not a 500 in front of someone who did nothing
     * wrong.
     */
    public function add(User $user, SenderExceptionPurpose $purpose, string $input): bool
    {
        $entry = SenderException::entryFor($input);

        if (null === $entry) {
            return false;
        }

        $entity          = new SenderException();
        $entity->usr     = $user;
        $entity->purpose = $purpose;
        $entity->address = $entry;

        $manager = $this->getEntityManager();

        try {
            $manager->persist($entity);
            $manager->flush();
        } catch (UniqueConstraintViolationException) {
            // Already trusted. The desired state is the state we are in.
            $manager->detach($entity);
        }

        return true;
    }

    /**
     * "Stop showing" on a message: whatever trusts its sender goes, the
     * address's own entry, every pattern matching it and its domain's alike.
     * Removing only the one named would leave the images loading, which is
     * the opposite of what was asked.
     */
    public function distrust(User $user, SenderExceptionPurpose $purpose, ?string $address): void
    {
        $address = AddressHelper::email($address);

        if ('' === $address) {
            return;
        }

        $entries = array_filter([$address, SenderException::domainEntryFor($address)]);

        foreach ($this->findPatterns($user, $purpose) as $pattern) {
            if (true === SenderException::patternMatches($pattern, $address)) {
                $entries[] = $pattern;
            }
        }

        foreach ($this->findBy(['usr' => $user, 'purpose' => $purpose, 'address' => array_values($entries)]) as $existing) {
            $this->getEntityManager()->remove($existing);
        }

        $this->getEntityManager()->flush();
    }

    /** One entry off a settings card. Someone else's id, or another list's, removes nothing. */
    public function removeEntry(User $user, SenderExceptionPurpose $purpose, int $id): void
    {
        $existing = $this->findOneBy(['usr' => $user, 'purpose' => $purpose, 'id' => $id]);

        if (null !== $existing) {
            $this->getEntityManager()->remove($existing);
            $this->getEntityManager()->flush();
        }
    }

    /** Every exception a user has made for one purpose, forgotten. */
    public function deleteForUser(User $user, SenderExceptionPurpose $purpose): void
    {
        $this->getEntityManager()->createQuery(
            'DELETE FROM ' . SenderException::class . ' trusted WHERE trusted.usr = :user AND trusted.purpose = :purpose',
        )->setParameter('user', $user)->setParameter('purpose', $purpose)->execute();
    }
}

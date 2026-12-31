<?php

declare(strict_types=1);

namespace App\Entity\User;

use App\Domain\Enum\User\ApiTokenScope;
use App\Domain\Trait\TimestampableTrait;
use App\Entity\Mail\Account;
use App\Repository\User\ApiToken\ApiTokenRepository;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An app password: a long-lived, user-scoped credential a third-party mail
 * client uses against /jmap, in place of the short-lived JWT the first-party
 * app will use.
 *
 * Only a SHA-256 hash of the secret is stored, and the secret is shown exactly
 * once at creation. SHA-256 rather than a password hasher on purpose: the
 * secret is 32 bytes of CSPRNG output, so it has nothing to brute-force and
 * needs no key stretching — and unlike bcrypt, a plain digest can be looked up
 * by an indexed equality match instead of scanning every row on every request.
 *
 * Scope is the User, not an Account, matching the JMAP Session object: one
 * credential enumerates every connected mail account.
 */
#[ORM\Entity(repositoryClass: ApiTokenRepository::class)]
#[ORM\Table(name: 'api_token')]
#[ORM\UniqueConstraint(name: 'uniq_api_token_hash', columns: ['token_hash'])]
#[ORM\Index(name: 'idx_api_token_user', columns: ['usr_id'])]
#[ORM\HasLifecycleCallbacks]
class ApiToken
{
    use TimestampableTrait;

    /**
     * Marks our own credentials so the authenticator can tell an app password
     * from a JWT by inspection, and so a leaked one is greppable.
     */
    public const string PREFIX = 'plmail_';

    /** Bytes of entropy behind the secret. */
    private const int SECRET_BYTES = 32;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'usr_id', nullable: false, onDelete: 'CASCADE')]
    public private(set) User $usr;

    /** What the user called it, e.g. "iPhone — Sterna". */
    #[ORM\Column(length: 100)]
    public string $name {
        set {
            $this->name = mb_substr(trim($value), 0, 100);
        }
    }

    #[ORM\Column(name: 'token_hash', length: 64)]
    public private(set) string $tokenHash;

    /**
     * First few characters of the secret, kept in clear so the list can show
     * which credential is which without being able to reconstruct it.
     */
    #[ORM\Column(length: 16)]
    public private(set) string $hint;

    #[ORM\Column(nullable: true)]
    public ?DateTimeImmutable $lastUsedAt = null;

    /**
     * What this credential may do, as {@see ApiTokenScope} values.
     *
     * A jsonb list rather than a bitmask or three booleans, following the
     * settings bag on Account: a future capability is then an addition rather
     * than a migration, and a value this version does not recognise is dropped
     * by ApiTokenScope::fromStored() instead of being guessed at.
     *
     * The default is empty, which means a token can do nothing — the safe
     * direction for a credential. Every caller that mints one must grant
     * explicitly; the settings page does, and the migration backfills the ones
     * that predate scopes with all of them.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSONB, options: ['default' => '[]'])]
    private array $scopes = [];

    #[ORM\Column(nullable: true)]
    public private(set) ?DateTimeImmutable $revokedAt = null;

    public function __construct(User $usr, string $name)
    {
        $this->usr = $usr;
        $this->name = '' === trim($name) ? 'App password' : $name;
    }

    /**
     * Mint a new credential. Returns the entity plus the one and only copy of
     * the plaintext secret — it is never recoverable afterwards.
     *
     * $scopes is required rather than defaulted on purpose. Every caller has
     * to say what the credential may do; there is no "sensible default" that
     * is safe for both a phone and an automation. The settings page passes
     * what the person ticked, and the pairing flow passes everything, because
     * a paired app is the person's own client.
     *
     * @param list<ApiTokenScope> $scopes
     *
     * @return array{token:self,secret:string}
     */
    public static function create(User $usr, string $name, array $scopes): array
    {
        $token = new self($usr, $name);
        $token->grantedScopes = $scopes;
        $secret = self::PREFIX.bin2hex(random_bytes(self::SECRET_BYTES));

        $token->tokenHash = self::hash($secret);
        $token->hint = substr($secret, strlen(self::PREFIX), 6);

        return ['token' => $token, 'secret' => $secret];
    }

    /**
     * Rebuild a credential that already exists somewhere else, from its stored
     * hash rather than from a new secret.
     *
     * The counterpart of create(), and deliberately not a variant of it: this
     * one mints nothing. A config backup carries app passwords as the digests
     * they are stored as, because the plaintext was shown once at creation and
     * has not existed since — so a restore either puts the same digest back or
     * silently signs out every JMAP client the installation had. Reissuing
     * would be worse than dropping them: the operator would see the same number
     * of app passwords with the same names, and none of the phones would
     * connect.
     *
     * `revokedAt` travels with the row for the same reason: a revocation is a
     * decision, and one that came back undone would be a working credential
     * somebody had deliberately killed.
     *
     * @see \App\Service\Backup\ConfigBackupUserRestorer the only caller
     */
    public static function restore(
        User $usr,
        string $name,
        string $tokenHash,
        string $hint,
        ?DateTimeImmutable $lastUsedAt,
        ?DateTimeImmutable $revokedAt,
        ?DateTimeImmutable $createdAt = null,
        ?array $scopes = null,
    ): self {
        $token = new self($usr, $name);

        // Null means a backup written before scopes existed, whose tokens had
        // all of them. Falling back to "none" would restore every client as
        // read-only and look like a broken restore rather than an old document.
        $token->grantedScopes = $scopes ?? ApiTokenScope::all();

        $token->tokenHash  = $tokenHash;
        $token->hint       = $hint;
        $token->lastUsedAt = $lastUsedAt;
        $token->revokedAt  = $revokedAt;

        // The export has always written this and the restore has always thrown
        // it away, leaving TimestampableTrait to stamp the moment of the
        // restore instead — so every app password came back created today, and
        // the settings page, which orders by it, listed them in an order their
        // owner never had. The user row beside them already solves this with
        // restoreCreatedAt(); this was inconsistency rather than policy.
        //
        // Nullable and defaulted, because a version 1 or 2 document may not
        // carry it and the trait's own stamp is the right answer then.
        if (null !== $createdAt) {
            $token->createdAt = $createdAt;
        }

        return $token;
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * What this credential may do.
     *
     * Filtered on the way out as well as in: the column is jsonb, and a value
     * that is not a list of known scopes must not reach a comparison. An empty
     * answer is the correct reading of a token nobody has granted anything to.
     *
     * @var list<ApiTokenScope>
     */
    public array $grantedScopes {
        get => ApiTokenScope::fromStored($this->scopes);
        set (array $scopes) {
            $this->scopes = ApiTokenScope::toStored($scopes);
        }
    }

    /**
     * Whether this credential holds a capability.
     *
     * The one question JmapProcessor asks. Named with has- rather than is- so
     * the call site reads as the sentence it is: a token *has* the read scope.
     */
    public function hasScope(ApiTokenScope $scope): bool
    {
        return in_array($scope, $this->grantedScopes, true);
    }

    /**
     * Grant a capability. Idempotent, so a settings form that submits the same
     * set twice is not an error.
     */
    public function grantScope(ApiTokenScope $scope): static
    {
        $scopes = $this->grantedScopes;

        if (false === in_array($scope, $scopes, true)) {
            $scopes[] = $scope;
        }

        $this->grantedScopes = $scopes;

        return $this;
    }

    public function revokeScope(ApiTokenScope $scope): static
    {
        $this->grantedScopes = array_values(array_filter(
            $this->grantedScopes,
            static fn (ApiTokenScope $held): bool => $held !== $scope,
        ));

        return $this;
    }

    /**
     * Grant every capability — what a token created before scopes existed is
     * given by the migration, and what the settings page's default ticks.
     */
    public function grantAllScopes(): static
    {
        $this->grantedScopes = ApiTokenScope::all();

        return $this;
    }

    /**
     * Whether this credential holds every capability there is.
     *
     * What a paired device and a token minted before scopes existed both are,
     * and the bar for surfaces the scopes do not describe — CalDAV writes:
     * there is no calendar scope, so only a credential nobody narrowed may
     * change a calendar, and a read-only one cannot slip past its scopes by
     * speaking CalDAV instead of JMAP.
     */
    public function isUnrestricted(): bool
    {
        foreach (ApiTokenScope::all() as $scope) {
            if (false === $this->hasScope($scope)) {
                return false;
            }
        }

        return true;
    }

    /** Whether this credential was minted with nothing granted at all. */
    public function hasNoScopes(): bool
    {
        return [] === $this->grantedScopes;
    }

    public function revoke(): static
    {
        $this->revokedAt ??= new DateTimeImmutable();

        return $this;
    }

    /**
     * Stays a method rather than becoming a property: this reads a timestamp
     * and answers a question about it. A predicate over non-boolean state is
     * an interpretation, not a plain read, and only a plain read is a property.
     */
    public function isActive(): bool
    {
        return null === $this->revokedAt;
    }

    /**
     * How the secret is shown in listings once it can no longer be displayed.
     *
     * Virtual, so there is no column behind it — Doctrine refuses to map a
     * property whose hooks do not touch a backing store, which is exactly what
     * a derived value should be.
     */
    public string $masked {
        get => self::PREFIX.$this->hint.'…';
    }
}

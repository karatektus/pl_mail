<?php

declare(strict_types=1);

namespace App\Entity\Mail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Domain\Trait\TimestampableTrait;
use App\Repository\Mail\EmailAlias\EmailAliasRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One email address belonging to an Account's mailbox. An account has many;
 * they share one inbox. Modelled as a first-class row (not a JSON blob) so
 * ownership matching can look an account up by address in SQL if needed, and
 * so this generalises to Gmail send-as addresses later.
 */
#[ORM\Entity(repositoryClass: EmailAliasRepository::class)]
#[ORM\Table(name: 'email_alias')]
#[ORM\UniqueConstraint(name: 'uniq_email_alias_account_address', columns: ['account_id', 'address'])]
#[ORM\Index(name: 'idx_email_alias_address', columns: ['address'])]
#[ORM\HasLifecycleCallbacks]
class EmailAlias
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'aliases')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public private(set) ?Account $account = null;

    #[ORM\Column(length: 320)]
    public private(set) string $address {
        set {
            $this->address = self::normalize($value);
        }
    }

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $displayName {
        set {
            $this->displayName = null !== $value && '' !== trim($value) ? trim($value) : null;
        }
    }

    /**
     * More names this address sends under, besides $displayName (#764).
     *
     * One address, several signatures in the From line: `a@mail.com` as "A"
     * one day and as "Arnaud" the next, without renaming the alias between
     * the two. Each name is a From option of its own in the composer and an
     * identity of its own over JMAP; the address's signature, default Bcc and
     * read-receipt mode are shared by all of them, because those belong to the
     * mailbox the mail comes from rather than to the name on it.
     *
     * A list on the row rather than a second alias row with the same address,
     * because `uniq_email_alias_account_address` is what keeps "which alias is
     * this address" a question with one answer — ownership matching, the reply
     * address and every per-alias setting key off it. A second row would have
     * made each of those pick one.
     *
     * Written through addOtherName() and removeOtherName() only, so the list
     * stays trimmed, free of duplicates and free of the main name.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    public private(set) array $otherNames = [];

    /**
     * How many other names one address may carry. A From menu with more lines
     * for one address than this stops being a menu; the number is a guard
     * against a client filling it, not a product limit anybody should meet.
     */
    public const int MAX_OTHER_NAMES = 10;

    #[ORM\Column(length: 20, enumType: EmailAliasStatus::class)]
    public EmailAliasStatus $status = EmailAliasStatus::Active;

    #[ORM\Column(length: 20, enumType: EmailAliasSource::class)]
    public private(set) EmailAliasSource $source = EmailAliasSource::Manual;

    public function __construct(
        Account          $account,
        string           $address,
        EmailAliasSource $source,
        EmailAliasStatus $status = EmailAliasStatus::Active,
        ?string          $displayName = null,
    ) {
        $this->account     = $account;
        $this->address     = $address;
        $this->source      = $source;
        $this->status      = $status;
        $this->displayName = $displayName;
    }

    public static function normalize(string $address): string
    {
        return strtolower(trim($address));
    }

    /**
     * A sender name as it may be stored: control characters gone, trimmed,
     * at most 255 characters, or null when nothing is left.
     *
     * The name ends up in a header, and although the mailer encodes it, a
     * line break kept here would also be drawn in the From menu and published
     * to JMAP clients, none of which expect one.
     */
    public static function cleanName(?string $name): ?string
    {
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $name));

        return '' === $name ? null : mb_substr($name, 0, 255);
    }

    /**
     * Add a name this address may send under. Returns false, and changes
     * nothing, for an empty name, the main name, one already listed, or one
     * past MAX_OTHER_NAMES.
     */
    public function addOtherName(?string $name): bool
    {
        $name = self::cleanName($name);

        if (null === $name || $name === $this->displayName || true === in_array($name, $this->otherNames, true)) {
            return false;
        }

        if (count($this->otherNames) >= self::MAX_OTHER_NAMES) {
            return false;
        }

        $this->otherNames = [...$this->otherNames, $name];

        return true;
    }

    public function removeOtherName(string $name): void
    {
        $this->otherNames = array_values(array_filter(
            $this->otherNames,
            static fn (string $existing): bool => $existing !== $name,
        ));
    }

    /**
     * Replace one other name with another in place, keeping its position in
     * the From menu. False when the new name is refused for any reason
     * addOtherName() gives.
     */
    public function renameOtherName(string $from, ?string $to): bool
    {
        $position = array_search($from, $this->otherNames, true);
        $to       = self::cleanName($to);

        if (false === $position || null === $to || $to === $this->displayName) {
            return false;
        }

        if ($to !== $from && true === in_array($to, $this->otherNames, true)) {
            return false;
        }

        $names            = $this->otherNames;
        $names[$position] = $to;
        $this->otherNames = $names;

        return true;
    }

    /** Whether this address may send under $name: its main name or one of the others. */
    public function sendsUnder(?string $name): bool
    {
        return null !== $name && ($name === $this->displayName || true === in_array($name, $this->otherNames, true));
    }
}

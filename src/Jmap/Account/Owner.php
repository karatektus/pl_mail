<?php

declare(strict_types=1);

namespace App\Jmap\Account;

use App\Entity\AddressBook\AddressBook;
use App\Entity\Calendar\Calendar;
use App\Entity\Integration\Integration;
use App\Entity\Mail\Account;
use App\Entity\Task\TaskList;
use App\Entity\User\User;

/**
 * The JMAP account a calendar, task list or address book is published under:
 * the thing it belongs to.
 *
 * A calendar, list or book belongs to a mail account, to a connection, or to
 * nobody but the user — and that is the account a client finds it in. A mail
 * account is the account it already is, under its own id. A connection that
 * carries calendars, task lists or address books but no mail is an account of
 * its own, `c<id>`. Everything plMail keeps for the user alone — the default
 * calendar, the user's own calendars and lists, the plMail address book — is
 * the one `local` account.
 *
 * Before this, one mail account served all of them, chosen as "the user's
 * first", which was no particular account: Doctrine returned them in whatever
 * order the database did, the Session and a method could disagree, and a
 * client that cached calendars per account kept every account's copy. Owning
 * each collection by what it belongs to makes the answer a property of the row
 * rather than of a query's order (pl_mail#923).
 *
 * Compared by id(), which is the whole identity: two Owner objects for the same
 * account are the same owner.
 */
final readonly class Owner
{
    public const string LOCAL = 'local';

    /** The prefix of a connection's account id; mail account ids are digits. */
    public const string CONNECTION_PREFIX = 'c';

    private function __construct(
        public ?Account $account,
        public ?Integration $integration,
        public ?User $sharedBy = null,
        public bool $writable = true,
    ) {
    }

    /**
     * A shared mailbox's account, reached by a member (#1073): its
     * calendars, task lists and address books are its owner's — the ones on
     * this mail account — so a method reads and logs them as the owner
     * (actingUser()), and writes only when the member may organize the
     * mailbox and the collection is not read-only.
     */
    public static function shared(Account $account, User $owner, bool $writable): self
    {
        return new self($account, null, $owner, $writable);
    }

    /**
     * Whose collections and change log a method reads: the mailbox owner's
     * on a shared account, else the person asking.
     */
    public function actingUser(User $user): User
    {
        return $this->sharedBy ?? $user;
    }

    public function isShared(): bool
    {
        return null !== $this->sharedBy;
    }

    public static function mail(Account $account): self
    {
        return new self($account, null);
    }

    public static function connection(Integration $integration): self
    {
        return new self(null, $integration);
    }

    public static function local(): self
    {
        return new self(null, null);
    }

    /**
     * Who holds a calendar, a task list or an address book. The mail account
     * first: a row naming both was made by a mail account's own grant, and
     * that account is where its user looks for it. No book at all is a
     * contact in the plMail address book, which is local.
     */
    public static function of(Calendar|TaskList|AddressBook|null $collection): self
    {
        if (null === $collection) {
            return self::local();
        }

        if (null !== $collection->account) {
            return self::mail($collection->account);
        }

        if (null !== $collection->integration) {
            return self::connection($collection->integration);
        }

        return self::local();
    }

    /**
     * The id for a pair of foreign keys as a query returns them, without
     * loading either row.
     */
    public static function idFor(?int $accountId, ?int $integrationId): string
    {
        if (null !== $accountId) {
            return (string) $accountId;
        }

        if (null !== $integrationId) {
            return self::CONNECTION_PREFIX . $integrationId;
        }

        return self::LOCAL;
    }

    /** The JMAP accountId. */
    public function id(): string
    {
        return self::idFor($this->account?->id, $this->integration?->id);
    }

    public function owns(Calendar|TaskList|AddressBook|null $collection): bool
    {
        return self::of($collection)->id() === $this->id();
    }

    public function isLocal(): bool
    {
        return null === $this->account && null === $this->integration;
    }

    /** The account's name in the Session, which is what a client labels it with. */
    public function name(string $localName): string
    {
        if (null !== $this->account) {
            return (string) ($this->account->label ?? $this->account->email);
        }

        if (null !== $this->integration) {
            return $this->integration->name;
        }

        return $localName;
    }
}

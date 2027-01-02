<?php

declare(strict_types=1);

namespace App\Domain\DTO\Mail;

use App\Domain\Enum\Mail\StartMailboxKind;

/**
 * The place plMail opens on (#1403): the Inbox, All Mail, Starred, one unified
 * inbox or one label row.
 *
 * Written as one string — `inbox`, `all`, `starred`, `inbox:12`,
 * `label:Clients/Acme` — because the web's settings, the JMAP Preferences
 * object and the backup all carry it as a value, and a string is what the
 * three have in common. The apps read the same string and open the same place.
 *
 * Only the spelling is checked here. Whether unified inbox 12 or the label
 * "Clients/Acme" still exists is a question for the moment plMail opens
 * (StartMailboxResolver), because either can go away after the choice was
 * made, and the answer then is the Inbox rather than an error.
 */
final readonly class StartMailbox
{
    private function __construct(
        public StartMailboxKind $kind,
        public ?string          $target = null,
    ) {}

    public static function inbox(): self
    {
        return new self(StartMailboxKind::Inbox);
    }

    public static function unifiedInbox(int $id): self
    {
        return new self(StartMailboxKind::UnifiedInbox, (string) $id);
    }

    public static function label(string $path): self
    {
        return new self(StartMailboxKind::Label, $path);
    }

    /**
     * Whatever was stored or sent, or null when it is not a place.
     *
     * Null (nothing stored) is the Inbox, which is what plMail opened on
     * before this setting existed.
     */
    public static function parse(?string $value): ?self
    {
        if (null === $value) {
            return self::inbox();
        }

        $plain = StartMailboxKind::tryFrom($value);

        if (null !== $plain && false === $plain->takesTarget()) {
            return new self($plain);
        }

        foreach ([StartMailboxKind::UnifiedInbox, StartMailboxKind::Label] as $kind) {
            if (false === str_starts_with($value, $kind->value)) {
                continue;
            }

            $target = substr($value, strlen($kind->value));

            // An inbox is an id; a label any path that is not blank.
            $valid = StartMailboxKind::UnifiedInbox === $kind
                ? 1 === preg_match('/^[1-9][0-9]*$/', $target)
                : '' !== trim($target);

            return true === $valid ? new self($kind, $target) : null;
        }

        return null;
    }

    public function value(): string
    {
        return $this->kind->value . ($this->target ?? '');
    }

    public function isInbox(): bool
    {
        return StartMailboxKind::Inbox === $this->kind;
    }
}

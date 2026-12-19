<?php

declare(strict_types=1);

namespace App\Domain\Enum\Policy;

/**
 * One thing an administrator can allow or forbid (#596).
 *
 * Every value is a short string, so one column holds them all: the feature
 * switches are "on" or "off", adding mailboxes is "yes", "domains" or "no",
 * and the mailbox limit is a number or "" for none. The enum says which
 * values a key takes, which it starts at, and — because a person in several
 * groups gets the most permissive of them — how to rank two of them.
 *
 * MailboxDomains is the odd one out: not something to allow or forbid but the
 * list "only these domains" refers to. It is kept here, and in the same table,
 * so the backup and the page have one list of policy rows rather than two; it
 * is only ever set for everyone.
 */
enum PolicyKey: string
{
    case OwnMailboxes   = 'own_mailboxes';
    case OAuth          = 'oauth';
    case MaxMailboxes   = 'max_mailboxes';
    case ManagedServerSettings = 'managed_server_settings';
    case ShareOwnMailboxes = 'share_own_mailboxes';
    case Ai             = 'ai';
    case Rules          = 'rules';
    case Templates      = 'templates';
    case Labels         = 'labels';
    case Encryption     = 'encryption';
    case Integrations   = 'integrations';
    case Groupware      = 'groupware';
    case Signature      = 'signature';
    case MailboxDomains = 'mailbox_domains';

    public const string ON  = 'on';
    public const string OFF = 'off';

    public const string OWN_YES     = 'yes';
    public const string OWN_DOMAINS = 'domains';
    public const string OWN_NO      = 'no';

    /** The limits offered in the select; "" is none. */
    public const array MAX_CHOICES = ['', '1', '2', '3', '5', '10', '25'];

    /**
     * The keys a page lists, in the order it lists them: what may be added
     * first, then the switches in the order the settings tree meets them.
     *
     * @return list<self>
     */
    public static function listed(): array
    {
        return [
            self::OwnMailboxes,
            self::OAuth,
            self::MaxMailboxes,
            self::ManagedServerSettings,
            self::ShareOwnMailboxes,
            self::Ai,
            self::Rules,
            self::Templates,
            self::Labels,
            self::Encryption,
            self::Integrations,
            self::Groupware,
            self::Signature,
        ];
    }

    /** An on/off switch over a feature, as opposed to a rule about mailboxes. */
    public function isFeature(): bool
    {
        return match ($this) {
            self::Ai, self::Rules, self::Templates, self::Labels, self::Encryption,
            self::Integrations, self::Groupware, self::Signature => true,
            self::OwnMailboxes, self::OAuth, self::MaxMailboxes, self::ManagedServerSettings,
            self::ShareOwnMailboxes, self::MailboxDomains => false,
        };
    }

    /** Whether a group or a person can be given their own value. */
    public function isOverridable(): bool
    {
        return self::MailboxDomains !== $this;
    }

    /**
     * What applies when nobody set anything: everything allowed, which is
     * what plMail was before policies existed — but for the server settings
     * of a managed mailbox (#988), which an administrator set up so that its
     * owner would not have to, and which are off until somebody allows them.
     */
    public function defaultValue(): string
    {
        return match ($this) {
            self::OwnMailboxes => self::OWN_YES,
            self::ManagedServerSettings => self::OFF,
            self::MaxMailboxes, self::MailboxDomains => '',
            self::OAuth, self::ShareOwnMailboxes, self::Ai, self::Rules, self::Templates, self::Labels, self::Encryption,
            self::Integrations, self::Groupware, self::Signature => self::ON,
        };
    }

    /**
     * The values the select offers, most permissive first.
     *
     * @return list<string>
     */
    public function choices(): array
    {
        return match ($this) {
            self::OwnMailboxes   => [self::OWN_YES, self::OWN_DOMAINS, self::OWN_NO],
            self::MaxMailboxes   => self::MAX_CHOICES,
            self::MailboxDomains => [],
            self::OAuth, self::ManagedServerSettings, self::ShareOwnMailboxes, self::Ai, self::Rules, self::Templates, self::Labels,
            self::Encryption, self::Integrations, self::Groupware, self::Signature => [self::ON, self::OFF],
        };
    }

    /**
     * The value as it will be stored, or null for one this key does not take.
     *
     * Domains are lower-cased, stripped of a leading "@" and joined with ", ",
     * so the list reads the same however it was typed.
     */
    public function normalise(string $value): ?string
    {
        $value = trim($value);

        if (self::MailboxDomains === $this) {
            $domains = [];

            foreach (preg_split('/[\s,;]+/', mb_strtolower($value)) ?: [] as $domain) {
                $domain = ltrim($domain, '@');

                if ('' !== $domain && 1 === preg_match('/^[a-z0-9.-]+\.[a-z0-9-]+$/', $domain)) {
                    $domains[$domain] = true;
                }
            }

            return implode(', ', array_keys($domains));
        }

        return true === in_array($value, $this->choices(), true) ? $value : null;
    }

    /**
     * How permissive a value is, higher meaning more: the order in which the
     * groups of one person are compared.
     *
     * The limit counts "no limit" above every number; for the rest it is the
     * reverse of the list choices() returns.
     */
    public function rank(string $value): int
    {
        if (self::MaxMailboxes === $this) {
            return '' === $value ? PHP_INT_MAX : (int) $value;
        }

        $position = array_search($value, $this->choices(), true);

        return false === $position ? -1 : \count($this->choices()) - $position;
    }

    /**
     * The translation key for one of this key's values, with `%count%` for a
     * limit: "On", "Only allowed domains", "No limit", "3 mailboxes".
     */
    public function valueLabelKey(string $value): string
    {
        return match (true) {
            self::MaxMailboxes === $this && '' === $value => 'admin.policies.value.no_limit',
            self::MaxMailboxes === $this                  => 'admin.policies.value.count',
            default                                       => 'admin.policies.value.' . $value,
        };
    }

    /** `admin.policies.key.<value>` — the name of the policy on the page. */
    public function labelKey(): string
    {
        return 'admin.policies.key.' . $this->value;
    }
}

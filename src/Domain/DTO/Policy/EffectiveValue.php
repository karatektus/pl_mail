<?php

declare(strict_types=1);

namespace App\Domain\DTO\Policy;

use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Enum\Policy\PolicySource;

/**
 * What one policy comes to for one person, and why (#596).
 *
 * `from` names whoever the value was taken from — the group, the groups, or
 * the person — so the page can say "from group Interns" without a second
 * lookup; it is empty for the default and for everyone.
 */
final readonly class EffectiveValue
{
    /**
     * @param list<string> $from
     */
    public function __construct(
        public PolicyKey    $key,
        public string       $value,
        public PolicySource $source,
        public array        $from = [],
    ) {
    }

    /** For a feature switch: whether the person may use it. */
    public function isOn(): bool
    {
        return PolicyKey::ON === $this->value;
    }

    /** Whether the value is the most restrictive one the key takes, for the page's colouring. */
    public function isRestrictive(): bool
    {
        return match ($this->key) {
            PolicyKey::OwnMailboxes   => PolicyKey::OWN_NO === $this->value,
            PolicyKey::MaxMailboxes   => '' !== $this->value,
            PolicyKey::MailboxDomains => false,
            PolicyKey::OAuth, PolicyKey::ManagedServerSettings, PolicyKey::ShareOwnMailboxes, PolicyKey::Ai, PolicyKey::Rules, PolicyKey::Templates, PolicyKey::Labels,
            PolicyKey::Encryption, PolicyKey::Integrations, PolicyKey::Groupware,
            PolicyKey::Signature      => PolicyKey::OFF === $this->value,
        };
    }
}

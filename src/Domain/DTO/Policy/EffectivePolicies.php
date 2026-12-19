<?php

declare(strict_types=1);

namespace App\Domain\DTO\Policy;

use App\Domain\Enum\Policy\PolicyKey;

/**
 * Every policy as it applies to one person (#596), as PolicyResolver works it
 * out: one EffectiveValue per key.
 */
final readonly class EffectivePolicies
{
    /**
     * @param array<string, EffectiveValue> $values keyed by PolicyKey value
     */
    public function __construct(private array $values)
    {
    }

    public function get(PolicyKey $key): EffectiveValue
    {
        return $this->values[$key->value];
    }

    public function value(PolicyKey $key): string
    {
        return $this->get($key)->value;
    }

    /** Whether a feature switch is on for the person. */
    public function allows(PolicyKey $feature): bool
    {
        return $this->get($feature)->isOn();
    }

    /**
     * The domains "only these domains" allows, lower-cased.
     *
     * @return list<string>
     */
    public function mailboxDomains(): array
    {
        $value = $this->value(PolicyKey::MailboxDomains);

        return '' === $value ? [] : explode(', ', $value);
    }

    /** The most mailboxes the person may have, or null for no limit. */
    public function maxMailboxes(): ?int
    {
        $value = $this->value(PolicyKey::MaxMailboxes);

        return '' === $value ? null : (int) $value;
    }
}

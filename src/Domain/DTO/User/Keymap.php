<?php

declare(strict_types=1);

namespace App\Domain\DTO\User;

use App\Domain\Enum\User\ShortcutAction;

/**
 * Which key does what for one person (#1146): the defaults of ShortcutAction,
 * with their own choices laid over them.
 *
 * Only the choices are stored — `{action: binding}`, null for "no key" — so a
 * default that changes in a later version reaches everybody who never touched
 * that action, and an action added later arrives with its default.
 *
 * The checks live here and nowhere else: the settings card, the catalogue and
 * a restored backup all go through with(), and the browser is handed a map that
 * has already passed them. A stored map that no longer would — two actions
 * given one key by an older version, an action since removed — is read
 * charitably: what is unusable falls back to the default, and a default taken
 * by a choice is given up rather than shared.
 */
final readonly class Keymap
{
    /** Why with() refused a key; the translation is `settings.shortcuts.keys.refused.<reason>`. */
    public const string REFUSED_INVALID = 'invalid';
    public const string REFUSED_TAKEN = 'taken';
    public const string REFUSED_PREFIX = 'prefix';

    /**
     * @param array<string, ?string> $choices by ShortcutAction value; only what differs from the default
     */
    private function __construct(
        public array $choices,
    ) {
    }

    public static function defaults(): self
    {
        return new self([]);
    }

    /**
     * Whatever was stored, read charitably — the settings bag is untyped, and
     * may hold a value an older version wrote or nothing at all.
     */
    public static function fromSetting(mixed $value): self
    {
        if (false === is_array($value)) {
            return self::defaults();
        }

        $choices = [];

        foreach ($value as $action => $binding) {
            $action = ShortcutAction::tryFrom((string) $action);

            if (null === $action || (null !== $binding && false === is_string($binding))) {
                continue;
            }

            // Null is "no key", and kept. A string that is no key at all is
            // dropped, and the action has its default again.
            $normalised = null === $binding ? null : self::normalise($binding);

            if (null === $binding || null !== $normalised) {
                $choices[$action->value] = $normalised;
            }
        }

        // All at once, not one with() at a time: two keys swapped are two
        // choices that each refuse the other's default until both are in.
        return (new self($choices))->settled();
    }

    /** What goes into the settings bag: null once nothing differs from the defaults. */
    public function toSetting(): ?array
    {
        return [] === $this->choices ? null : $this->choices;
    }

    /** The key of one action, or null when it has none. */
    public function binding(ShortcutAction $action): ?string
    {
        return array_key_exists($action->value, $this->choices)
            ? $this->choices[$action->value]
            : $action->defaultBinding();
    }

    public function isDefault(ShortcutAction $action): bool
    {
        return false === array_key_exists($action->value, $this->choices);
    }

    /**
     * Every bound key and what it does, for the browser.
     *
     * A default another action's choice has taken is left out here — see
     * settled(), which makes that the stored state too.
     *
     * @return array<string, string> binding => ShortcutAction value
     */
    public function byBinding(): array
    {
        $map = [];

        // Choices first, so a key somebody picked wins over a default that
        // still names it.
        foreach ([true, false] as $chosen) {
            foreach (ShortcutAction::cases() as $action) {
                $binding = $this->binding($action);

                if (null === $binding || $chosen === $this->isDefault($action) || true === isset($map[$binding])) {
                    continue;
                }

                $map[$binding] = $action->value;
            }
        }

        return $map;
    }

    /**
     * The key typed for an action, as a binding, or null when it cannot be one.
     *
     * One press is one character, as KeyboardEvent.key gives it — `e`, `I`,
     * `#`, `3`. Two presses are two such characters with a space between:
     * `g i`. More than two is refused: the second has to come within the time
     * the controller waits (SEQUENCE_MS), and a third has never been asked for.
     * The space itself, and anything longer than one character such as Enter
     * or ArrowDown, cannot be chosen: they are the browser's and the list's.
     */
    public static function normalise(string $typed): ?string
    {
        $presses = preg_split('/\s+/u', trim($typed), -1, PREG_SPLIT_NO_EMPTY);

        if (false === $presses || [] === $presses || count($presses) > 2) {
            return null;
        }

        foreach ($presses as $press) {
            if (1 !== mb_strlen($press) || 1 !== preg_match('/^[\p{L}\p{N}\p{P}\p{S}]$/u', $press)) {
                return null;
            }
        }

        return implode(' ', $presses);
    }

    /**
     * The map with one action's key changed, or null when that key is refused.
     * Why it was refused is refusal() of the same arguments.
     *
     * @param ?string $binding as typed; null or blank for "no key"
     */
    public function with(ShortcutAction $action, ?string $binding): ?self
    {
        if (null !== $this->refusal($action, $binding)) {
            return null;
        }

        $binding = null === $binding || '' === trim($binding) ? null : self::normalise($binding);
        $choices = $this->choices;

        if ($binding === $action->defaultBinding()) {
            unset($choices[$action->value]);
        } else {
            $choices[$action->value] = $binding;
        }

        return new self($choices);
    }

    /** The map with one action back on its default. Null when that default is now another's. */
    public function reset(ShortcutAction $action): ?self
    {
        $choices = $this->choices;
        unset($choices[$action->value]);

        $without = new self($choices);

        return null === $action->defaultBinding() || null === $without->refusal($action, $action->defaultBinding())
            ? $without
            : null;
    }

    /**
     * Why with() would refuse this key for this action, or null if it would
     * not. One of the REFUSED_ constants, and for `taken` and `prefix` the
     * action in the way.
     *
     * Two actions on one key is refused rather than resolved by taking it from
     * the other one: a key that silently stopped doing what somebody was used
     * to is worse than a sentence saying which action has it. A single key
     * that also starts a sequence is refused for the same reason the other way
     * round: `g` alone would never be pressed, it would always be waiting for
     * its second key.
     *
     * @return array{0: string, 1: ?ShortcutAction}|null
     */
    public function refusal(ShortcutAction $action, ?string $binding): ?array
    {
        if (null === $binding || '' === trim($binding)) {
            return null;
        }

        $binding = self::normalise($binding);

        if (null === $binding) {
            return [self::REFUSED_INVALID, null];
        }

        $first = explode(' ', $binding)[0];
        $sequence = str_contains($binding, ' ');

        foreach (ShortcutAction::cases() as $other) {
            $theirs = $this->binding($other);

            if ($other === $action || null === $theirs) {
                continue;
            }

            if ($theirs === $binding) {
                return [self::REFUSED_TAKEN, $other];
            }

            $theirFirst = explode(' ', $theirs)[0];
            $theirSequence = str_contains($theirs, ' ');

            if ((true === $sequence && false === $theirSequence && $theirs === $first)
                || (false === $sequence && true === $theirSequence && $theirFirst === $binding)) {
                return [self::REFUSED_PREFIX, $other];
            }
        }

        return null;
    }

    /**
     * The presses of an action's key, for drawing it: one list of keys per
     * press, with Shift spelt out for a capital — `I` is Shift and i, as the
     * help has always shown it. Empty for an action with no key.
     *
     * @return list<list<string>>
     */
    public function presses(ShortcutAction $action): array
    {
        $binding = $this->binding($action);

        return null === $binding ? [] : array_map(
            static fn (string $press): array => mb_strtolower($press) !== $press && mb_strtoupper($press) === $press
                ? ['Shift', mb_strtolower($press)]
                : [$press],
            explode(' ', $binding),
        );
    }

    /**
     * A stored map made consistent: a default that a choice has taken is
     * given up (no key for its action), and a choice still in the way of
     * another key — two choices on one key, a single key that starts another's
     * sequence — is given up too, by the first of the two in ShortcutAction's
     * order.
     *
     * Only a stored map needs this — with() never lets two actions clash — but
     * a default can change between versions, and a backup can come from one.
     */
    private function settled(): self
    {
        $chosen = array_filter($this->choices, static fn (?string $binding): bool => null !== $binding);
        $choices = $this->choices;

        foreach (ShortcutAction::cases() as $action) {
            $default = $action->defaultBinding();

            if (true === $this->isDefault($action) && null !== $default && true === in_array($default, $chosen, true)) {
                $choices[$action->value] = null;
            }
        }

        $keymap = new self($choices);

        foreach (ShortcutAction::cases() as $action) {
            $binding = $keymap->binding($action);

            if (null !== $binding && null !== $keymap->refusal($action, $binding)) {
                $choices[$action->value] = null;
                $keymap = new self($choices);
            }
        }

        return $keymap;
    }
}

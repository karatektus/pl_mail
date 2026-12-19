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
    public const string REFUSED_RESERVED = 'reserved';

    /** The modifiers a chord may hold, in the order a binding spells them. */
    private const array MODIFIERS = ['Mod', 'Alt', 'Shift'];

    /**
     * The keys a chord can be on besides a letter or a digit, by what
     * assets/chords.js calls them. Space is left out: held with ⌘ or Alt it is
     * the system's on every platform.
     */
    private const array NAMED_KEYS = [
        'Enter', 'Tab', 'Backspace', 'Delete', 'Home', 'End', 'PageUp', 'PageDown',
        'ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown',
    ];

    /** How a chord's key is drawn, where it is not its own name. */
    private const array DRAWN = ['ArrowLeft' => '←', 'ArrowRight' => '→', 'ArrowUp' => '↑', 'ArrowDown' => '↓'];

    /**
     * Chords the browser or the system keep for themselves: the page never
     * hears ⌘W, and a page that took ⌘R or Tab would only be in the way.
     */
    private const array RESERVED = ['Mod+w', 'Mod+t', 'Mod+l', 'Mod+r', 'Mod+q', 'Mod+n'];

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
     * Every bound single key and sequence and what it does, for
     * ui--shortcuts. The chords are chords().
     *
     * A default another action's choice has taken is left out here — see
     * settled(), which makes that the stored state too.
     *
     * @return array<string, string> binding => ShortcutAction value
     */
    public function byBinding(): array
    {
        return array_filter($this->all(), static fn (string $_action, string $binding): bool => false === self::isChord($binding), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Every bound chord and what it does, for assets/chords.js — on every
     * page, since the panes and the composer listen with single-key
     * shortcuts off too.
     *
     * @return array<string, string> binding => ShortcutAction value
     */
    public function chords(): array
    {
        return array_filter($this->all(), static fn (string $_action, string $binding): bool => true === self::isChord($binding), ARRAY_FILTER_USE_BOTH);
    }

    /** Whether a binding is a key held with a modifier: `Alt+1`, `Mod+Enter`. */
    public static function isChord(string $binding): bool
    {
        return 1 === preg_match('/^(?:Mod|Alt|Shift)\+./', $binding);
    }

    /** @return array<string, string> */
    private function all(): array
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
        if (1 === preg_match('/^\s*(?:mod|alt|shift)\+/iu', $typed)) {
            return self::normaliseChord(trim($typed));
        }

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
     * A chord as typed, spelt the one way: modifiers in the order Mod, Alt,
     * Shift, at least one of Mod and Alt (Shift alone makes a capital, which is
     * a single key), and a letter or digit in lower case, one of the
     * punctuation keys, or a NAMED_KEYS name.
     */
    private static function normaliseChord(string $typed): ?string
    {
        $parts = explode('+', $typed);
        $key = array_pop($parts);
        $held = [];

        foreach ($parts as $part) {
            $modifier = ucfirst(strtolower($part));

            if (false === in_array($modifier, self::MODIFIERS, true) || true === in_array($modifier, $held, true)) {
                return null;
            }

            $held[] = $modifier;
        }

        if (false === in_array('Mod', $held, true) && false === in_array('Alt', $held, true)) {
            return null;
        }

        if (1 === mb_strlen($key)) {
            $key = mb_strtolower($key);

            if (1 !== preg_match('/^[a-z0-9\-=\[\];\',.\/`\\\\]$/', $key)) {
                return null;
            }
        } else {
            $named = array_values(array_filter(self::NAMED_KEYS, static fn (string $name): bool => 0 === strcasecmp($name, $key)));

            if ([] === $named) {
                return null;
            }

            $key = $named[0];
        }

        $ordered = array_values(array_filter(self::MODIFIERS, static fn (string $modifier): bool => in_array($modifier, $held, true)));

        return sprintf('%s+%s', implode('+', $ordered), $key);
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

        if (true === in_array($binding, self::RESERVED, true) || str_ends_with($binding, '+Tab')) {
            return [self::REFUSED_RESERVED, null];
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
     * help has always shown it. A chord is one press of all its keys, `Mod`
     * among them for the template to spell. Empty for an action with no key.
     *
     * @return list<list<string>>
     */
    public function presses(ShortcutAction $action): array
    {
        $binding = $this->binding($action);

        if (null !== $binding && true === self::isChord($binding)) {
            $parts = explode('+', $binding);
            $key = array_pop($parts);

            return [[...$parts, self::DRAWN[$key] ?? $key]];
        }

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

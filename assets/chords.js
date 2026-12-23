/**
 * The keys held with Alt or ⌘/Ctrl (#1147), looked up in the reader's keymap.
 *
 * The page hands over `{chord: action}` on <body data-chords> —
 * App\Domain\DTO\User\Keymap::chords(), on every signed-in page, because the
 * panes, the settings palette and the composer listen whether or not single-key
 * shortcuts are on. A controller asks chordAction(event) and acts on the name
 * it gets; no chord is spelt anywhere else in the scripts.
 *
 * ## How a press is spelt
 *
 * `Mod+Alt+Shift+key`, the modifiers held in that order, as Keymap::normalise()
 * spells a binding. Mod is ⌘ or Ctrl, whichever is held, as the palette and
 * the composer's send always took either: a Mac's Ctrl+Enter sent before
 * #1147 and still does, and a browser that says it runs elsewhere than it does
 * (Playwright's emulated Chrome on a Mac) still gets the key. Which one is
 * named — ⌘ or Ctrl — is only for drawing it, chordLabel().
 *
 * The key is the PHYSICAL one, from KeyboardEvent.code, with one exception.
 * ⌥ on a Mac changes what a key types — ⌥1 is ¡, ⌥E is a dead accent — so the
 * character cannot be what is looked up; the panes have always read the code.
 * Without Alt a letter is read from KeyboardEvent.key instead, so ⌘K is the K
 * the keyboard says on Dvorak or AZERTY too, which is what the palette did.
 */

/**
 * Whether this is an Apple system. The user agent string where there are no
 * client hints (Safari, Firefox, plain HTTP): it names Macintosh, iPhone or
 * iPad on each, and `navigator.platform` is deprecated.
 */
export const MAC = /mac|iphone|ipad/i.test(navigator.userAgentData?.platform || navigator.userAgent);

/** Codes that are not a letter or a digit, by the name a binding gives them. */
const NAMED = {
    Backslash: "\\", Minus: "-", Equal: "=", BracketLeft: "[", BracketRight: "]",
    Semicolon: ";", Quote: "'", Comma: ",", Period: ".", Slash: "/", Backquote: "`",
    Enter: "Enter", NumpadEnter: "Enter", Tab: "Tab", Backspace: "Backspace", Delete: "Delete",
    Home: "Home", End: "End", PageUp: "PageUp", PageDown: "PageDown",
    ArrowLeft: "ArrowLeft", ArrowRight: "ArrowRight", ArrowUp: "ArrowUp", ArrowDown: "ArrowDown",
};

/** How a key is drawn where it is not its own name. */
const DRAWN = { ArrowLeft: "←", ArrowRight: "→", ArrowUp: "↑", ArrowDown: "↓" };

let parsedFrom = null;
let parsed = {};

function keyOf(event) {
    const code = event.code ?? "";

    if (/^Key[A-Z]$/.test(code)) {
        return false === event.altKey && /^[a-z]$/i.test(event.key) ? event.key.toLowerCase() : code.slice(3).toLowerCase();
    }

    if (/^(Digit|Numpad)[0-9]$/.test(code)) {
        return code.slice(-1);
    }

    return NAMED[code] ?? null;
}

/**
 * The press as a binding, or null when it is not a chord: no modifier held,
 * or a modifier pressed on its own.
 */
export function chord(event) {
    const mod = Boolean(event.metaKey) || Boolean(event.ctrlKey);

    if (false === mod && false === Boolean(event.altKey)) {
        return null;
    }

    const key = keyOf(event);

    if (null === key) {
        return null;
    }

    return [mod && "Mod", event.altKey && "Alt", event.shiftKey && "Shift", key].filter(Boolean).join("+");
}

function chords() {
    const raw = document.body?.dataset.chords ?? "{}";

    // Read again when the page changed it — a Turbo visit after the keys were
    // saved brings a new <body>.
    if (raw !== parsedFrom) {
        parsedFrom = raw;

        try {
            parsed = JSON.parse(raw);
        } catch {
            parsed = {};
        }
    }

    return parsed;
}

/** The action of the chord pressed, or null. */
export function chordAction(event) {
    const pressed = chord(event);

    return null === pressed ? null : (chords()[pressed] ?? null);
}

/** The chord an action is on, or null when it has none. */
export function chordOf(action) {
    return Object.entries(chords()).find(([, name]) => name === action)?.[0] ?? null;
}

/**
 * One part of a binding as the keyboard in front of the reader labels it: the
 * symbols a Mac prints on its keys (⌘ ⌥ ⇧), the words a PC prints elsewhere.
 */
export function keyLabel(part) {
    const modifier = { Mod: MAC ? "⌘" : "Ctrl", Alt: MAC ? "⌥" : "Alt", Shift: MAC ? "⇧" : "Shift" }[part];

    if (undefined !== modifier) {
        return modifier;
    }

    return DRAWN[part] ?? (1 === part.length ? part.toUpperCase() : part);
}

/** A chord as the keyboard in front of the reader labels it: `⌘K`, `Ctrl K`. */
export function chordLabel(binding) {
    const keys = binding.split("+").map(keyLabel);

    return MAC ? keys.join("") : keys.join(" ");
}

/**
 * chordLabel() for the face of a button: `⌘ Enter`, `Ctrl Shift Enter`. Words
 * and spaces, no ↩: browsers draw that one as an emoji.
 */
export function buttonKeyLabel(binding) {
    return binding.split("+").map(keyLabel).join(" ");
}

/** A chord as chordLabel() draws it; a single key or a sequence as it is. */
export function bindingLabel(binding) {
    return /^(?:Mod|Alt|Shift)\+./.test(binding) ? chordLabel(binding) : binding;
}

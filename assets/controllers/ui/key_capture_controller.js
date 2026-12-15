import { Controller } from "@hotwired/stimulus";
import { chord } from "../../chords.js";

/**
 * A field that takes a shortcut by pressing it (#1146), on the settings card.
 *
 * The key itself goes in, as KeyboardEvent.key spells it — `e`, `I` for Shift
 * and i, `#` however the layout types one — so what is stored is what the
 * shortcuts controller will be handed by the same keyboard. Typing a key's
 * NAME would need a vocabulary of names, and would get `#` wrong on every
 * layout where it is not Shift and 3.
 *
 * A second key pressed soon after the first makes a sequence, `g i`, within
 * the time the shortcuts controller waits for one (its SEQUENCE_MS). Backspace
 * or Delete empties the field: no key for that action. Escape puts back what
 * was there. Tab is left alone, so the card is still walked with the keyboard.
 *
 * A key held with Alt or ⌘/Ctrl goes in as the chord assets/chords.js reads,
 * `Alt+1` or `Mod+Enter` (#1147), and is sent at once: a chord is never the
 * first half of a sequence. The ones the browser keeps — ⌘W closes the tab
 * before the page hears it — are the server's to refuse.
 *
 * The form is sent when the field loses the focus or the sequence time is up,
 * and only when the value changed. Whether the key is allowed is the server's
 * to say: see Keymap::refusal().
 */

/** As in ui/shortcuts_controller.js: how long a first key waits for its second. */
const SEQUENCE_MS = 1500;

export default class extends Controller {
    static targets = ["field"];

    #original = "";
    #first = null;
    #timer = null;

    arm() {
        this.#original = this.fieldTarget.value;
        this.#first = null;
    }

    capture(event) {
        if (true === event.ctrlKey || true === event.metaKey || true === event.altKey) {
            const pressed = chord(event);

            // A modifier on its own says nothing yet; held with Tab it walks.
            if (null === pressed || pressed.endsWith("+Tab")) {
                return;
            }

            event.preventDefault();
            clearTimeout(this.#timer);
            this.#first = null;
            this.fieldTarget.value = pressed;
            this.commit();

            return;
        }

        if ("Tab" === event.key) {
            return;
        }

        event.preventDefault();

        if ("Escape" === event.key) {
            clearTimeout(this.#timer);
            this.fieldTarget.value = this.#original;
            this.#first = null;
            this.fieldTarget.blur();

            return;
        }

        if ("Backspace" === event.key || "Delete" === event.key) {
            clearTimeout(this.#timer);
            this.fieldTarget.value = "";
            this.#first = null;
            this.commit();

            return;
        }

        // Only a key that types one character can be a shortcut. Shift alone,
        // Enter and the arrows say nothing, rather than being refused later.
        if (1 !== [...event.key].length || " " === event.key) {
            return;
        }

        clearTimeout(this.#timer);

        if (null === this.#first) {
            this.#first = event.key;
            this.fieldTarget.value = event.key;
            this.#timer = setTimeout(() => this.commit(), SEQUENCE_MS);

            return;
        }

        this.fieldTarget.value = `${this.#first} ${event.key}`;
        this.#first = null;
        this.commit();
    }

    commit() {
        clearTimeout(this.#timer);
        this.#first = null;

        if (this.fieldTarget.value === this.#original) {
            return;
        }

        this.#original = this.fieldTarget.value;
        this.element.requestSubmit();
    }

    disconnect() {
        clearTimeout(this.#timer);
    }
}

import { Controller } from "@hotwired/stimulus";
import { keyLabel } from "../../chords.js";

/**
 * Draws the modifiers in a list of keys for the keyboard in front of the
 * reader: ⌘ ⌥ ⇧ on a Mac, Ctrl Alt Shift elsewhere.
 *
 * The server cannot tell which keyboard reads the page, so it draws `Mod` as
 * "⌘/Ctrl" and marks every modifier with `data-key`; this puts the reader's
 * own label over each. assets/chords.js says which one that is, so the label
 * is the one the settings search and the shortcut card show as well.
 */
export default class extends Controller {
    connect() {
        for (const key of this.element.querySelectorAll("[data-key]")) {
            key.textContent = keyLabel(key.dataset.key);
        }
    }
}

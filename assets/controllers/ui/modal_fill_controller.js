import { Controller } from "@hotwired/stimulus";

/**
 * Lets a dialog fill the browser window, and remembers that it did (#1195).
 *
 * Made for the PDF reader, where the dialog's `full` width still left a page
 * drawn small under two rows of chrome: the dialog's title and the reader's
 * own toolbar, which names the same file. Filled, the panel takes the whole
 * window and the dialog's title row is hidden, so the reader's toolbar (made
 * more compact, and given a close button of its own) is the only header.
 *
 * The browser window, not the screen. The Fullscreen API would hide the
 * browser's own interface too, ask the browser's permission, and give Escape
 * to the browser rather than to the dialog — so Escape would leave
 * fullscreen and not close the reader, which is what Escape does everywhere
 * else in plMail.
 *
 * WHERE THE STATE LIVES
 *
 * As `data-filled` on the dialog panel, `[data-ui--modal-panel]` in
 * _partials/_modal.html.twig, and everything it changes is a class there or in
 * the loaded content reading it through `group-data-[filled]/modal:`. On the
 * panel because the panel is what has to grow, and the dialog's title row is
 * outside the frame this controller is loaded into.
 *
 * The panel is the ONE shell every dialog in the app loads into, so
 * disconnect() takes the attribute off again. The modal empties its frame on
 * close and on every open, which disconnects this; without the clean-up, the
 * next label form would open across the whole window.
 *
 * Kept per device in localStorage, like the compose window's size and for its
 * reason: the right answer belongs to the screen, and a laptop and the monitor
 * beside it want different ones. Below md every dialog is the whole screen
 * already, and the toggle is not shown.
 *
 * | Targets |                                                              |
 * |---------|--------------------------------------------------------------|
 * | toggle  | the button, whose aria-pressed follows the state             |
 */
export const STORAGE_KEY = "plmail:readerFilled";

export default class extends Controller {
    static targets = ["toggle"];

    connect() {
        this._panel = this.element.closest("[data-ui--modal-panel]");

        let stored = null;

        try {
            stored = localStorage.getItem(STORAGE_KEY);
        } catch (_) {
            // Storage refused (private mode): the dialog opens at its size.
        }

        this.#apply("1" === stored);
    }

    disconnect() {
        this._panel?.removeAttribute("data-filled");
        this._panel = null;
    }

    toggle(event) {
        event?.preventDefault();

        const filled = false === this._panel?.hasAttribute("data-filled");

        this.#apply(filled);

        try {
            localStorage.setItem(STORAGE_KEY, filled ? "1" : "0");
        } catch (_) {
            // Storage refused: the choice still holds until the reader closes.
        }
    }

    // ── Private ───────────────────────────────────────────────────────────

    #apply(filled) {
        if (null === this._panel) {
            return;
        }

        this._panel.toggleAttribute("data-filled", filled);

        if (this.hasToggleTarget) {
            this.toggleTarget.setAttribute("aria-pressed", filled ? "true" : "false");
        }
    }
}

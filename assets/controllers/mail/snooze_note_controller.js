import { Controller } from "@hotwired/stimulus";

/**
 * The snoozed note under an open conversation's subject (#1142).
 *
 * Its two buttons press the toolbar's own controls rather than doing the work
 * themselves: Change opens the Snooze menu, where a wake time is picked the
 * one way it is picked everywhere, and Unsnooze presses that menu's Unsnooze,
 * which mail--message-actions posts and then takes this note away. A second
 * request written here would be a second place that has to agree with the
 * first about what clearing a snooze means.
 *
 * Values: none. Targets: none.
 * Routes used: none of its own — see mail--message-actions#snooze.
 */
export default class extends Controller {
    change() {
        this.#toolbar()?.querySelector("[data-shortcut=\"snooze\"]")?.click();
    }

    unsnooze() {
        this.#toolbar()?.querySelector("[data-snooze-unsnooze]")?.click();
    }

    // ── Private ──────────────────────────────────────────────────────────────

    /** The pane this note is in: its toolbar is the one to press. */
    #toolbar() {
        return this.element.closest(".mail-sheet");
    }
}

import LabelMenuController from "./label_menu_controller.js";
import { jsonCsrfHeaders } from "../../csrf.js";
import { selection } from "../../mail_selection.js";
import { announceWrite } from "../../mail_writes.js";
import { leaveOpenConversation } from "../../leave_open_conversation.js";
import { requestFailed } from "../../request_errors.js";

/**
 * "Move to" dropdown: pick one destination, and the conversation goes there.
 *
 * Extends the label menu rather than copying it, because everything hard about
 * that controller is about the PANEL and none of it is about labels — lifting
 * it into the top layer so the reading pane's backdrop blur cannot trap it,
 * fitting it inside whatever clips, dismissing it on scroll. A second copy of
 * that would be two places to fix the next time a pane grows a filter.
 *
 * What differs is what a click means. There it toggles one of many and the
 * panel stays open; here it is the whole action, and the panel closes.
 *
 * Values:
 *   targetId — the thread, in the reading pane. Omitted in the list toolbar,
 *              where the pick is dispatched as `mail--move-menu:picked` and
 *              mail--list-toolbar posts it for the selection it owns.
 *   carried  — ids of the labels that thread already has, which are not
 *              offered. Reading pane only; the list reads the ticked rows.
 *   placement — `trash` or `spam` when that thread is already there, which
 *              takes that entry off too. Reading pane only; in the list the
 *              view being looked at says the same thing.
 *
 * The filter (#1272) narrows the entries to those whose path holds every word
 * typed. Enter takes the first one left, the arrows walk the list, and Escape
 * closes the picker.
 *
 * Routes used:
 *   POST /status/bulk/move-to — one route for one conversation or fifty. The
 *        body names the target and the list being looked at; the server works
 *        out which label comes off (App\Service\Mail\MoveToService).
 */
export default class extends LabelMenuController {
    static targets = ["panel", "filter", "empty"];

    static values = {
        targetType: { type: String, default: "thread" },
        targetId: Number,
        carried:  { type: Array, default: [] },
        placement: { type: String, default: "" },
    };

    async move(event) {
        event.stopPropagation();

        // A label the user made is named by id; the Inbox, Spam and Trash by
        // role, because their labels may not exist yet — see _move_menu.
        const { moveRole = "", labelId = "" } = event.currentTarget.dataset;
        const target = "" !== moveRole ? { role: moveRole } : { labelId: Number(labelId) };

        this._close();

        if (false === this.hasTargetIdValue) {
            this.dispatch("picked", { detail: target });

            return;
        }

        const view = this.#view();

        // The conversation is filed, so the pane leaves it — the same ending
        // archive has in mail--message-actions, and for the same reason: what
        // is on screen is no longer in the list behind it (#856).
        await leaveOpenConversation(this.application, async () => {
            let response;

            try {
                response = await fetch("/status/bulk/move-to", {
                    method: "POST",
                    headers: jsonCsrfHeaders(),
                    body: JSON.stringify({
                        ids: [this.targetIdValue],
                        // An email opened from the email list (#615) is moved on
                        // its own, not with its conversation.
                        type: this.targetTypeValue,
                        ...target,
                        scope: view.scope,
                        value: view.value,
                    }),
                });
            } catch {
                requestFailed(null);

                return false;
            }

            if (requestFailed(response)) {
                return false;
            }

            Turbo.renderStreamMessage(await response.text());
            announceWrite();

            return true;
        });
    }

    /** Show the entries that hold every word typed. */
    filter() {
        const words     = this.hasFilterTarget ? this.#fold(this.filterTarget.value).split(/\s+/).filter(Boolean) : [];
        const narrowing = words.length > 0;

        for (const entry of this.#entries()) {
            const text    = this.#fold(entry.dataset.filterText ?? entry.textContent);
            const matches = words.every((word) => text.includes(word));

            entry.hidden = "false" === entry.dataset.offered || false === matches;

            // An indented child whose parent is filtered away says nothing
            // about where it sits, so it names the parent instead.
            const parent = entry.querySelector("[data-move-parent]");

            if (null !== parent) {
                parent.hidden = false === narrowing;
            }
        }

        for (const group of this.panelTarget.querySelectorAll("[data-move-group]")) {
            group.hidden = null === group.querySelector("[role='menuitem']:not([hidden])");
        }

        if (this.hasEmptyTarget) {
            this.emptyTarget.hidden = false === narrowing || this.#shown().length > 0;
        }
    }

    filterKey(event) {
        // Enter that ends an input method's composition picks a word, not a folder.
        if (event.isComposing) {
            return;
        }

        if ("Escape" === event.key) {
            event.preventDefault();
            // The surface underneath (the action sheet, the open conversation) closes on Escape too.
            event.stopPropagation();
            this._close();
            this.element.querySelector("[data-action~='click->mail--move-menu#toggle']")?.focus();

            return;
        }

        if ("ArrowDown" === event.key) {
            event.preventDefault();
            event.stopPropagation();
            this.#shown()[0]?.focus();

            return;
        }

        if ("Enter" === event.key) {
            event.preventDefault();

            // Nothing typed is nothing chosen: Enter would move to whichever entry happens to be first.
            if ("" !== this.filterTarget.value.trim()) {
                this.#shown()[0]?.click();
            }
        }
    }

    /** Up and down through the entries on show, and from the first back up to the filter. */
    walk(event) {
        const step = { ArrowDown: 1, ArrowUp: -1 }[event.key];

        if (undefined === step) {
            return;
        }

        event.preventDefault();
        // The arrows walk the message list underneath as well.
        event.stopPropagation();

        const shown = this.#shown();
        const next  = shown.indexOf(document.activeElement) + step;

        if (next < 0 && this.hasFilterTarget) {
            this.filterTarget.focus();

            return;
        }

        shown[Math.max(0, Math.min(next, shown.length - 1))]?.focus();
    }

    // ── Private ───────────────────────────────────────────────────────────

    /** The destinations, without the note on accounts whose labels are not listed. */
    #entries() {
        return [...this.panelTarget.querySelectorAll("[role='menuitem']:not([data-move-labels-hidden])")];
    }

    #shown() {
        return this.#entries().filter((entry) => false === entry.hidden);
    }

    /** Lower case and without accents, so "buro" finds "Büro". */
    #fold(text) {
        return text.normalize("NFD").replace(/\p{M}/gu, "").toLowerCase();
    }

    /**
     * Called by the inherited toggle() each time the panel opens. The label
     * menu ticks what the selection carries; this has no ticks, and uses the
     * same moment to hide the entries that would do nothing:
     *
     *  - the list the person is already looking at, and
     *  - any label the conversation already has. Moving mail to where it
     *    already is reads as a destination and is not one.
     *
     * Read from the DOM at open time rather than rendered into the panel,
     * because the reading pane's copy comes from a request with no list behind
     * it: only the page knows which list is underneath.
     */
    _syncFromSelection() {
        const view    = this.#view();
        const carried = this.#carried();

        for (const entry of this.#entries()) {
            const id = entry.dataset.labelId ?? "";

            const role = entry.dataset.moveRole ?? "";

            // The Inbox, the bin and spam name themselves by role in both
            // places: the list's scope is `inbox` | `trash` | `spam`, and so
            // is the entry's. A label view matches by id instead.
            const current = "" !== role
                ? role === view.scope
                : "label" === view.scope && "" !== view.value && id === view.value;

            // Already in the bin, whichever list it was opened from — a
            // search result, say. Never true of the Inbox entry: placement is
            // only ever `trash` or `spam` here.
            const there = "" !== role && role === this.placementValue;

            entry.dataset.offered = String(!(current || there || ("" !== id && carried.has(id))));
        }

        // Every opening starts from the whole list.
        if (this.hasFilterTarget) {
            this.filterTarget.value = "";
        }

        this.filter();

        // Not on a touch screen, where focus brings the keyboard up over the
        // list. preventScroll, because a scroll outside the panel closes it.
        if (this.hasFilterTarget && window.matchMedia("(pointer: fine)").matches) {
            this.filterTarget.focus({ preventScroll: true });
        }
    }

    /**
     * The label ids already on what is about to be moved.
     *
     * One conversation says so itself. For a selection it is the labels EVERY
     * ticked row carries — the reading the label menu's ticks use, and for the
     * same reason: a label only some of them have is still a real destination
     * for the rest. Both sources name the user's own labels only, so the
     * Inbox is never hidden this way: in the Inbox the view rule above hides
     * it, and from a label "Move to Inbox" still takes that label off.
     */
    #carried() {
        if (this.hasTargetIdValue) {
            return new Set(this.carriedValue.map(String));
        }

        const rows = selection().map((selected) => selected.labelIds);

        if (0 === rows.length) {
            return new Set();
        }

        return new Set(rows[0].filter((id) => rows.every((ids) => ids.includes(id))));
    }

    /**
     * Which list is on screen, in the list toolbar's own words.
     *
     * The toolbar already carries the view as values for the bulk actions
     * (see mail--list-toolbar), so this reads them from there instead of
     * naming the view a second time. No toolbar means no list — a conversation
     * opened by URL — and an empty scope is the server's "nowhere in
     * particular", where a move only ever takes the Inbox off.
     */
    #view() {
        const toolbar = document.querySelector("[data-controller~='mail--list-toolbar']");

        return {
            scope: toolbar?.getAttribute("data-mail--list-toolbar-view-scope-value") ?? "",
            value: toolbar?.getAttribute("data-mail--list-toolbar-view-value-value") ?? "",
        };
    }
}

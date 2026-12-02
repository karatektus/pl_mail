import { Controller } from "@hotwired/stimulus";
import { ownTasksWriteSequence } from "../../mail_writes.js";

/**
 * The tasks pane keeps up with changes made somewhere else.
 *
 * A task finished on the phone, or brought in by a Microsoft To Do or CalDAV
 * sync, used to stay on screen as it was until the pane was navigated. The
 * server now says so on the user's topic (`tasks.changed`, TaskNotifier), and
 * this reloads the pane's frame at the address it is showing — the scroll
 * position is kept by tasks--keep-scroll, as for any redraw of the same list.
 *
 * ── Not for this tab's own change ───────────────────────────────────────────
 *
 * Every tab hears every change, the one that made it included. The nudge
 * carries the newest task change sequence; the pane is drawn at one too, and
 * this tab's writes are answered with one (X-Tasks-Changed, read by
 * mail_writes.js). A nudge at or below either has been drawn already — by the
 * pane the write answered with, or by the row its stream redrew — and loading
 * the pane again would only flicker it.
 *
 * ── Held, not dropped ───────────────────────────────────────────────────────
 *
 * Some moments a reload would cost more than a stale row, and then the nudge is
 * remembered and acted on when the moment passes:
 *
 *   a dialog is open   the task editor is the usual one. The pane behind it is
 *                      what a save points back at, and redrawing under the
 *                      dialog could move the row being edited. Run once the
 *                      dialog closes (`ui--modal:closed`).
 *   typing in the pane quick add's field lives inside this frame, and a reload
 *                      would throw the half-typed title away. Run once the
 *                      focus leaves the pane.
 *   parked             a workspace without the pane keeps it hidden in the
 *                      park, and a pane nobody can see is not worth a request.
 *                      Run on the `layout:changed` that places it again.
 *
 * Mounted inside the frame (tasks/_pane_frame.html.twig), so every load brings
 * a fresh instance with the sequence that load was drawn at. The frame itself is
 * not always drawn by that template: a pane that opens lazily starts as an
 * empty frame from the layout, and an attribute on it would never be updated.
 *
 * Values:
 *   sequence — the task change sequence the pane was read at (TaskPane)
 *
 * Events heard (on document):
 *   core--mercure:tasks-changed — { sequence }
 *   ui--modal:closed, layout:changed, focusout — to run a held reload
 *
 * Routes used:
 *   reload → the pane's own address, `data-tasks-pane-scroll` (GET /tasks?…)
 */
export default class extends Controller {
    static values = {
        sequence: Number,
    };

    connect() {
        this.#heard = 0;

        this.#onChanged = (event) => {
            const sequence = event.detail?.sequence;

            if ("number" !== typeof sequence) {
                return;
            }

            this.#heard = Math.max(this.#heard, sequence);
            this.#reloadIfBehind();
        };

        this.#onMoment = () => this.#reloadIfBehind();

        document.addEventListener("core--mercure:tasks-changed", this.#onChanged);
        document.addEventListener("ui--modal:closed", this.#onMoment);
        document.addEventListener("layout:changed", this.#onMoment);
        this.element.addEventListener("focusout", this.#onMoment);
    }

    disconnect() {
        document.removeEventListener("core--mercure:tasks-changed", this.#onChanged);
        document.removeEventListener("ui--modal:closed", this.#onMoment);
        document.removeEventListener("layout:changed", this.#onMoment);
        this.element.removeEventListener("focusout", this.#onMoment);
    }

    // ── Private ───────────────────────────────────────────────────────────

    #heard;
    #onChanged;
    #onMoment;

    #reloadIfBehind() {
        if (this.#heard <= Math.max(this.sequenceValue, ownTasksWriteSequence())) {
            return;
        }

        if (this.#dialogOpen() || this.#typing() || this.#parked()) {
            return;
        }

        const frame = this.element.closest("turbo-frame#tasks-pane-frame");
        const address = this.element.querySelector("[data-tasks-pane-scroll]")?.dataset.tasksPaneScroll;

        if (!frame || !address) {
            return;
        }

        // Once: the next nudge is compared with the reloaded pane's own number.
        this.#heard = 0;

        // A frame drawn inside the mailbox page has no src, and setting the one
        // it already has does nothing, so either way the address is the same
        // one layout--workspace's #open compares.
        if (new URL(address, location.href).href === frame.src) {
            frame.reload();
        } else {
            frame.src = address;
        }
    }

    /**
     * The one dialog (_modal.html.twig), on screen and not on its way out.
     *
     * `inert` counts as closed: ui--modal sets it before it announces the close
     * and only then starts the fade that ends in `hidden`, so a check made on
     * `ui--modal:closed` itself would otherwise still find the dialog open and
     * hold the reload for a close that has already happened.
     */
    #dialogOpen() {
        const dialog = document.querySelector("[data-ui--modal-dialog]");

        return null !== dialog
            && false === dialog.hasAttribute("hidden")
            && false === dialog.hasAttribute("inert")
            && false === dialog.hasAttribute("data-leaving");
    }

    /**
     * A field in the pane has the keyboard. During `focusout` the document's
     * active element is already <body>, so the held reload runs as the field
     * is left.
     */
    #typing() {
        const active = document.activeElement;

        return null !== active
            && true === this.element.contains(active)
            && true === active.matches("input, textarea, select, [contenteditable]");
    }

    #parked() {
        return null !== this.element.closest(".layout-park");
    }
}

import { Controller } from "@hotwired/stimulus";
import { ownTasksWriteSequence, ownWritesInFlight, WRITES_SETTLED_EVENT } from "../../mail_writes.js";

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
 * Some moments a reload would cost more than a stale row, or would race a load
 * already under way, and then the nudge is remembered and acted on when the
 * moment passes:
 *
 *   a write is out     one of this tab's own fetch() writes — a step's tick —
 *                      has not been answered yet. The nudge for it can arrive
 *                      first, before its X-Tasks-Changed has said it was ours.
 *                      Run once the answer is in (`mail-writes:settled`).
 *   the frame is busy  a load of the pane is already on its way — above all the
 *                      one this tab's own tick or quick add asked for. Those
 *                      answer with a 303 to the pane, and the X-Tasks-Changed
 *                      on the 303 never reaches the page: fetch follows the
 *                      redirect and shows only the final response's headers.
 *                      So the nudge for the tab's own change looks like
 *                      somebody else's, and reloading then drew the pane twice
 *                      in a row, which lost the scroll position the first
 *                      render was about to put back. The pane that load brings
 *                      is drawn at a sequence of its own, and the nudge is
 *                      compared with that one when it connects.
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
 * a fresh instance with the sequence that load was drawn at. What was heard is
 * kept outside the instance (`heard`, below), so a nudge held over a load is
 * still known to the instance that load brings. The frame itself is
 * not always drawn by that template: a pane that opens lazily starts as an
 * empty frame from the layout, and an attribute on it would never be updated.
 *
 * Values:
 *   sequence — the task change sequence the pane was read at (TaskPane)
 *
 * Events heard (on document):
 *   core--mercure:tasks-changed — { sequence }
 *   ui--modal:closed, layout:changed, turbo:frame-load, mail-writes:settled,
 *   focusout — to run a held reload
 *
 * Routes used:
 *   reload → the pane's own address, `data-tasks-pane-scroll` (GET /tasks?…)
 */
/**
 * The newest task change sequence this page has heard of. Module-wide rather
 * than per instance: see "the frame is busy" above.
 */
let heard = 0;

/**
 * The `heard` a reload was last made for. One reload per nudge: a pane that came
 * back drawn below what was heard is not asked for again until something newer
 * is heard, which a pane read a moment late can otherwise turn into a loop.
 */
let reloadedFor = 0;

export default class extends Controller {
    static values = {
        sequence: Number,
    };

    connect() {
        this.#onChanged = (event) => {
            const sequence = event.detail?.sequence;

            if ("number" !== typeof sequence) {
                return;
            }

            heard = Math.max(heard, sequence);
            this.#reloadIfBehind();
        };

        this.#onMoment = () => this.#reloadIfBehind();

        document.addEventListener("core--mercure:tasks-changed", this.#onChanged);
        document.addEventListener("ui--modal:closed", this.#onMoment);
        document.addEventListener("layout:changed", this.#onMoment);
        document.addEventListener("turbo:frame-load", this.#onMoment);
        document.addEventListener(WRITES_SETTLED_EVENT, this.#onMoment);
        this.element.addEventListener("focusout", this.#onMoment);

        // A nudge held over the load that drew this pane: compared with this
        // pane's own sequence once the frame has stopped being busy.
        requestAnimationFrame(() => this.#reloadIfBehind());
    }

    disconnect() {
        document.removeEventListener("core--mercure:tasks-changed", this.#onChanged);
        document.removeEventListener("ui--modal:closed", this.#onMoment);
        document.removeEventListener("layout:changed", this.#onMoment);
        document.removeEventListener("turbo:frame-load", this.#onMoment);
        document.removeEventListener(WRITES_SETTLED_EVENT, this.#onMoment);
        this.element.removeEventListener("focusout", this.#onMoment);
    }

    // ── Private ───────────────────────────────────────────────────────────

    #onChanged;
    #onMoment;

    #reloadIfBehind() {
        if (!this.element.isConnected || heard <= Math.max(this.sequenceValue, ownTasksWriteSequence(), reloadedFor)) {
            return;
        }

        const frame = this.element.closest("turbo-frame#tasks-pane-frame");

        if (this.#dialogOpen() || this.#typing() || this.#parked() || this.#busy(frame) || ownWritesInFlight() > 0) {
            return;
        }

        const address = this.element.querySelector("[data-tasks-pane-scroll]")?.dataset.tasksPaneScroll;

        if (!frame || !address) {
            return;
        }

        reloadedFor = heard;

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

    /**
     * Turbo marks a frame `busy` from the moment it asks for a page until that
     * page is drawn; the instance the load brings runs the held reload.
     */
    #busy(frame) {
        return null !== frame && true === frame.hasAttribute("busy");
    }

    #parked() {
        return null !== this.element.closest(".layout-park");
    }
}

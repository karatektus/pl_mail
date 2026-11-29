import { Controller } from "@hotwired/stimulus";
import { leave } from "../../motion.js";
import { requestFailed } from "../../request_errors.js";

/**
 * The Happening soon pane (PaneKind::Insights): waving away one row, waving
 * away the lot, keeping up when the extractor finds something new, and saying
 * whether the pane has anything to show.
 *
 * Mounted on the pane's <section data-layout-pane="insights">
 * (_layout/_mailbox.html.twig), which survives every load of its frame:
 * Turbo swaps a frame's children and keeps the frame and everything around
 * it. That is what lets an empty pane still hear `insights.changed`. The
 * buttons inside the frame still reach this controller, because a Stimulus
 * action resolves to the nearest ancestor carrying its identifier.
 *
 * ── Empty is folded ──────────────────────────────────────────────────────────
 *
 * The section carries `data-pane-empty` while it has no rows, which folds its
 * cell away in a workspace (see "Workspaces" in app.css) and keeps its tab off
 * the strip below lg. It starts out empty, so nothing flashes open before the
 * first load; whatever changes the frame's contents says again from what is
 * now in it, and tells layout--workspace with `layout:pane-content` so the tab
 * strip can follow. `data-pane-count` is the tab's badge.
 *
 * Watched with a MutationObserver rather than on `turbo:frame-load`, because
 * not every fill is a frame load: a workspace switch to other account groups
 * fills this frame from WorkspaceRedrawController's stream, which Turbo
 * renders without one. The pane shows the workspace's accounts, so that fill
 * is the one that most often turns it from empty to not.
 *
 * Values:
 *   token      — CSRF for `insight-dismiss`, the per-row endpoint
 *   paneToken  — CSRF for `insight-pane-dismiss`, the whole-pane endpoint
 *   paneUrl    — where the whole-pane dismissal POSTs
 *
 * Targets:
 *   frame      — turbo-frame#insight_pane
 *
 * Action params:
 *   url        — the per-row dismiss endpoint, on the row's own menu item
 *
 * Routes used:
 *   row    → POST /insights/{id}/dismiss
 *   pane   → POST /insights/pane/dismiss
 *   reload → the frame's own `src`, GET /insights/pane
 *
 * Both tokens are values rather than going through csrf.js, for the reason
 * radar_controller documents: these are the per-action tokens the two
 * endpoints check, not the shared `ajax` one.
 *
 * Nothing is removed before the server has said ok. An optimistic removal would
 * eat the card on an expired session and hand it back on the next load, which
 * reads as the dismissal "not sticking". That is the one behaviour
 * MailInsight's dismissedAt column exists to rule out.
 *
 * ── Parked ───────────────────────────────────────────────────────────────────
 *
 * A workspace without this pane keeps it in the park, hidden. A nudge then
 * loads nothing (a pane nobody can see is not worth a request) and is
 * remembered instead; the next `layout:changed` that finds the pane placed
 * reloads it.
 *
 * ── The dismiss/refresh race ────────────────────────────────────────────────
 *
 * A refresh and a dismissal both want the same DOM, and they arrive from
 * different directions: the user presses ✕ while an `insights.changed` is
 * already on the wire.
 *
 * DURING the round trip `#busy` holds refreshes off. A reload landing
 * mid-flight would swap in rows drawn by a server that does not yet know
 * about the press, and they would visibly come back a beat after being waved
 * away. A refresh that arrives during that window is not dropped, it is
 * REMEMBERED in `#missed`.
 *
 * AFTER the rows are gone, the server holds the dismissal, so any reload from
 * then on is correct: InsightPane::rowsFor re-derives it on every request. So
 * the remembered reload runs then, whether the press succeeded or failed. One
 * case is left: a reload that was already in flight before the press. Its
 * answer was rendered before the dismissal and would draw the old rows back.
 * Turbo marks a frame that is loading `busy`, and a new load cancels the one
 * in flight, so a busy frame is simply reloaded once more.
 */

/**
 * Published by the mercure controller when the hub says `insights.changed` on
 * this user's topic. Listened for on `document` rather than through a
 * data-action, the way ui--sidebar and rules--rule-run do: the event is
 * dispatched on <body>, which is an ANCESTOR of this frame, so it never reaches
 * a listener nested inside. It only passes here on its way up to document.
 *
 * No EventSource of its own: `core--mercure` is already mounted on <body> for
 * every mailbox page and its stream is shared at module scope. A second
 * subscription would be a second socket for a message the first one already has.
 */
const CHANGED_EVENT = "core--mercure:insights-changed";

export default class extends Controller {
    static targets = ["frame"];

    static values = {
        token:     String,
        paneToken: String,
        paneUrl:   String,
    };

    connect() {
        this.#observer = new MutationObserver(() => this.#count());
        this.#observer.observe(this.frameTarget, { childList: true, subtree: true });
        this.#count();

        this.#busy = false;
        this.#missed = false;
        this.#stale = false;

        this.#onChanged = () => this.#refresh();
        document.addEventListener(CHANGED_EVENT, this.#onChanged);

        // A nudge that came while the pane was parked, run once it is placed.
        this.#onLayout = () => {
            if (true === this.#stale && false === this.#parked()) {
                this.#stale = false;
                this.#refresh();
            }
        };
        document.addEventListener("layout:changed", this.#onLayout);
    }

    disconnect() {
        this.#observer.disconnect();
        document.removeEventListener(CHANGED_EVENT, this.#onChanged);
        document.removeEventListener("layout:changed", this.#onLayout);
    }

    /** The ✕ in the header: every row, until something new turns up. */
    async dismissPane(event) {
        const band = this.#band();

        if (true === await this.#post(event.currentTarget, this.paneUrlValue, this.paneTokenValue)) {
            // The rows leave as one thing because that is what was pressed.
            // The same 120ms radar_controller argues for, hidden inside a round
            // trip that was happening anyway.
            this.#leave(band, () => band?.remove());
        }
    }

    /** A row's `⋮` → Dismiss: this insight, and the pane with it if it was the last. */
    async dismiss(event) {
        const { url } = event.params;
        const card = event.currentTarget.closest("[data-insight-card]");

        if (false === await this.#post(event.currentTarget, url, this.tokenValue)) {
            return;
        }

        this.#leave(card, () => card?.remove());
    }

    // ── Private ───────────────────────────────────────────────────────────

    #busy;
    #missed;
    #stale;
    #onChanged;
    #onLayout;
    #observer;

    /**
     * POSTs a dismissal and says whether it stuck.
     *
     * The button is disabled for the round trip so a slow network cannot take a
     * second click. The endpoints are idempotent; this is about not looking
     * broken, not about safety.
     */
    async #post(button, url, token) {
        this.#busy = true;
        button.disabled = true;

        let response;

        try {
            response = await fetch(url, {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-Token": token,
                },
            });
        } catch {
            requestFailed(null);
            this.#release();

            return false;
        } finally {
            button.disabled = false;
        }

        // The card stays; without the toast the click would look ignored.
        if (requestFailed(response)) {
            this.#release();

            return false;
        }

        // Deliberately still busy. The removal is what ends this dismissal
        // (#leave releases), and until it is done a reload could still draw
        // rows over it.
        return true;
    }

    /**
     * Animates `element` out, runs `removed`, counts what is left, then lets
     * refreshes through.
     *
     * Once only: `leave` can call back twice (on animationend, and again from
     * its safety timeout), and a second release would reload a second time.
     * With no element to animate there is nothing to wait for.
     */
    #leave(element, removed) {
        let done = false;
        const finish = () => {
            if (done) {
                return;
            }

            done = true;
            removed();

            // The last card took the rows with it: what the server renders
            // with nothing to say, and the pane folds.
            if (null === this.element.querySelector("[data-insight-card]")) {
                this.#band()?.remove();
            }

            this.#count();
            this.#release({ stale: this.frameTarget.hasAttribute("busy") });
        };

        if (element) {
            leave(element, finish);
        } else {
            finish();
        }
    }

    /**
     * The dismissal is over, stuck or not: let refreshes through again, and
     * run the one that was missed meanwhile. `stale` is a load that was
     * already in flight before the press, whose answer predates the dismissal.
     */
    #release({ stale = false } = {}) {
        this.#busy = false;

        if (true === this.#missed || true === stale) {
            this.#missed = false;
            this.#refresh();
        }
    }

    #refresh() {
        if (true === this.#busy) {
            this.#missed = true;

            return;
        }

        if (this.#parked()) {
            this.#stale = true;

            return;
        }

        this.frameTarget.reload();
    }

    /**
     * Whether the pane has rows, how many and the first of them, on the
     * section where the stylesheet, the tab strip and the pane's bar read it,
     * and a word to layout--workspace that it may have changed.
     */
    #count() {
        const rows = this.element.querySelectorAll("[data-insight-card]").length;
        const empty = 0 === rows;
        // The line the pane's bar shows while it is minimised (#791).
        const summary = 0 === rows ? "" : (this.element.querySelector("[data-pane-summary]")?.dataset.paneSummary ?? "");

        if (empty === this.element.hasAttribute("data-pane-empty")
            && String(rows) === (this.element.dataset.paneCount ?? "0")
            && summary === (this.element.dataset.paneSummary ?? "")) {
            return;
        }

        this.element.toggleAttribute("data-pane-empty", empty);
        this.element.dataset.paneCount = String(rows);
        this.element.dataset.paneSummary = summary;
        this.element.dispatchEvent(new CustomEvent("layout:pane-content", { bubbles: true }));
    }

    #parked() {
        return null !== this.element.closest(".layout-park");
    }

    /** The rows, looked up each time: every reload replaces them. */
    #band() {
        return this.element.querySelector("[data-insight-pane]");
    }
}

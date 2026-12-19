// assets/controllers/list_toolbar_controller.js
//
// Drives the Gmail-style toolbar above the message list.
//
// The master "checkbox" is a <button role="checkbox"> whose visual state
// (border colour, fill, checkmark/dash SVG) is set entirely here in JS.
// We avoid <input type="checkbox"> + CSS peer-* because the checkmark SVG
// lives *inside* the label, not as a peer sibling, so peer-checked: cannot
// reach it.

import { Controller } from "@hotwired/stimulus";
import * as Turbo from "@hotwired/turbo";
import { jsonCsrfHeaders } from "../../csrf.js";
import { clearSelection, enterView, restoreSelection, rowType, selectWholeView, selection, wholeView } from "../../mail_selection.js";
import { announceWrite } from "../../mail_writes.js";
import { askConfirm } from "../../confirm.js";
import { requestFailed } from "../../request_errors.js";
import { leavesList, takeOut } from "../../optimistic_rows.js";

// Classes applied to the checkbox button in each state
const CB_BASE   = "border-field-border bg-field";
const CB_ACTIVE = "border-accent bg-accent";

// Base path prefix for all status actions — must match Symfony routing.
// Individual action URLs are built as: STATUS_BASE + "/thread/{id}/{action}"
const STATUS_BASE = "/status";

export default class extends Controller {
    static targets = [
        "checkboxBtn",     // the <button role="checkbox"> that acts as master checkbox
        "checkmark",       // the ✓ SVG inside checkboxBtn
        "indeterminate",   // the — SVG inside checkboxBtn
        "selectMenu",      // the dropdown
        "selectMenuBtn",
        "actions",         // wrapper div around bulk-action buttons
        "selectionCount",
        "viewBanner",       // the "select all N in this view" strip
        "viewBannerText",
        "viewBannerAction",
        "wholeView",        // "All N in this view", in the select menu
        "tickedOnly",       // More-menu rows that never take a whole view: Star, Pin
    ];

    static values = {
        total: Number,
        // What this list is showing, in the vocabulary the list template
        // already uses for itself ({% block list_scope %}) — see
        // App\Service\Mail\ListViewResolver. `scopeValue` carries the
        // category for the inbox and the label id for a label view.
        // `viewScope` / `viewValue`, not `scope` / `scopeValue`: Stimulus
        // spells a value as `data-…-<name>-value`, so a value called
        // `scopeValue` becomes `data-…-scope-value-value` while `scope` becomes
        // `data-…-scope-value`. The two are one character apart in the markup
        // and mean entirely different things, which is how the view descriptor
        // arrived empty and the bulk action archived nothing while answering
        // 200.
        viewScope: String,
        viewValue: String,
        unreadOnly: Boolean,
        // Which list this is, page number aside — what a selection carried
        // across pages belongs to. See assets/mail_selection.js.
        viewKey: String,
        i18n: Object,
    };

    /**
     * True once "select all N" has been pressed: the selection is the VIEW,
     * not the rows on screen.
     *
     * Cleared by anything that changes what is selected, including a bulk
     * action finishing — a person who deleted everything and then clicks
     * Archive must not archive everything that arrived since.
     *
     * Kept in assets/mail_selection.js, not on this controller: this toolbar
     * is a new one on every page of the list, and the flag used to be lost
     * with the old one (#804).
     */
    get #allInView() {
        return wholeView();
    }

    set #allInView(on) {
        selectWholeView(on);
    }

    // ── Lifecycle ─────────────────────────────────────────────────────────

    connect() {
        // Listen for the custom event fired by message_row_controller when
        // a row checkbox changes.
        this._onRowChange    = this._rowsChanged.bind(this);
        this._onClickOutside = this._closeSelectMenu.bind(this);
        this._onLabelView    = this._labelWholeView.bind(this);

        this.element.addEventListener("mail--list-toolbar:row-changed", this._onRowChange);
        this.element.addEventListener("mail--label-menu:wholeView", this._onLabelView);
        document.addEventListener("click", this._onClickOutside, { capture: true });

        // This toolbar is inside the list frame, so it is a new one on every
        // page of the same list. What was ticked on the page before is put
        // back where it is on screen again, and counted where it is not.
        enterView(this.viewKeyValue);
        restoreSelection();

        this._syncFromRows();
    }

    disconnect() {
        this.element.removeEventListener("mail--list-toolbar:row-changed", this._onRowChange);
        this.element.removeEventListener("mail--label-menu:wholeView", this._onLabelView);
        document.removeEventListener("click", this._onClickOutside, { capture: true });
    }

    /**
     * A row was ticked or unticked by something other than this toolbar.
     *
     * A whole-view selection does not survive that. "All 195 are selected" with
     * one row visibly unticked is a sentence and a picture that disagree, and
     * the request believed the sentence: the action ran on all 195, including
     * the one somebody had just taken out. The docblock on #allInView always
     * said anything that changes the selection clears it; unticking a row was
     * the change that did not.
     *
     * Only when a row is actually unticked. The mail pane sends this same
     * event after a background refresh puts the ticks back, and a refresh is
     * not the reader changing their mind.
     */
    _rowsChanged() {
        if (true === this.#allInView && this._rowCheckboxes().some((cb) => false === cb.checked)) {
            this.#allInView = false;
        }

        this._syncFromRows();
    }

    // ── Master checkbox (click handler) ───────────────────────────────────

    toggleAll() {
        this.#allInView = false;

        // If anything is checked (all or some), uncheck everything.
        // If nothing is checked, check everything.
        const checkedCount = this._checkedRows().length;
        const targetState  = checkedCount === 0;

        this._setAllRows(targetState);
        this._syncFromRows();
    }

    // ── Select-type dropdown ──────────────────────────────────────────────

    toggleSelectMenu(event) {
        event.stopPropagation();
        this.selectMenuTarget.classList.toggle("hidden");
    }

    selectAll(event) {
        event?.preventDefault();
        this.#allInView = false;
        this._setAllRows(true);
        this._syncFromRows();
        this._closeSelectMenu();
    }

    selectNone(event) {
        event?.preventDefault();
        this.#allInView = false;
        // None means none: the rows on other pages too. It is the one control
        // that reaches them — the master checkbox works the page it is on.
        clearSelection();
        this._setAllRows(false);
        this._syncFromRows();
        this._closeSelectMenu();
    }

    selectRead(event) {
        event?.preventDefault();
        this._selectBy((li) => li.dataset.unread !== "true");
        this._closeSelectMenu();
    }

    selectUnread(event) {
        event?.preventDefault();
        this._selectBy((li) => li.dataset.unread === "true");
        this._closeSelectMenu();
    }

    selectStarred(event) {
        event?.preventDefault();
        this._selectBy((li) => li.dataset.starred === "true");
        this._closeSelectMenu();
    }

    // ── Bulk actions ──────────────────────────────────────────────────────

    async archiveSelected() {
        await this._bulkPost("archive");
    }

    async deleteSelected() {
        await this._bulkPost("trash");
    }

    /**
     * A row of the "More" menu that is itself a menu: Snooze, Label.
     *
     * The row closes "More" (its own second action) and this opens the panel
     * it names, by pressing that panel's trigger — laid unseen over the same
     * button, and also what the `b` and `l` keys press.
     *
     * A tick later, not now. This click is still on its way up the document,
     * and to a menu opened in the middle of it it is a click outside: both
     * menus close on one, so the panel would open and shut in the same event.
     */
    openFlyout(event) {
        const { flyout } = event.params;
        const trigger = this.element.querySelector(`[data-toolbar-flyout="${flyout}"]`);

        setTimeout(() => trigger?.click(), 0);
    }

    /**
     * The toolbar's spam button: the selection goes to Spam, and that is all.
     *
     * The same move "Move to → Spam" makes, without opening the picker. No
     * filter is offered here, unlike the button on one conversation — a
     * selection has no single sender to offer one for.
     */
    async spamSelected() {
        await this._bulkPost("move-to", { role: "spam" });
    }

    /**
     * Stars everything ticked. Only ever on, like the drop on Starred whose
     * endpoint this is.
     *
     * Not for a whole-view selection: the server takes a star for named
     * conversations only (BulkStatusController::EXPLICIT_ONLY), and would
     * answer that with an error about a button somebody simply pressed.
     */
    async starSelected() {
        if (true === this.#allInView) {
            return;
        }

        await this._bulkPost("star");
    }

    /**
     * Opens a forward with the ticked rows attached as .eml files (#1199).
     *
     * GET /compose/forward-attached, with `conversations[]` or `messages[]` after
     * what a row is in this list (rowType(), #615); the server picks a
     * conversation's newest message. Into the dock, the way a mailto: link
     * fills it (mail--message-frame#openMailto), and to the page when there is
     * no dock, which the server redirects into one. Ticked rows only.
     */
    forwardAttached() {
        const ids = this._selectedIds();

        if (true === this.#allInView || 0 === ids.length) {
            return;
        }

        const key    = "message" === rowType() ? "messages[]" : "conversations[]";
        const params = new URLSearchParams(ids.map((id) => [key, String(id)]));
        const url    = `/compose/forward-attached?${params}`;
        const dock   = document.querySelector("turbo-frame#compose_dock");

        if (null === dock) {
            window.location.assign(url);

            return;
        }

        // The same selection twice leaves `src` as it was, and a frame told
        // to load the URL it already has does not fetch it again.
        if (dock.getAttribute("src") === url) {
            dock.reload();

            return;
        }

        dock.src = url;
    }

    /**
     * Pins the ticked conversations, or unpins them if every one is pinned
     * already (#654). Ticked rows only: a whole view pinned at once would put
     * the whole view at the top, which is no top at all.
     */
    async pinSelected() {
        if (true === this.#allInView) {
            return;
        }

        await this._bulkPost("pin");
    }

    /**
     * Deletes the ticked conversations for good — offered only in Spam, where
     * it stands in for Delete.
     *
     * Asks first, here and not through `data-turbo-confirm`, for the reason the
     * row's button does (see mail--message-row#purge): this posts with fetch(),
     * which Turbo never consults. The question names how many, because a
     * selection can run past what is on screen.
     *
     * A whole-view selection is how Spam or the bin is emptied: the count in
     * the question is then the view's total, and the server hands the work to
     * a background job (BulkStatusController::PURGEABLE_VIEWS).
     */
    async purgeSelected() {
        const count = true === this.#allInView ? this.totalValue : this._selectedIds().length;

        if (0 === count) {
            return;
        }

        const i18n     = this.i18nValue ?? {};
        const question = (1 === count ? i18n.purgeConfirmOne : i18n.purgeConfirmMany) ?? "";

        if (false === await askConfirm(question.replace("%count%", String(count)))) {
            return;
        }

        await this._bulkPost("purge");
    }

    async markReadSelected() {
        await this._bulkPost("read", { read: true });
    }

    async markUnreadSelected() {
        await this._bulkPost("read", { read: false });
    }

    /**
     * Extend the selection past the page, to everything in this view.
     *
     * Offered only when every row on screen is already selected and there are
     * more than fit — the state where "select all" has visibly done less than
     * the words promise. It is what a bin holding a hundred and ninety-five
     * messages needs, and the same gesture as selecting every starred mail.
     */
    selectAllInView(event) {
        event?.preventDefault();

        this.#allInView = true;
        this._syncFromRows();
    }

    /**
     * The same selection, reached from the select menu in one step.
     *
     * The banner is an offer made after the fact — it appears once a page is
     * fully ticked — and that made it the only door: nothing said a whole
     * folder could be selected until most of the gesture had been made. The
     * menu entry ticks the page and widens to the view together, and the
     * banner then shows what it always shows for a widened selection,
     * including the way back.
     */
    selectWholeView(event) {
        event?.preventDefault();

        this._setAllRows(true);
        this.#allInView = true;
        this._syncFromRows();
        this._closeSelectMenu();
    }

    /** Back to the rows on screen. */
    clearViewSelection(event) {
        event?.preventDefault();

        this.#allInView = false;
        clearSelection();
        this._setAllRows(false);
        this._syncFromRows();
    }

    /**
     * The wake time arrives as a param from the snooze menu (mail--snooze-menu),
     * which computes it in the browser — the server has no timezone for the
     * session. Absent, this clears the snooze on the selection.
     */
    async snoozeSelected(event) {
        const { until = null } = event?.params ?? {};

        // _bulkPost reads the selection itself, whole-view included. This used
        // to pass the ids as a first argument, which shifted "snooze" into the
        // body slot and posted to /status/bulk/[object Array] — every bulk
        // snooze answered 404 and nothing moved.
        await this._bulkPost("snooze", { until });
    }

    /**
     * "Move to", for the selection. The target arrives in the event the move
     * menu dispatches (mail--move-menu:picked) rather than as a param, because
     * the menu is a controller of its own and only this one knows what is
     * selected — the ticked rows, or the whole view.
     *
     * The view goes with every bulk post already, and here it is not just for
     * resolving a whole-view selection: it is how the server knows which label
     * the move takes off. See App\Service\Mail\MoveToService.
     */
    async moveSelected(event) {
        const { labelId, role } = event.detail ?? {};

        if (!labelId && !role) {
            return;
        }

        // One or the other: a label the user made by id, a system place by
        // role. Whichever the menu sent is passed on as it came.
        await this._bulkPost("move-to", role ? { role } : { labelId });
    }

    /**
     * "Label as", for a whole-list selection (#804). The label menu sends the
     * ticked rows itself; this is the one case it cannot, and hands over.
     */
    async _labelWholeView(event) {
        const { labelId, attach } = event.detail ?? {};

        if (!labelId || false === this.#allInView) {
            return;
        }

        await this._bulkPost("label", { labelId, attach });
    }

    // ── Private ───────────────────────────────────────────────────────────

    /**
     * All row checkboxes in the visible list.
     *
     * Not those of a row hidden while its action is under way (#335): it has
     * left the list as far as the reader can see, and "select all" pressed in
     * that moment must not reach it.
     */
    _rowCheckboxes() {
        return Array.from(
            document.querySelectorAll(
                "#message-list [data-controller~='mail--message-row']:not([hidden]) input[type='checkbox']",
            ),
        );
    }

    _checkedRows() {
        return this._rowCheckboxes().filter((cb) => cb.checked);
    }

    /**
     * The ticked rows on this page and the ones ticked on others — see
     * assets/mail_selection.js, which is where the second half lives.
     */
    _selectedIds() {
        return selection().map((selected) => selected.id).filter(Boolean);
    }

    _setAllRows(checked) {
        this._rowCheckboxes().forEach((cb) => { cb.checked = checked; });
    }

    _selectBy(predicate) {
        this.#allInView = false;
        this._rowCheckboxes().forEach((cb) => {
            const li = cb.closest("li");
            cb.checked = li ? predicate(li) : false;
        });
        this._syncFromRows();
    }

    /**
     * One request for the whole selection.
     *
     * @param {string} action - POST /status/bulk/{action}: archive | trash | read | restore | snooze | move-to | star | purge
     * @param {object} body   - optional JSON body (e.g. { read: true }, { until }, { labelId } or { role })
     *
     * It used to be one request per conversation, fired in parallel. That is
     * survivable for the fifty rows a page holds and impossible for what this
     * now offers: "select all" over a bin of two hundred would have opened two
     * hundred connections, and a real mailbox is worse.
     *
     * It also could not answer for the list. Each response redrew its own row
     * and knew nothing else, so a list that lost four of five rows still said
     * "1–5 of 5" and an emptied one never showed its empty state — the pager
     * and the placeholder belong to the LIST, and no row-shaped response
     * carries them. The bulk response refreshes the frame instead.
     *
     * The ticked rows an action takes out of this list are hidden before the
     * request goes and put back, still ticked, if it fails (#335) — see
     * assets/optimistic_rows.js. Not for a whole-view selection: that is
     * answered by a background job that has not done anything yet when the
     * response arrives (mail/_job_started.stream.html.twig), so the refresh
     * that follows would draw the rows straight back, and they would then
     * leave a second time as the job reached them. Those rows wait for the
     * job, as they always have, and the toast says it started.
     */
    async _bulkPost(action, body = {}) {
        const ids = this.#allInView ? [] : this._selectedIds();

        if (false === this.#allInView && ids.length === 0) {
            return;
        }

        const gone = false === this.#allInView && true === leavesList(action, body)
            ? takeOut(this._checkedRows().map((cb) => cb.closest("li")))
            : null;

        let failed = false;

        // Holds the mail pane's refresh of the list frame for the duration —
        // see mail--mail-pane#hold. Without it the frame reloads mid-run and
        // the rows being acted on are replaced underneath the request — or,
        // now, the hidden rows are drawn back before the answer is in.
        this.#hold("writing");

        try {
            const send = (extra = {}) => fetch(`${STATUS_BASE}/bulk/${action}`, {
                method: "POST",
                headers: jsonCsrfHeaders(),
                body: JSON.stringify({
                    ...body,
                    ...extra,
                    ids,
                    type: rowType(),
                    all: this.#allInView,
                    scope: this.viewScopeValue,
                    value: this.viewValueValue,
                    unreadOnly: this.unreadOnlyValue,
                }),
            });

            let response = await send();

            // The pin reminder (#654): the server asks instead of pinning, and
            // a yes sends the same selection again, confirmed. A no is not a
            // failure — nothing was meant to happen, so there is no toast.
            if (409 === response.status && "pin" === action) {
                const question = await response.json();
                const confirmed = await askConfirm(question.reminder, {
                    confirm: question.confirm,
                    link: { href: question.settingsUrl, text: question.settings },
                });

                if (false === confirmed) {
                    gone?.putBack();
                    return;
                }

                response = await send({ confirmed: true });
            }

            // Nothing moved, and the toast is the only thing that can say so
            // — together with the rows coming back where they were.
            if (requestFailed(response)) {
                failed = true;
                gone?.putBack();
                return;
            }

            // The rows first, so the click has an answer immediately, then the
            // list itself for the pager and the empty state — see
            // thread/status/_bulk.stream.html.twig for why it takes both.
            Turbo.renderStreamMessage(await response.text());

            // The list itself — the pager, the empty state, the total — is
            // re-read by the mail pane when the "written" event below releases
            // its hold. NOT by frame.reload(): this frame is rendered inline
            // and has no `src`, and reload() on a src-less turbo-frame does
            // nothing at all, silently. That is worth writing down, because it
            // looks exactly like a refresh that ran and found no changes.
        } catch {
            failed = true;
            gone?.putBack();
            requestFailed(null);
        } finally {
            // After the rows are back, never before: the release re-reads the
            // list, and it should find it as the server still has it.
            this.#hold("written");
            announceWrite();

            // Leaving #allInView set is how a second click would act on
            // everything that had arrived since — which is the shape of the
            // desync that was reported, made worse. So that goes either way.
            this.#allInView = false;

            // The ticks are spent by an action that ran. One that failed
            // leaves them as they were, so the rows that came back are the
            // rows that were chosen, and trying again is one click.
            if (false === failed) {
                clearSelection();
                this._setAllRows(false);

                // Hidden rows are not among _rowCheckboxes(). Most are gone by
                // now; one the server kept (and drew again) is a new element,
                // and this is for the rest.
                gone?.rows.forEach((row) => {
                    row.querySelectorAll("input[type='checkbox']").forEach((cb) => { cb.checked = false; });
                });
            }

            this._syncFromRows();
        }
    }

    /**
     * Single source of truth for all visual state.
     * Called after any change to row checkboxes or the master button.
     */
    _syncFromRows() {
        const all          = this._rowCheckboxes();
        const checkedCount = all.filter((cb) => cb.checked).length;
        const allChecked   = all.length > 0 && checkedCount === all.length;
        const someChecked  = checkedCount > 0 && checkedCount < all.length;
        // Counted over every page, not this one: somebody who ticked three
        // rows and pressed "next" still has three selected, and the actions
        // have to be there to use on them.
        const selectedCount = this._selectedIds().length;
        const hasSelection  = selectedCount > 0;

        // ── Master checkbox button visual state ──────────────────────────
        this._setCheckboxState(allChecked, someChecked);

        if (this.hasActionsTarget) {
            this.actionsTarget.classList.toggle("hidden",  !hasSelection);
            this.actionsTarget.classList.toggle("flex",     hasSelection);
            this.actionsTarget.setAttribute("aria-hidden", String(!hasSelection));
        }

        // ── Count label ──────────────────────────────────────────────────
        if (this.hasSelectionCountTarget) {
            this.selectionCountTarget.textContent = this.#allInView
                ? String(this.totalValue)
                : (selectedCount > 0 ? String(selectedCount) : "");
        }

        this.#syncViewBanner(allChecked);
        this.#syncWholeViewEntry(all.length);
        this.#syncTickedOnly();
    }

    /**
     * Star and Pin, greyed while the whole view is selected (#804).
     *
     * Neither takes a whole view (BulkStatusController::EXPLICIT_ONLY), and
     * both used to stay pressable and do nothing: no request, no toast, and a
     * selection that still said "All 51". Disabled, with the reason on hover.
     */
    #syncTickedOnly() {
        const off = this.#allInView;
        const why = (this.i18nValue ?? {}).tickedOnly ?? "";

        for (const row of this.tickedOnlyTargets) {
            row.disabled = off;
            row.toggleAttribute("aria-disabled", off);

            if (true === off && "" !== why) {
                row.title = why;
            } else {
                row.removeAttribute("title");
            }
        }
    }

    /**
     * Whether this list names itself to the server at all.
     *
     * `*` is the layout's default, left by a list that has no scope the worker
     * can resolve — one account's inbox, for one. "Select all N" there used to
     * be offered, accepted and run as a job over nothing (#711); the server
     * refuses it now, and this keeps the offer from being made in the first
     * place rather than answered with an error.
     */
    #viewNamed() {
        return "" !== this.viewScopeValue && "*" !== this.viewScopeValue;
    }

    /**
     * The menu entry, kept true to the total.
     *
     * Rendered by the server for the total it knew, and the total moves: mail
     * arrives, a bulk action empties a page. Redrawn from the value the banner
     * reads, so the two cannot name different numbers, and hidden where the
     * view fits on the page and "All" already means all of it — or where the
     * list has no name the server could act on.
     */
    #syncWholeViewEntry(rowCount) {
        if (false === this.hasWholeViewTarget) {
            return;
        }

        const entry = this.wholeViewTarget;

        const offered = this.totalValue > rowCount && true === this.#viewNamed();

        // Both, as the actions wrapper does with `flex`: two display utilities
        // on one element are decided by stylesheet order, not by intent.
        entry.classList.toggle("hidden", false === offered);
        entry.classList.toggle("block", offered);
        entry.textContent = (entry.dataset.label ?? "").replace("%count%", String(this.totalValue));
    }

    /**
     * The "and the other 145" offer.
     *
     * Shown only where "select all" has visibly done less than the words
     * promise: every row on screen is ticked AND the view holds more than fit.
     * On a list that fits on one page there is nothing to extend to, and
     * offering it anyway would be a control that does nothing.
     */
    #syncViewBanner(allChecked) {
        if (false === this.hasViewBannerTarget) {
            return;
        }

        const extendable = allChecked
            && this.totalValue > this._rowCheckboxes().length
            && true === this.#viewNamed();

        this.viewBannerTarget.classList.toggle("hidden", false === (extendable || this.#allInView));

        if (false === this.hasViewBannerTextTarget) {
            return;
        }

        // Two sentences, because they say opposite things: one offers to widen
        // the selection, the other reports that it IS widened and offers the
        // way back. A single string with a number swapped in would have to be
        // one or the other.
        const i18n = this.i18nValue ?? {};

        // Every string goes through the same substitution, including the
        // BUTTON. Three of the four carry %count% and the button's is one of
        // them — "Select all %count%" — so substituting only the sentence put
        // the raw placeholder on screen, in the one control the banner exists
        // to offer. Applied to all four rather than to the three that need it
        // today, because which strings carry the number is the translator's
        // business and this should not have to be revisited when one does.
        const say = (key) => (i18n[key] ?? "").replace("%count%", String(this.totalValue));

        this.viewBannerTextTarget.textContent = this.#allInView
            ? say("allSelected")
            : say("selectAll");

        if (this.hasViewBannerActionTarget) {
            this.viewBannerActionTarget.textContent = this.#allInView
                ? say("clear")
                : say("selectAllAction");

            this.viewBannerActionTarget.setAttribute(
                "data-action",
                this.#allInView
                    ? "click->mail--list-toolbar#clearViewSelection"
                    : "click->mail--list-toolbar#selectAllInView",
            );
        }
    }

    /**
     * Sets the visual state of the master checkbox button.
     *
     * States:
     *   unchecked     — plain bordered box, no icon
     *   indeterminate — blue fill, dash icon
     *   checked       — blue fill, checkmark icon
     */
    _setCheckboxState(checked, indeterminate) {
        if (!this.hasCheckboxBtnTarget) { return; }

        const btn = this.checkboxBtnTarget;

        // aria
        btn.setAttribute("aria-checked", indeterminate ? "mixed" : String(checked));

        // background / border
        const isActive = checked || indeterminate;
        btn.classList.remove(...CB_BASE.split(" "), ...CB_ACTIVE.split(" "));
        btn.classList.add(...(isActive ? CB_ACTIVE : CB_BASE).split(" "));

        // icons
        if (this.hasCheckmarkTarget) {
            this.checkmarkTarget.classList.toggle("hidden", !checked || indeterminate);
        }
        if (this.hasIndeterminateTarget) {
            this.indeterminateTarget.classList.toggle("hidden", !indeterminate);
        }
    }

    _closeSelectMenu() {
        if (this.hasSelectMenuTarget) {
            this.selectMenuTarget.classList.add("hidden");
        }
    }

    /**
     * The hold and its release, raised on <body> rather than on this toolbar
     * (#924). The layout binds them to mail--mail-pane#hold/#release there,
     * and the toolbar lives inside the list frame: switch folder or page while
     * a slow bulk action is out and the frame is replaced, the toolbar is
     * detached, and a `written` dispatched on it reaches nobody. The hold then
     * never ends and the list stops refreshing for the rest of the visit.
     * mail--message-row does the same for the same reason. The names are the
     * ones this.dispatch() produced, so nothing listening changes.
     */
    #hold(phase) {
        document.body.dispatchEvent(new CustomEvent(`mail--list-toolbar:${phase}`, { bubbles: true }));
    }
}

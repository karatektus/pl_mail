import { Controller } from "@hotwired/stimulus";
import * as Turbo from "@hotwired/turbo";
import { Idiomorph } from "idiomorph";
import { leave, makeRoom, motionIsOff } from "../../motion.js";
import { requestFailed } from "../../request_errors.js";
import { ownWriteSequence } from "../../mail_writes.js";
import { wholeView } from "../../mail_selection.js";
import { isCopy, keepLists, listsMayHaveChanged } from "../../kept_lists.js";

// MailboxSpecialUse values (see App\Domain\Enum\MailboxSpecialUse) mapped to
// the data-sync-scope tokens used by the list templates.
/** The frame wrapping the list itself — see templates/_layout/_mailbox.html.twig. */
const LIST_FRAME_ID = "inbox-list-frame";

const SYNC_SCOPES = {
    "\\Inbox": "inbox",
    "\\Sent": "sent",
    "\\Trash": "trash",
    "\\Drafts": "drafts",
    "\\Junk": "junk",
    "\\Archive": "archive",
};

/**
 * The floor between two list refreshes.
 *
 * A sync run publishes one mailbox.synced per mailbox per account, so a poll
 * across three accounts arrives as a burst rather than as one event. The old
 * in-flight guard only stopped two fetches overlapping, which left a burst of
 * eight producing eight sequential full-page requests — measured at eight
 * requests per ten seconds of an idle inbox. A burst is one refresh now; the
 * rest coalesce into a single trailing one.
 */
const MIN_REFRESH_MS = 15000;

/** Asks the server for the list frame alone — see App\Twig\ListFragmentGlobal. */
const FRAGMENT_HEADER = "X-List-Fragment";

/**
 * How long a `mail.changed` nudge waits before it is compared (#807).
 *
 * For this tab's own write the hub is quicker than the tab: the nudge arrives
 * before the response that carries the write's sequence has been read, and
 * compared at once it would look like somebody else's change and fetch the
 * list for nothing. The sidebar waits the same 400ms for the same reason.
 */
const CHANGED_SETTLE_MS = 400;

/**
 * The parts of the list frame a refresh is allowed to replace.
 *
 * A refresh used to assign over the whole frame, and the frame contains the
 * toolbar — so every refresh destroyed and rebuilt the bulk-action buttons.
 * That is fine while nobody is touching them and not fine at the one moment
 * they are certain to be touched: a refresh is fired after every bulk action
 * (see release), so doing two bulk actions in a row put a fresh fetch in flight
 * exactly as the second button was being pressed. The click landed on a node
 * that was replaced underneath it and did nothing — and because the swap also
 * rebuilt the rows, the selection it would have applied to was gone too, so the
 * failure was silent rather than loud.
 *
 * So the frame is no longer replaced; the parts of it that go stale are. The
 * toolbar's controls are not among them: they hold the selection and the
 * pointer, and nothing the server says about them can be news — their state is
 * derived from the checkboxes, which are right here. What IS news is the
 * category tabs' unread numbers and the "1–4 of 4" range, neither of which any
 * turbo-stream addresses, plus the rows themselves for a sync that brought new
 * mail. Those three are marked `data-list-region` in the templates.
 *
 * Order matters on the way out: rows last, so the selection is put back after
 * the elements holding it exist again.
 */
const REFRESHABLE_REGIONS = ["tabs", "pagination", "rows"];

/**
 * The one region that is morphed rather than assigned over, and why it is the
 * only one.
 *
 * `live.innerHTML = incoming.innerHTML` throws away the one thing the response
 * is richest in. The server sends the complete list — all fifty rows, freshly
 * rendered — so the difference between what is on screen and what should be is
 * sitting right there in the two trees, and assigning discards it. Every row
 * becomes a new node, which means the browser cannot tell one new mail from
 * fifty redrawn ones, an open row menu is destroyed, and focus inside the list
 * is lost.
 *
 * Morphing computes that difference instead, keyed on the row ids the templates
 * already emit (`id="thread_1234"`). Surviving rows keep their nodes; only what
 * actually changed is touched. Nothing about the server changes — it still
 * renders page one of fifty, still statelessly, and the response is still the
 * whole truth rather than a delta. That last part is the safety property: a
 * missed Mercure event costs a LATE redraw, never a wrong list, because there
 * is no accumulated client state to drift out of step.
 *
 * Tabs and pagination are morphed too, and the reasoning above is why this
 * comment used to say they were not. It said they "hold no state, no focus and
 * no identity, so morphing them would be machinery bought for nothing" — true
 * about state, and it missed what else morphing buys: the screen not moving.
 *
 * Assignment tears the tab strip down and builds it again on every refresh, so
 * the active tab, its underline and its count all blink — on the demo's Receive
 * button, which refreshes the list on purpose, that reads as the list flickering
 * rather than mail arriving. The rows animated beautifully and everything around
 * them flashed.
 *
 * Only the ROW morph needs the callbacks. The other two are plain content with
 * nothing the client owns, so they get a plain morph.
 */
const MORPHED_REGION = "rows";

/**
 * Attributes the morph must not touch, because the client owns them.
 *
 * `data-entered` and `data-enter` are written onto a row by motion.js when it
 * plays that row's entrance, `data-enter-scope` says WHICH entrance that was,
 * and `data-leaving` is written by the same file when one is on its way out.
 * None of them appear in the markup the server sends, and Idiomorph removes
 * attributes the incoming node does not have — so without this, every morph
 * would strip a row's record of what it is doing. The scope matters even
 * though the row is usually finished animating by the time a refresh lands:
 * a sync arriving mid-entrance would otherwise swap the row's timings under a
 * running animation.
 *
 * `data-selected` and `aria-current` are the same kind of thing: which row is
 * open beside the list is something only this controller knows (see
 * _markSelected), and the server renders every row as if none were.
 */
const CLIENT_OWNED = new Set([
    "data-entered", "data-enter", "data-enter-scope", "data-leaving",
    "data-selected", "aria-current",
    // The row swipe's marker and side. See SWIPED: a marked row is skipped whole, and these
    // two say which row it is and which way it is open, so they are not the server's to reset.
    "data-swipe-owned", "data-swipe-side",
    // The long-press marker on a row and its overlay, held while a finger is on them. See mail--row-hold.
    "data-pressed",
]);

/**
 * A menu, which stops being the server's business the moment it is opened.
 *
 * Preserving the node is not enough on its own. ui--dropdown shows a menu by
 * clearing `hidden`, and the server always renders it set, so a faithful morph
 * closes a menu somebody is reading in the same breath as fixing the older bug
 * where the whole thing was destroyed.
 *
 * `hidden` on the menu itself was the obvious exception to make and the wrong
 * one: the snooze menu ALSO hides individual entries and un-hides them on open,
 * so exempting one attribute on one element left the menu standing with its
 * contents blanked. The rule that holds is the broader one — an open menu is
 * under somebody's pointer, and nothing a background sync has to say about it
 * can be more important than that. It is skipped whole, children included, and
 * becomes the server's again the moment it closes.
 */
const MENU = '[data-ui--dropdown-target="menu"]';

/**
 * A row the client is holding: under a finger, or open for its swipe actions.
 *
 * Skipped whole, children included, like an open menu. The server's copy of the row
 * knows nothing about the drag, and its inline transform, its open panel and its
 * place in the gesture are all the client's. A refresh that resets any of them
 * closes a row a person is holding, or snaps it back under their finger. The marker
 * is removed when the row is released (row_swipe_controller.js #reset), and the
 * next refresh then brings the row up to date as usual.
 *
 * A refresh that REMOVES a marked row is not skipped: the morph takes the row out.
 * The gesture then gets no further events for that touch, because the touch targets
 * the detached node and its touchend never reaches the list. The stale sequence is
 * abandoned at the next one-finger touchstart (row_swipe_controller.js #touchStart).
 */
const SWIPED = "li[data-swipe-owned]";

/**
 * A row whose snooze or spam menu is open.
 *
 * The menus are not in the row any more — there is one of each for the list,
 * outside this frame (#496, mail--row-menus) — so the MENU rule above no longer
 * sees them. What is still in the row is the button the menu hangs from, marked
 * `aria-expanded="true"` while it is open, and the menu is placed against that
 * button's box. A refresh that redrew the row would reset the mark to the
 * server's "false", and the row's action strip, which stays visible on that
 * mark alone, would vanish from under the open menu. Skipped whole, like the
 * other two, until the menu closes.
 */
const MENU_OPEN = 'li:has([aria-haspopup="menu"][aria-expanded="true"])';

/**
 * One row of the list, as opposed to any of the hundreds of nodes inside one.
 *
 * The morph's add and remove hooks fire for every node they touch, most of
 * which are fragments being brought up to date — a span whose text changed, a
 * star that is no longer there. Both hooks below act only on whole rows, and
 * this is how they tell.
 *
 * Matched by selector rather than by asking whether the node's parent is the
 * list. That test looks equivalent and is not: Idiomorph inserts and morphs
 * through a proxy parent, so a node can be handed to a callback before it is
 * where it will end up, and `parentElement === live` is false for a row that is
 * unmistakably a row. Found the hard way, by an entrance that never got its
 * delay.
 */
const ROW = 'li[data-controller="mail--message-row"]';

/** The row checkboxes, whose `value` is the thread id. */
const ROW_SELECT = "input[data-thread-select]";

/** Told when the rows underneath it have been replaced. */
const TOOLBAR = "[data-controller~='mail--list-toolbar']";

export default class extends Controller {
    static targets = ["list", "reading"];
    static values = {
        open: Boolean,
        mailBoxId: Number,
        inboxUrl: String,
        // What follows a conversation that leaves the list: "list", "next" or
        // "previous" — see App\Domain\Enum\Mail\AutoAdvance and leaveAfter().
        advance: { type: String, default: "list" },
        // Whether the inbox's tabs are kept (kept_lists.js). A setting, off by default.
        keepTabs: { type: Boolean, default: false },
    };

    connect() {
        this._listUrl = this.openValue ? null : window.location.href;
        this._selectedPath = null;
        this._onPopState = this._handlePopState.bind(this);
        window.addEventListener("popstate", this._onPopState);

        // The workspace changed (#755): the message may have moved into its own
        // pane beside the list or back into the list's. See _fillBesideList for
        // the one case where that needs anything done.
        this._onSplitLayout = () => this._fillBesideList();
        document.addEventListener("layout:changed", this._onSplitLayout);

        // The open row's mark has to outlive anything that replaces the row.
        //
        // The morph keeps attributes this controller owns (see CLIENT_OWNED), but
        // a morph is only one way a row is replaced. Opening a message posts
        // that it was read, and the answer is a turbo-stream that swaps the
        // whole <li> for a fresh one the server rendered — which knows nothing
        // about what is open, so the mark was gone about a hundred milliseconds
        // after it was set. Found by looking at a screenshot, not by a test:
        // every assertion about the mark ran before the stream landed.
        //
        // So the rows are watched instead of the causes being enumerated. The
        // check is one query and only does anything when a mark is wanted and
        // missing; setting the attribute is not a child change, so this cannot
        // observe itself.
        this._selectionObserver = new MutationObserver(() => {
            if (null === this._selectedPath || null !== this.listTarget.querySelector("li[data-selected]")) {
                return;
            }

            this._markSelected(this._selectedPath);
        });
        this._selectionObserver.observe(this.listTarget, { childList: true, subtree: true });

        // The sidebar's mail links navigate the LIST FRAME rather than the
        // page (so the calendar pane holds perfectly still). This pane sits
        // outside that frame, so a swap would otherwise leave the previous
        // message open beside a list it was never part of, with a back-URL
        // pointing at the label the user just left. A swap shows the new
        // list and adopts its URL as the place `close` returns to.
        //
        // Beside the list that reasoning does not apply: the message was never
        // covering the list, so the swap has nothing to uncover and no reason to
        // close what is open. It stays, and so does the remembered row mark —
        // the mutation observer above puts the highlight back if the new list
        // has the row. Only an open message is kept; with none open the list is
        // shown as before, which is also what fills a frame that was never
        // rendered.
        this._onListSwap = (event) => {
            if (LIST_FRAME_ID !== event.target.id) {
                return;
            }

            this._listUrl = window.location.href;

            // A tab shown from its copy (kept_lists.js): now the real one.
            if (true === this._showsCopy) {
                this._refreshList({ immediate: true });
            }

            if (this._besideList() && false === this.readingTarget.classList.contains("hidden")) {
                return;
            }

            this._showList();
        };
        document.addEventListener("turbo:frame-load", this._onListSwap);
        // Turbo swaps the frame's contents and keeps the frame element, with
        // its data attributes, from the page before. Those name the list — what
        // a sync refreshes and what a row's buttons tell the server they were
        // pressed in (list_view.js) — so the incoming list's values are copied
        // across before it renders, or All Mail would go on describing itself
        // as whatever was open before it.
        this._onListRendering = (event) => {
            if (LIST_FRAME_ID === event.target.id) {
                this._showsCopy = isCopy(event.detail.newFrame);
                this._copyListContext(event.target, event.detail.newFrame);
            }
        };
        document.addEventListener("turbo:before-frame-render", this._onListRendering);

        // A message link from outside this pane — the contacts pane's
        // "Reference emails" — asks for it here, because a Stimulus action
        // only reaches controllers around the element clicked. Cancelling the
        // event tells the link this pane took it (see mail--open-in-pane).
        this._onOpenRequest = (event) => {
            event.preventDefault();
            this._openUrl(event.detail.url);
        };
        document.addEventListener("mail-pane:open", this._onOpenRequest);

        // The pane the conversation covers wants its place back (#997): its
        // bar was clicked, or something asked for it by name — a calendar in
        // the sidebar, a join card. The conversation closes as the back arrow
        // closes it, but its row stays marked, so the way back to it is one
        // click on the row that is already highlighted.
        this._onUncover = () => {
            if (false === this.readingTarget.classList.contains("hidden")) {
                this._keepSelected = true;
                this.close();
            }
        };
        document.addEventListener("mail-pane:uncover", this._onUncover);

        // A refresh that came due while the tab was in the background is held
        // rather than dropped, and taken the moment it is looked at again.
        this._refreshPending = false;
        this._lastRefreshAt = 0;
        this._refreshTimer = null;
        this._showsCopy = false;
        keepLists(this.keepTabsValue);

        // The change sequences the list is measured against (#807). `heard` is
        // the newest `mail.changed` this tab has been told about; `shown` is
        // what the list on screen includes — the page's own when it was drawn
        // (the sidebar renders it), then whatever had been heard when the last
        // refresh set off, since every change announced by then was committed
        // before the fetch asked. See onMailChanged().
        const rendered = parseInt(
            document.querySelector("[data-ui--sidebar-sequence-value]")?.getAttribute("data-ui--sidebar-sequence-value") ?? "",
            10,
        );

        this._shownSequence = Number.isFinite(rendered) ? rendered : 0;
        this._heardSequence = this._shownSequence;

        // Depth, not a boolean, for the reason auto_refresh_controller gives:
        // a bulk action fires one write per selected row and they overlap, so
        // the first to finish would otherwise resume refreshing while the rest
        // are still in flight.
        this._holds = 0;
        this._writesStarted = 0;

        this._onVisibility = () => {
            if (document.hidden) {
                return;
            }

            // Unconditionally, not only when a refresh was already pending.
            //
            // `_refreshPending` is set by a sync event that arrived while the
            // tab was hidden — and on a phone there are none to arrive. Android
            // suspends a backgrounded browser: the Mercure stream is dropped,
            // the poll timer stops, and server-sent events have no replay, so
            // everything that happened while the app was away is simply missed.
            // Coming back, nothing was pending, nothing refreshed, and the list
            // showed the state from before — mail read on another device still
            // bold, "New" badges another client had already retired. Reported as
            // read status and the New marker not updating on Android.
            //
            // The desktop case was hidden by the poll: a tab left open catches
            // up within a minute, which reads as "slow" rather than "wrong".
            //
            // One fragment fetch, and _refreshList() already coalesces bursts
            // and refuses while a write is in flight, so returning to the app
            // repeatedly costs at most one refresh per MIN_REFRESH_MS.
            this._refreshList();
        };
        document.addEventListener("visibilitychange", this._onVisibility);

        // Restore correct visual state on direct load / refresh
        if (this.openValue) {
            this._showReading();
            this._markSelected(window.location.pathname);
            this._fillBesideList();
        } else {
            this._showList();
        }
    }

    disconnect() {
        window.removeEventListener("popstate", this._onPopState);
        document.removeEventListener("layout:changed", this._onSplitLayout);
        this._selectionObserver?.disconnect();
        document.removeEventListener("turbo:frame-load", this._onListSwap);
        document.removeEventListener("turbo:before-frame-render", this._onListRendering);
        document.removeEventListener("mail-pane:open", this._onOpenRequest);
        document.removeEventListener("mail-pane:uncover", this._onUncover);
        document.removeEventListener("visibilitychange", this._onVisibility);

        // A trailing refresh outlives this controller otherwise: Turbo replaces
        // <body> on every visit, so an uncleared timer here is a fetch fired by
        // a controller that no longer has an element to write to — and one more
        // of them after every navigation.
        if (this._refreshTimer !== null) {
            clearTimeout(this._refreshTimer);
            this._refreshTimer = null;
        }

        // The same for a refresh queued behind one in flight.
        this._refreshAgain = null;
    }

    /**
     * A write started in the list — hold the refresh until it lands.
     *
     * The list refresh renders from server state, so one *issued* before a
     * write commits swaps the pre-write markup back in. That is bad enough on
     * its own; with a bulk action it is worse, because the rows are removed by
     * turbo-streams and a refresh landing mid-run replaces them with fresh
     * elements the remaining streams can no longer find. The archived rows then
     * stay on screen until something else redraws them.
     *
     * The same reasoning, and the same fix, as auto_refresh_controller#hold —
     * which is where this pattern is explained at length.
     */
    hold() {
        this._holds++;
        this._writesStarted++;
    }

    /**
     * The write finished. The list is re-read from the server.
     *
     * Unconditionally, where this used to refresh only if a sync had come due
     * while the write was held. That covered the rows — the streams the write
     * returns redraw those — and missed everything else in the frame, which no
     * stream addresses: the inbox's category tabs carry their own unread
     * numbers, and marking two threads unread left "General 2" over four bold
     * rows until a reload. The frame is one fragment fetch, and a person who
     * just pressed a bulk-action button is waiting on the answer.
     *
     * Still unconditional, and now safe to be. What made it unsafe was not the
     * fetch but what was done with the answer: the refresh assigned over the
     * whole frame, so the toolbar this was fired FROM was rebuilt underneath
     * the hand that fired it, and a second bulk action pressed straight after
     * the first landed on a replaced button. The refresh now leaves the toolbar
     * and the selection alone and updates only what has actually gone stale —
     * see REFRESHABLE_REGIONS.
     */
    release() {
        this._holds = Math.max(0, this._holds - 1);

        if (0 !== this._holds) {
            return;
        }

        this._refreshList({ immediate: true });
    }

    async open(event) {
        event.preventDefault();

        await this._openUrl(event.currentTarget.href);
    }

    async _openUrl(url) {
        // A pane's own page has no list and no workspace drawn around its
        // pane, so a message asked for there — the address book's "Reference
        // emails" — is the conversation's page, visited. Back returns to the
        // contact.
        if (this._onPanePage()) {
            Turbo.visit(url);

            return;
        }

        // Remember where to go back to, if we don't already know.
        if (!this._listUrl) {
            this._listUrl = window.location.href;
        }

        await this._loadMessage(url);

        history.pushState({ mailPaneOpen: true }, "", url);
    }

    /**
     * Whether this is a pane's own page — /contacts or /tasks — which draws
     * that pane at full width with no list behind it (#755; see the page
     * shells).
     */
    _onPanePage() {
        return null !== document.querySelector("[data-layout-page]");
    }

    close(event) {
        if (event) {
            event.preventDefault();
        }

        // The URL moves back to the list BEFORE the list is shown, because
        // showing it may have to fetch it and _refreshList asks for wherever the
        // page currently is. The other way round it would fetch the thread's own
        // URL — whose list frame is deliberately empty — and fill the list with
        // the emptiness this is meant to cure.
        if (this._listUrl) {
            history.pushState({ mailPaneOpen: false }, "", this._listUrl);
            this._showList({ revalidate: true });

            return;
        }

        // No remembered list URL: the thread was loaded directly, so there is a
        // real previous entry and the browser renders it. popstate follows and
        // shows the list once the URL is the list's.
        history.back();
    }

    /**
     * Run a write that takes the open conversation out of the list, then show
     * what the reader chose to see next (#856): the list, or the row that stood
     * below or above the one that left. Called through leave_open_conversation.js.
     *
     * The row is chosen BEFORE the write. The write answers with a Turbo Stream
     * that removes the leaving row, and afterwards there is no row left to
     * stand beside. A write that failed changes nothing: the conversation it
     * was about is still in the list, so it stays open.
     *
     * One at a time for the conversation on screen. While the answer is slow it
     * is still there to press again, and a second press would send the write
     * twice and open the next conversation twice.
     *
     * @param {() => Promise<boolean>} write  answers false when it failed
     * @param {?string} advance  "next" or "previous" to go that way whatever
     *                           the reader chose for the buttons — the keymap's
     *                           "Archive and open next/previous" (#1146); null
     *                           for the choice
     */
    async leaveAfter(write, advance = null) {
        // What the pane shows: opening a conversation replaces this element.
        const leaving = this.readingTarget.firstElementChild;

        if (null !== leaving && this._leaving === leaving) {
            return;
        }

        this._leaving = leaving;

        try {
            const next = this._adjacentUrl(advance ?? this.advanceValue);

            if (false === await write()) {
                return;
            }

            if (null === next) {
                this.close();

                return;
            }

            await this._openUrl(next);
        } finally {
            if (this._leaving === leaving) {
                this._leaving = null;
            }
        }
    }

    /**
     * The address of the conversation to open after the open one leaves, or
     * null for "show the list".
     *
     * Null as well when there is nothing to stand beside: no row is marked open
     * (the conversation was opened by its own address, or from a folder the
     * list no longer shows), or the row was the last one in that direction.
     * Going back to the list there is the honest answer, rather than opening
     * some other row the reader never saw next to this one.
     *
     * Only rows that open in this pane. A draft's row opens the composer
     * instead and has no such link, so it is stepped over, as are rows already
     * on their way out of the list (#335).
     */
    _adjacentUrl(direction) {
        const step = { next: 1, previous: -1 }[direction];

        if (undefined === step || !this._selectedPath) {
            return null;
        }

        const links = [...this.listTarget.querySelectorAll(
            `${ROW}:not([hidden]) > a[data-action~="click->mail--mail-pane#open"]`,
        )];
        const at = links.findIndex((link) => new URL(link.href).pathname === this._selectedPath);

        if (-1 === at) {
            return null;
        }

        return links[at + step]?.href ?? null;
    }

    async _handlePopState(event) {
        const state = event.state;

        // Back to the full contacts page a message was opened from. That entry
        // is Turbo's, and Turbo restores the page; a list fetched here for its
        // address would be a contacts page, not a list.
        if (false === window.location.pathname.startsWith("/mail")) {
            return;
        }

        if (state && state.mailPaneOpen) {
            await this._loadMessage(window.location.href);
        } else {
            // The browser's own Back out of a thread, which uncovers the same
            // snapshot the in-app arrow does.
            this._showList({ revalidate: true });
        }
    }

    async _loadMessage(url) {
        let response;

        try {
            response = await fetch(url, {
                headers: { "X-Requested-With": "fetch" },
            });
        } catch {
            // No answer at all, so the real navigation below would only swap
            // the page for the browser's offline screen. Say it here instead.
            requestFailed(null);
            return;
        }

        if (!response.ok) {
            window.location.href = url; // fall back to a real navigation on failure
            return;
        }

        const html = await response.text();
        this.readingTarget.innerHTML = html;
        this._showReading();
        this._markSelected(new URL(url, window.location.href).pathname);
    }

    _showReading() {
        this.listTarget.classList.add("hidden");
        this.readingTarget.classList.remove("hidden");

        // Told to the layout as well as to the two panes' own classes: beside
        // the list neither pane is hidden, and the placeholder has to know a
        // message is open to give way to it. See app.css.
        this._setOpen(true);
    }

    /**
     * Whether the message has a pane of its own beside the list at this moment
     * (#755). layout--workspace marks the workspace so whenever it puts the
     * message's element in the Message pane — which it does only with that
     * pane in the workspace, the list not at full width, and the window lg or
     * wider. Asked of the mark rather than worked out again here, so the two
     * cannot disagree.
     */
    _besideList() {
        return null !== document.querySelector("[data-message-beside]");
    }

    /**
     * A message opened by its own address has no list to sit beside.
     *
     * The thread route renders an empty list frame on purpose (see
     * _listNeedsRendering), which is right while the message has the whole row
     * and wrong the moment the row has room for both: the column beside it
     * would stay empty until the next poll. So when the reading pane is beside
     * the list and there is no list, one is fetched — the Inbox, because the
     * route does not know which folder the message was opened from, and
     * "the Inbox, with this conversation highlighted if it is on the page" is a
     * better answer than a blank.
     *
     * Also the answer to "close", from then on: with no list URL of its own
     * the back arrow would walk history back out of plMail, which is not what
     * dismissing a message beside the list means.
     *
     * Called on connect and whenever the layout changes, because a window
     * widened after the page loaded is the same situation arriving late.
     */
    _fillBesideList() {
        // Nothing is beside anything on a pane's own page.
        if (this._onPanePage() || false === this._besideList() || false === this._listNeedsRendering() || "" === this.inboxUrlValue) {
            return;
        }

        this._listUrl = this._listUrl ?? this.inboxUrlValue;

        this._refreshList({ immediate: true, url: this.inboxUrlValue });
    }

    /**
     * Mark which row is open, so the list can say which message the pane beside
     * it is showing.
     *
     * Found by the row's own link rather than by an id parsed out of the URL:
     * the thread route and the message route number different things, and the
     * row already carries the address it opens.
     *
     * Remembered as a PATH, not as a node, because the rows are morphed on every
     * refresh and a remembered node may have been replaced; _refreshList applies
     * it again afterwards. `null` clears.
     *
     * @param {string|null} path  the pathname of the open message
     */
    _markSelected(path) {
        this._selectedPath = path;

        this.listTarget.querySelectorAll("li[data-selected]").forEach((row) => {
            delete row.dataset.selected;
            row.removeAttribute("aria-current");
        });

        if (null === path) {
            return;
        }

        const link = [...this.listTarget.querySelectorAll(`${ROW} > a[data-action~="click->mail--mail-pane#open"]`)]
            .find((candidate) => new URL(candidate.href).pathname === path);

        const row = link?.closest("li");

        if (undefined === row || null === row) {
            return;
        }

        row.dataset.selected = "true";
        row.setAttribute("aria-current", "true");
    }

    /**
     * Tells the layout a message is open, so the placeholder beside the list
     * stands down — or, in a pane the conversation opens over (#997), the
     * pane's own content does. The event is for layout--workspace, which
     * opens that pane first if this device has it hidden or minimised.
     */
    _setOpen(open) {
        this.readingTarget.parentElement.toggleAttribute("data-reading-open", open);

        if (open) {
            this.element.dispatchEvent(new CustomEvent("mail-pane:opened", { bubbles: true }));
        }
    }

    /**
     * Reveal the list — and make sure there is one to reveal.
     *
     * A thread page renders the list frame empty on purpose
     * (templates/mail/thread.html.twig leaves `message_list` and `inbox_tabs`
     * blank, and the toolbar falls back to a total of zero), because the thread
     * route has no list to render. Going back from a thread therefore used to
     * uncover that empty frame — no rows, no tabs, no pagination — and it
     * stayed that way until the next poll happened to fetch a URL that had a
     * list in it.
     *
     * So the emptiness is asked about rather than assumed: the server marks the
     * frame with whether it actually rendered a list, and an unrendered one is
     * filled before it is shown.
     *
     * The other half of the same question is whether what IS there is still
     * true. Opening a conversation leaves the list in the DOM untouched, so
     * coming back uncovered the snapshot taken at the moment it was covered —
     * and the whole point of opening a thread is to change it. Reply to a
     * conversation and go back and the list still showed the message count, the
     * timestamp and the unread state from before the reply, until a reload.
     *
     * A revalidation cannot be allowed to reintroduce the blank pane, so the
     * two cases stay separate: an unrendered frame is filled BEFORE it is
     * shown, a rendered one is shown at once and corrected behind the reveal.
     * The list is therefore immediate and current, rather than one or the other.
     *
     * @param {{revalidate?: boolean}} options  `revalidate` for the paths that
     *        uncover a list which has been sitting behind something — going
     *        back from a thread. Not for a frame that has just been rendered
     *        by the server, which would be a second fetch of what just arrived.
     */
    _showList({ revalidate = false } = {}) {
        if (this._listNeedsRendering()) {
            // Whatever is on screen stays there for the moment it takes, rather
            // than being replaced by a blank pane and then by the list. The
            // fetch is a fragment now, so that moment is short.
            this._refreshList({ immediate: true }).finally(() => this._reveal());

            return;
        }

        this._reveal();

        if (true === revalidate) {
            this._refreshList({ immediate: true });
        }
    }

    _reveal() {
        this.readingTarget.classList.add("hidden");
        this.listTarget.classList.remove("hidden");
        this._setOpen(false);
        this._markSelected(true === this._keepSelected ? this._selectedPath : null);
        this._keepSelected = false;
    }

    /**
     * Whether the frame currently holds a list that was actually rendered.
     *
     * `data-list-rendered` is written by the mailbox layout, so this is the
     * server's own answer rather than a guess from the DOM — an empty folder
     * legitimately has no rows and must not be confused with a frame that was
     * never populated.
     */
    _listNeedsRendering() {
        const frame = document.getElementById(LIST_FRAME_ID);

        return frame !== null && frame.dataset.listRendered !== "1";
    }

    onMailboxSynced(event) {
        const data = event.detail;

        listsMayHaveChanged();

        // The list views are unified across accounts, so a synced mailbox is
        // relevant when its special-use role matches what the view shows.
        // Views that span every mailbox (label, search, starred) use "*".
        if (this._affectsCurrentView(data)) {
            this._refreshList();
        }
    }

    /**
     * An account finished syncing, without saying which mailbox changed.
     *
     * Gmail and Graph publish this instead of mailbox.synced — they have no
     * per-mailbox sync to report — and so does a demo delivery, whose account
     * has no Mailbox rows at all because nothing ever connected to an IMAP
     * server to enumerate them. Nothing listened for it here, so on those
     * accounts new mail moved the sidebar counts and never appeared in the
     * list until the next navigation. On the demo that was starker: the
     * Receive button published, the badge moved, and the list sat unchanged.
     *
     * Treated like the polling fallback rather than like a mailbox event,
     * because it carries the same amount of information: something in this
     * account changed and there is no way to tell whether it was the view on
     * screen. Refreshing whatever is open is the only correct answer, and
     * _refreshList()'s own floor keeps a burst to one request.
     */
    onAccountSynced() {
        listsMayHaveChanged();

        if (false === this.hasListTarget) {
            return;
        }

        this._refreshList();
    }

    /**
     * The user's mail changed, by any route (#807).
     *
     * The sidebar has re-read its badges on this nudge for a while, and the
     * list did not listen at all: it re-read itself only on the sync events,
     * which a sync sends and almost nothing else does. Everything recorded
     * without one moved the badges and left the list as it was — mail the
     * assistant moved to another tab after it had been shown, a message read
     * or archived on the phone or in another tab. The reported case: a tab
     * saying "1" over a list without the mail, until the tab was clicked.
     *
     * Not on every nudge. Opening a message marks it read, which is a change,
     * so listening blindly would fetch the whole list each time a message is
     * opened — the most common thing done in the app. A nudge is followed only
     * when it is newer than both what the list already shows and what this
     * tab's own writes were answered with (ownWriteSequence(), from
     * X-Mail-Changed): those it drew itself.
     *
     * A nudge without a sequence (a send finishing) is about the sidebar's
     * Drafts warning, and the list has nothing to do for it.
     */
    async onMailChanged(event) {
        const sequence = event.detail?.sequence;

        listsMayHaveChanged();

        if ("number" !== typeof sequence || false === this.hasListTarget) {
            return;
        }

        this._heardSequence = Math.max(this._heardSequence, sequence);

        await new Promise((resolve) => setTimeout(resolve, CHANGED_SETTLE_MS));

        if (false === this.element.isConnected) {
            return;
        }

        if (sequence <= Math.max(this._shownSequence, ownWriteSequence())) {
            return;
        }

        this._refreshList();
    }

    /**
     * A bulk job moved a chunk, or finished.
     *
     * THE LIST HAD NO WAY OF FINDING OUT, and for as long as the work happened
     * inside the request nobody could tell. mail/_job_started.stream.html.twig
     * says the answer deliberately changes nothing in the list, because "the
     * list finds out the way it always does, from the writes the job makes" —
     * except that the only thing that re-read the list after a bulk action was
     * the toolbar's own `written` event, which fires when the REQUEST lands.
     * Inline, that was the same instant the work finished. Handed to a worker,
     * it is the instant the work was queued: the refresh ran against a mailbox
     * nothing had happened to yet, and the rows sat there afterwards for ever.
     *
     * COALESCED WHILE IT RUNS, IMMEDIATE WHEN IT ENDS, and the split is not a
     * nicety. JobNotifier publishes on every chunk, so a run over five thousand
     * conversations is fifty of these and the floor in _refreshList() is what
     * keeps that to one fetch. But the floor is MIN_REFRESH_MS = 15s measured
     * from the LAST refresh, and the bulk request itself has just caused one —
     * the toolbar's `written` fires when the response lands, which is now the
     * moment the work is QUEUED. A job that then finishes a second later had
     * its nudge deferred by the remaining fourteen, so the list sat showing
     * mail that was already archived for the rest of that window. It is the
     * same trap refreshNow() was written for, in a new place: the difference
     * that matters is whether anybody is waiting, and after "archive all" they
     * are watching the list to see it happen.
     *
     * Per-chunk nudges keep the floor, because those really are a burst and the
     * rows they move are moving either way.
     */
    onJobChanged(event) {
        if (false === this.hasListTarget) {
            return;
        }

        const state = event?.detail?.state;

        this._refreshList({ immediate: "done" === state || "failed" === state });
    }

    /**
     * Somebody pressed a button and is watching the list for the result.
     *
     * Skips the coalescing window, which is there for the opposite situation: a
     * sync run publishes one event per mailbox per account, so "a sync
     * happened" arrives as a burst and MIN_REFRESH_MS turns eight fetches into
     * one. A person pressing Receive is not a burst — and because the window is
     * measured from the LAST refresh, the press right after a delivery was the
     * one most likely to be inside it. The mail landed instantly the first
     * time and appeared to do nothing for the next thirteen seconds the second,
     * which reads as the button breaking after one use.
     *
     * Deliberately not folded into onAccountSynced(): that one is the server
     * volunteering that something changed, and it should stay coalesced. The
     * difference between the two is whether anybody is waiting.
     */
    refreshNow() {
        if (false === this.hasListTarget) {
            return;
        }

        this._refreshList({ immediate: true });
    }

    _affectsCurrentView(data) {
        if (!this.hasListTarget) {
            return false;
        }

        // The polling fallback carries no mailbox, because it is not reporting
        // one — it fires when the stream is down and the list may be stale for
        // any reason at all, so it has to refresh whatever view is open.
        if (data.poll) {
            return true;
        }

        // Off the FRAME, not off the pane around it. The pane is outside the
        // frame and survives a frame navigation, so a scope read from it is
        // the scope of the folder you were on before the click — see the
        // attribute's own note in _layout/_mailbox.html.twig.
        const scope =
            document.getElementById(LIST_FRAME_ID)?.dataset.syncScope || "*";
        // Unread and All Mail gather mail from every folder, so a sync of any
        // of them can change them — the same answer "*" gives. Without this,
        // new mail put the badge up and left the list beside it as it was.
        if (scope === "*" || scope === "unread" || scope === "all_mail") {
            return true;
        }

        return scope.split(" ").includes(SYNC_SCOPES[data.specialUse] ?? "");
    }

    /**
     * Refresh the list after a sync, and nothing else.
     *
     * Fetched and swapped by hand rather than through Turbo. A page visit
     * replaces the whole document and takes an open dialog, a half-typed form
     * and the compose window with it — which is how connecting a mail account
     * kept destroying the setup wizard it was connected from, since the account
     * triggers the sync that triggers this.
     *
     * `frame.reload()` looked like the scoped answer and is not: this frame is
     * server-rendered with no `src`, so Turbo has nothing to re-fetch and falls
     * back to reloading the page — the very thing being avoided, and with
     * `data-turbo-action="advance"` on the frame it navigates too.
     *
     * So: ask for the current URL, take the matching frame out of the response,
     * and swap its contents in. It cannot navigate, because nothing here
     * navigates.
     *
     * The sidebar keeps its own counts up to date from the same Mercure
     * updates, so nothing outside the frame needs this to redraw it.
     *
     * Only the frame comes back now, not the page it lives in. The request
     * carries X-List-Fragment and the mailbox layout answers with the list
     * alone — the same content the DOMParser below was extracting from 80 KB of
     * document and discarding the rest of.
     *
     * @param {{immediate?: boolean, url?: string|null}} options  `immediate`
     *        skips the rate limit, for a refresh a person is waiting on rather
     *        than one a sync asked for — going back to an unrendered list,
     *        specifically. `url` names the list to fetch when the page's own
     *        address has none: a message opened by its address, with the
     *        reading pane beside where a list belongs.
     */
    async _refreshList({ immediate = false, url = null } = {}) {
        const frame = document.getElementById(LIST_FRAME_ID);

        if (frame === null) {
            console.warn("[mail-pane] no list frame to refresh");

            return;
        }

        // A pane's own page: no list on screen, and its address would answer
        // with that page.
        if (this._onPanePage()) {
            return;
        }

        // Nobody is looking. Remembered, not dropped: the visibilitychange
        // handler takes it the moment the tab is looked at again.
        if (document.hidden && !immediate) {
            this._refreshPending = true;

            return;
        }

        // The user is writing to this list right now. Held rather than dropped,
        // and taken by release() once the last write lands — see hold().
        if (this._holds > 0) {
            this._refreshPending = true;

            return;
        }

        // One at a time: a burst of sync events would otherwise have several
        // responses racing to write the same element.
        //
        // But queued, not dropped. The fetch in flight was asked for BEFORE
        // whatever this request is about, and may well come back without it:
        // a bulk job's per-chunk nudge starts a refresh, the job finishes while
        // that fetch is out, and the job's "done" — the one event that is
        // certain to describe the finished list — arrived here and was thrown
        // away. The list then went on showing the archived conversations until
        // something unrelated happened to refresh it. One follow-up is taken
        // when the current fetch lands, carrying the most urgent of whatever
        // asked in the meantime.
        if (this._refreshing === true) {
            this._refreshAgain = {
                immediate: immediate || (this._refreshAgain?.immediate ?? false),
                url: url ?? this._refreshAgain?.url ?? null,
            };

            return;
        }

        // A sync run publishes one event per mailbox per account, so "a sync
        // happened" arrives as a burst. Take the first and coalesce the rest
        // into one trailing refresh, instead of serialising the whole burst.
        const waited = Date.now() - this._lastRefreshAt;

        if (!immediate && waited < MIN_REFRESH_MS) {
            if (this._refreshTimer === null) {
                this._refreshTimer = setTimeout(() => {
                    this._refreshTimer = null;
                    this._refreshList();
                }, MIN_REFRESH_MS - waited);
            }

            return;
        }

        this._refreshing = true;
        this._refreshPending = false;
        this._lastRefreshAt = Date.now();

        // Every change heard so far was committed before this request leaves,
        // so the list it brings back includes them. See onMailChanged().
        const covers = this._heardSequence;

        // hold() keeps a refresh from STARTING during a write; this is for one
        // that had already started (#986). Its answer was rendered before the
        // write, so it still has the row the write removed, and swapping it in
        // put deleted rows back for a moment. Delete five quickly and two came
        // back. Such an answer is dropped: the write's own release() asks for
        // a fresh one, queued behind this fetch as _refreshAgain.
        const writesBefore = this._writesStarted;

        try {
            // Beside a message the page's own address is the MESSAGE's, whose
            // list frame is empty by design, so a refresh of it would be
            // dropped below and the list would stop following the mailbox for
            // as long as anything was open. The list's own address is what to
            // ask for then — the one `close` would return to.
            const target = this._listAddress(url);

            const response = await fetch(target, {
                headers: {
                    [FRAGMENT_HEADER]: LIST_FRAME_ID,
                    Accept: "text/html",
                },
                credentials: "same-origin",
            });

            // Signed out meanwhile, in another window: a list out of memory
            // must not stay on screen.
            if (true === this._showsCopy && true === response.redirected && "/login" === new URL(response.url).pathname) {
                window.location.assign(response.url);

                return;
            }

            if (response.ok === false) {
                return;
            }

            const fresh = new DOMParser()
                .parseFromString(await response.text(), "text/html")
                .getElementById(LIST_FRAME_ID);

            if (fresh === null) {
                console.warn("[mail-pane] no list frame in the response");

                return;
            }

            // A refresh asks for whatever URL the page is on, and while a
            // conversation is open that URL is the thread's — whose list frame
            // is deliberately empty. Copying that over a real list is what
            // emptied it, and the emptiness was only noticed later, on the way
            // back. A response that says it holds no list has nothing to swap
            // in, so it is not swapped in.
            if ("1" !== (fresh.dataset.listRendered ?? "1")) {
                return;
            }

            if (writesBefore !== this._writesStarted) {
                return;
            }

            // Another list was opened meanwhile, and these are not its rows.
            // Opening one asks for no refresh by itself; whatever else asked
            // since is queued behind this one.
            if (target !== this._listAddress(url)) {
                return;
            }

            this._swapRegions(frame, fresh);
            this._showsCopy = false;
            this._shownSequence = Math.max(this._shownSequence, covers);

            // The morph keeps the attributes this controller owns, but a list
            // that was replaced whole — or filled for the first time, beside a
            // message opened by its address — has none to keep.
            this._markSelected(this._selectedPath);

            // Carried over with the content: the response says whether it
            // actually rendered a list, and _listNeedsRendering() reads it back
            // off the live frame on the next Back.
            this._copyListContext(frame, fresh);
        } catch (error) {
            // A failed refresh is not worth surfacing: the next sync event, or
            // the next navigation, redraws it anyway.
            console.warn("[mail-pane] list refresh failed", error);
        } finally {
            this._refreshing = false;

            const again = this._refreshAgain ?? null;

            this._refreshAgain = null;

            if (again !== null) {
                this._refreshList(again);
            }
        }
    }

    /** The address of the list on screen, which beside an open message is not the page's. */
    _listAddress(url = null) {
        return url ?? (this._besideList() && this._listUrl ? this._listUrl : window.location.href);
    }

    /**
     * What the frame element says about the list it holds, taken from the
     * list that has just arrived: whether it rendered one (read back by
     * _listNeedsRendering() on the next Back), what a sync refreshes it for,
     * and the value that narrows its scope (list_view.js).
     *
     * @param {Element} frame  the live frame
     * @param {Element} fresh  the frame as the server has just rendered it
     */
    _copyListContext(frame, fresh) {
        frame.dataset.listRendered = fresh.dataset.listRendered ?? "1";
        frame.dataset.syncScope = fresh.dataset.syncScope ?? "*";
        frame.dataset.listScopeValue = fresh.dataset.listScopeValue ?? "";
        // Which unified inbox is open (#265), read by the sidebar's counts
        // request so the tab marks it patches are this inbox's.
        frame.dataset.unifiedInbox = fresh.dataset.unifiedInbox ?? "";
    }

    /**
     * Bring the frame up to date without rebuilding the parts being used.
     *
     * See REFRESHABLE_REGIONS for which parts those are and why the toolbar is
     * not one of them.
     *
     * @param {Element} frame  the live frame
     * @param {Element} fresh  the same frame as the server has just rendered it
     */
    _swapRegions(frame, fresh) {
        const regions = REFRESHABLE_REGIONS.map((name) => [
            name,
            frame.querySelector(`[data-list-region="${name}"]`),
            fresh.querySelector(`[data-list-region="${name}"]`),
        ]);

        // Something without the regions in it — a template that has not been
        // marked up, or a response from an older deploy mid-rollout. Replaced
        // whole, the way this always did: a stale list is a worse answer than a
        // rebuilt toolbar.
        if (regions.some(([, live, incoming]) => live === null || incoming === null)) {
            frame.innerHTML = fresh.innerHTML;

            return;
        }

        const selected = this._selectedRowIds(frame);

        regions.forEach(([name, live, incoming]) => {
            if (MORPHED_REGION === name) {
                this._morphRows(live, incoming);

                return;
            }

            // Morphed rather than assigned, so the tab strip and the pager
            // change only where they differ. Assignment rebuilt them whole and
            // made both blink on every refresh.
            Idiomorph.morph(live, incoming.innerHTML, { morphStyle: "innerHTML" });
        });

        this._restoreSelection(frame, selected);
    }

    /**
     * Bring the rows up to date by difference rather than by replacement.
     *
     * See MORPHED_REGION for why this region and no other.
     *
     * What comes out of it, for free, is the vocabulary the animation layer
     * wanted and could not have: a row that is genuinely new is a genuinely new
     * node, so motion.js's observer sees it and plays its entrance without any
     * id bookkeeping being consulted; a row that survived is the same node it
     * was, so it plays nothing; and a row that fell off the end is a removal we
     * can hold onto long enough to animate.
     *
     * The selection is still read before and restored after. Morphing preserves
     * the checkbox NODE but not its checked state — Idiomorph syncs `checked`
     * from the incoming input like any other attribute, and the incoming input
     * is the server's, which knows nothing about what is ticked.
     */
    _morphRows(live, incoming) {
        // Brackets the morph: the measuring has to happen while the old list is
        // still standing, and the playing after the new one has been laid out.
        // See motion.js#makeRoom — a list that is replaced rather than inserted
        // into has no other moment at which a gap could be shown opening.
        const room = makeRoom(live);

        // `incoming.innerHTML`, not `incoming`. The second argument is the new
        // CONTENT, and an element handed over whole is content — so passing the
        // fresh <ul> asks for a list containing a list, and gets one: a
        // duplicate <ul data-list-region="rows"> nested inside the live one,
        // one level deeper on every refresh. It hid well, because the rows
        // still morphed correctly and kept their identity; they simply lived
        // one level further down than anything looking for them expected.
        Idiomorph.morph(live, incoming.innerHTML, {
            morphStyle: "innerHTML",
            callbacks: {
                beforeAttributeUpdated: (name) => false === CLIENT_OWNED.has(name),
                beforeNodeMorphed: (node) => this._mayMorph(node),
                beforeNodeRemoved: (node) => this._rowLeaving(node, room),
                afterNodeAdded: (node) => this._rowArrived(node),
            },
        });

        room.play();
    }

    /**
     * A row the morph actually inserted — new mail, or the first sight of a
     * thread that has moved onto this page.
     *
     * Marked, and only marked. What the mark buys is the pause between the gap
     * finishing opening and the row falling into it, which lives in motion.css
     * as an animation-delay. It has to be an attribute rather than a call
     * because the entrance has not started yet: motion.js gives this row its
     * `data-enter` on the next microtask, and a delay applied after that would
     * be applied to an animation already running.
     *
     * Whole rows only — see ROW.
     */
    _rowArrived(node) {
        if (true === node.matches?.(ROW)) {
            node.dataset.enterDelay = "";
        }
    }

    /**
     * Whether this node and everything inside it may be brought up to date.
     *
     * Two things say no: a dropdown that is open (see MENU), and a row the client
     * is holding under a finger or open (see SWIPED). Both are skipped whole.
     */
    _mayMorph(node) {
        if (true === node.matches?.(SWIPED) || true === node.matches?.(MENU_OPEN)) {
            return false;
        }

        if (true !== node.matches?.(MENU)) {
            return true;
        }

        return node.hidden;
    }

    /**
     * A row the refresh dropped: the fifty-first after new mail arrived, or one
     * that no longer matches the open folder.
     *
     * Returning false keeps the node, which makes this controller responsible
     * for removing it — so it hands it to motion.js, which fades it and then
     * takes it out. At the `none` tier and under reduced motion that fade has
     * zero duration and the node goes immediately, which is exactly what this
     * did before there was an animation at all.
     *
     * The marker is what stops a second refresh, arriving while the first
     * fade is still running, from starting the same departure twice.
     */
    _rowLeaving(node, room) {
        // Whole rows only — see ROW. Holding back a fragment of an edit would
        // leave the shrapnel of it on screen for as long as the fade lasts.
        if (true !== node.matches?.(ROW)) {
            return true;
        }

        // Nothing to animate, so nothing to take responsibility for: let the
        // morph remove it itself. Calling leave() here would finish inside this
        // callback and delete the node the morph is standing on.
        if (motionIsOff()) {
            return true;
        }

        // A second refresh landing while the first fade is still running finds
        // the same row still in the list. It is already on its way out.
        if (undefined !== node.dataset.leaving) {
            return false;
        }

        // Pinned where it was standing before it is taken out of flow, so
        // the rows below can close over it while it fades rather than waiting
        // for it to go. This reads the id, so it goes before the id is dropped.
        room.holding(node);

        // The id goes second, and it matters. A row held back for its fade is
        // still a child of the list, so the NEXT morph can match it by id — and
        // a thread that left the page and came straight back (a reply landing
        // in it moments later) would be morphed into a node that is mid-exit:
        // fading, inert, and about to delete itself. Anonymous, it can only be
        // discarded, and the returning thread arrives as the new row it is.
        node.removeAttribute("id");
        leave(node);

        return false;
    }

    /**
     * Which threads are ticked, by id.
     *
     * Read before the rows are replaced and applied after, so a refresh that
     * arrives between selecting rows and acting on them does not quietly empty
     * the selection — which is the difference between a bulk action that does
     * nothing and one that says it did nothing.
     *
     * The ids come off the checkbox `value` (see _thread_row.html.twig), so a
     * thread that the refresh removed from the list simply has no checkbox to
     * put the tick back on, and drops out of the selection by itself.
     *
     * A bulk action clearing the selection when it finishes is a separate and
     * deliberate thing, done by the toolbar that ran it — see
     * mail--list-toolbar#_bulkPostInner. This is only about a refresh, which is
     * not the user's action and has no business changing what they have picked.
     */
    _selectedRowIds(frame) {
        return new Set(
            Array.from(frame.querySelectorAll(ROW_SELECT))
                .filter((checkbox) => checkbox.checked)
                .map((checkbox) => checkbox.value),
        );
    }

    _restoreSelection(frame, selected) {
        // A whole-list selection ticks every row, including one the refresh
        // brought in: it is in the list, so it is in the selection, and an
        // unticked row would tell the toolbar the reader had taken it out.
        const whole = wholeView();

        frame.querySelectorAll(ROW_SELECT).forEach((checkbox) => {
            checkbox.checked = whole || selected.has(checkbox.value);
        });

        // Unconditionally, even for an empty selection: the toolbar's master
        // checkbox and its "n selected" count are derived from how many rows
        // there are as well as how many are ticked, and a refresh can change
        // the first without changing the second. The same event a row change
        // sends — see mail--message-row#toggleSelect.
        document
            .querySelector(TOOLBAR)
            ?.dispatchEvent(
                new CustomEvent("mail--list-toolbar:row-changed", { bubbles: false }),
            );
    }
}

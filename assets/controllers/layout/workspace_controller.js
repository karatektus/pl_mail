import { Controller } from "@hotwired/stimulus";
import { chordAction } from "../../chords.js";
import * as Turbo from "@hotwired/turbo";
import { mailWasAskedFor, registerPane } from "../../panes.js";
import { showToast } from "../../toast.js";
import { askConfirm } from "../../confirm.js";

/**
 * The user's workspaces (#755): which panes are on screen, how they are split,
 * and everything that changes that — the pane menu, the dividers, the keyboard,
 * the workspace tabs, the Layout menu and edit mode.
 *
 * Mounted on the mailbox shell (_layout/_mailbox.html.twig), above the topbar,
 * because the workspace tabs and the Layout button are in the topbar and a
 * Stimulus action only reaches a controller on an ancestor.
 *
 * ── The document and the DOM ─────────────────────────────────────────────
 *
 * `document` is the whole of what the server stores (Workspaces::toArray()):
 * a list of workspaces, each a tree of splits with one pane per leaf, and the
 * index of the active one. Every change edits that object, redraws the tree,
 * and posts the object whole (LayoutController). Posting it whole means a lost
 * write is mended by the next one.
 *
 * The server rendered every pane once — the ones in the workspace into the
 * tree, the rest into the park. #render() never re-renders a pane: it builds a
 * fresh set of splits and cells and MOVES the existing <section
 * data-layout-pane> elements into them. A pane's frame, its scroll position and
 * the contact open in it all survive a split or a move that way.
 * _layout/_workspace.html.twig is the server's copy of #build(); the two make
 * the same markup.
 *
 * ── Sizes belong to the device ───────────────────────────────────────────
 *
 * The user asked for exactly this: workspaces follow the account, divider
 * positions stay with the screen they were dragged on. A drag writes the
 * device's cookie (DeviceLayout reads it, so the first paint is already right)
 * and posts nothing. The workspace's own proportions — what a new device starts
 * from — change only when a workspace is made from a shape or saved in edit
 * mode, which is where somebody is deliberately arranging it.
 *
 * Full width is the device's too, for the same reason: what has the whole
 * screen on a laptop is not what has it on a monitor.
 *
 * ── Open, minimised, hidden ──────────────────────────────────────────────
 *
 * So is what each pane is right now (PaneState, `data-pane-state`): open,
 * minimised to its bar, or hidden, its cell folded away like an empty
 * Happening soon. A pane marked `demand` in the layout — shown on demand —
 * is hidden until something asks for it: its button in the top bar, a
 * sidebar row, or anything that opens a pane by name. The device keeps only
 * what differs from that default, in the cookie's `p` (#state).
 *
 * ── A pane a conversation opens over (#997) ──────────────────────────────
 *
 * A workspace without a Message pane may name a calendar, the address book or
 * the tasks (`messageIn`, a pane key; Workspace::$messageIn): a conversation
 * then opens over that pane instead of over the list, and the pane comes back
 * when it is closed. Its bar stands above the conversation unless the
 * workspace's `messageBar` is false. The two never meet a Message pane: one
 * added drops the host (#settleMessageIn), and choosing a host takes the
 * Message pane out (#setMessageIn).
 *
 * ── Below lg ─────────────────────────────────────────────────────────────
 *
 * The tree is still the same tree; the stylesheet flattens it, and one pane at
 * a time is shown, chosen by the tab strip (`data-tab-current`). The message is
 * not a tab: it opens in place of the list there, as it always did on a phone,
 * so its element moves into the list's card (#placeReading).
 *
 * Values:
 *   document  — the stored workspaces (Workspaces::toArray())
 *   saveUrl   — POST app_layout_workspaces
 *   token     — CSRF token `layout_workspaces`, sent as X-CSRF-Token
 *   inboxUrl  — where leaving a pane page goes
 *   cookie    — the device cookie's name (DeviceLayout::COOKIE)
 *   page      — on /contacts and /tasks, the pane the page is; "" elsewhere
 *   strings   — translated toasts and pane names
 *
 * Targets:
 *   root, body, park         — the workspace, its tree, the parked panes
 *   paneTabs, workspaceTabs  — the tab strip below lg, the topbar's tabs
 *   editBar, tray, nameInput, deleteButton, drop — edit mode
 *   paneToggles              — the top bar's buttons for panes on demand
 *   menuTemplate, layoutTemplate, slotTemplate, overlayTemplate,
 *   iconTemplate             — markup the script copies (_workspace_edit)
 *
 * Routes used:
 *   POST app_layout_workspaces
 */
export default class extends Controller {
    static targets = [
        "root", "body", "park", "paneTabs", "workspaceTabs",
        "editBar", "tray", "nameInput", "deleteButton", "drop", "paneToggles",
        "menuTemplate", "layoutTemplate", "slotTemplate", "overlayTemplate", "iconTemplate", "calendarTemplate",
    ];

    /** How many calendars a workspace may show (Workspace::MAX_CALENDARS). */
    static MAX_CALENDARS = 4;

    /**
     * The panes whose place in their own pages each workspace keeps for
     * itself (#paneState): which task list, which contact or group. Each is
     * one pane in the page, shared by every workspace that shows it, so what
     * one workspace left it on is put back when that workspace is.
     */
    static STATE_KINDS = ["contacts", "tasks"];

    /** Where #paneState is kept on this device. */
    static STATE_STORE = "plmail.paneState";

    static values = {
        document: Object,
        saveUrl: String,
        token: String,
        inboxUrl: String,
        cookie: String,
        page: String,
        strings: Object,
        newsUrl: String,
        news: Object,
        newsNext: Number,
        sidebarUrl: String,
        redrawUrl: String,
        groups: Object,
    };

    /** How long a redraw fetched ahead (a tab hovered) is kept for its click. */
    static REDRAW_KEPT = 15000;

    /** The narrowest a workspace tab may get before the strip folds (#783). */
    static TAB_MIN = 72;

    /** The search field's smallest width, which the strip does not take. */
    static SEARCH_MIN = 120;

    /** The events that can change the other workspaces' "new" counts (#783). */
    static NEWS_EVENTS = ["core--mercure:mail-changed", "core--mercure:calendar-sync-finished"];

    /** How long a burst of nudges is gathered into one ask. */
    static NEWS_SETTLE = 1500;

    /** The width of a divider, which a split has to leave room for. Matches app.css. */
    static DIVIDER = 8;

    /** How far an arrow key moves a divider, as a share of the two cells it divides. */
    static NUDGE = 0.02;

    /** Matches the stylesheet's lg: below it the panes are tabs. */
    static NARROW = "(max-width: 1023px)";

    /** The panes a conversation may open over (#997, Workspace::MESSAGE_HOSTS). */
    static MESSAGE_HOSTS = ["calendar", "contacts", "tasks"];

    /**
     * The panes drawn without their header unless the layout asks for it
     * back with `header` on the node (#1176, PaneKind::dropsHeader()).
     */
    static HEADERLESS = ["insights"];

    /** How long a touch is held, in ms, before it shows a headerless pane's controls (#press). */
    static LONG_PRESS = 500;

    /** How far, in CSS pixels, a finger may drift and still be pressing rather than scrolling. */
    static PRESS_SLOP = 10;

    /** How long after the finger lifts, in ms, a long press's own click is still waited for. */
    static PRESS_FOLLOW = 400;

    /** The order a split or the tray offers new panes in, when it has to pick. */
    static OFFER = ["message", "calendar", "contacts", "tasks", "list", "insights"];

    /**
     * The Layout menu's shapes: how many slots each has and how to build its
     * tree from the panes chosen for them. The names and the button for each
     * are in the template.
     */
    static SHAPES = {
        one: { slots: 1, build: (p) => p[0] },
        side: { slots: 2, build: (p) => split("row", p, [0.4, 0.6]) },
        three: { slots: 3, build: (p) => split("row", p, [0.28, 0.44, 0.28]) },
        rows: { slots: 2, build: (p) => split("col", p, [0.5, 0.5]) },
        list_stack: { slots: 3, build: (p) => split("row", [p[0], split("col", [p[1], p[2]])], [0.36, 0.64]) },
        top_two: { slots: 3, build: (p) => split("col", [p[0], split("row", [p[1], p[2]], [0.4, 0.6])], [0.46, 0.54]) },
        list_stack_side: { slots: 4, build: (p) => split("row", [p[0], split("col", [p[1], p[2]]), p[3]], [0.27, 0.46, 0.27]) },
        four: { slots: 4, build: (p) => split("col", [split("row", [p[0], p[1]]), split("row", [p[2], p[3]])]) },
    };

    connect() {
        this.editing = null;
        this.dragging = null;
        this.popover = null;
        this.popoverAnchor = null;
        this.shapePick = null;
        this.doc = structuredClone(this.documentValue);
        this.news = this.newsValue ?? {};
        this.device = this.#readCookie();


        // A search result in an account this workspace does not show opens in
        // the workspace that does (#783, mail--search).
        this._onOpenMail = (event) => this.#openMailFor(event);
        window.addEventListener("layout:open-mail", this._onOpenMail);

        // The other workspaces' "new" counts (WorkspaceNews), asked for only
        // when something can have changed them: a Mercure nudge that mail or
        // a calendar changed, the page coming back into view, and the moment
        // the server named for the next event or task to come within the
        // hour. Each ask also tells the server this workspace is being looked
        // at, which keeps its own count at zero.
        if ("" === this.pageValue && this.hasNewsUrlValue && "" !== this.newsUrlValue) {
            this._onNudge = () => {
                // What was fetched ahead for a tab is out of date now.
                this._redraws?.clear();
                clearTimeout(this._newsSettle);
                this._newsSettle = window.setTimeout(() => this.#pollNews(), this.constructor.NEWS_SETTLE);
            };
            this._onVisible = () => {
                if (false === document.hidden) {
                    this.#pollNews();
                }
            };
            this.constructor.NEWS_EVENTS.forEach((name) => document.addEventListener(name, this._onNudge));
            document.addEventListener("visibilitychange", this._onVisible);
            this.#scheduleNews(this.newsNextValue);
        }
        // The tab strip folds when its tabs would get too narrow (#783).
        if (this.hasWorkspaceTabsTarget && this.workspaceTabsTarget.parentElement) {
            this._fit = new ResizeObserver(() => this.#fitTabs());
            this._fit.observe(this.workspaceTabsTarget.parentElement);
            this._closeMore = (event) => {
                if (false === this.workspaceTabsTarget.contains(event.target)) {
                    this.workspaceTabsTarget.querySelector("[data-workspace-more-list]")?.setAttribute("hidden", "");
                }
            };
            document.addEventListener("click", this._closeMore);
        }

        this.slots = new Map();
        this.element.querySelectorAll("[data-layout-pane]").forEach((slot) => this.slots.set(slot.dataset.layoutPane, slot));

        this.narrow = window.matchMedia(this.constructor.NARROW);
        this._onNarrow = () => this.#arrange();
        this.narrow.addEventListener("change", this._onNarrow);

        // A conversation opened (mail--mail-pane, on <body>, so heard on the
        // document): a pane it opens over that this device has hidden or
        // minimised is opened, or the conversation would open out of sight.
        this._onMessageOpened = () => {
            const host = this.#hostOnScreen();

            if (null !== host && "open" !== this.#state(host)) {
                this.#setState(host, "open");
            }
        };
        document.addEventListener("mail-pane:opened", this._onMessageOpened);

        // A pane whose content decides whether it is shown (Happening soon,
        // insight--pane) has changed its mind: its tab comes or goes below lg.
        this._onPaneContent = () => this.#arrange();
        this.element.addEventListener("layout:pane-content", this._onPaneContent);

        this.maxKind = this.rootTarget.dataset.layoutMax ?? null;
        this.focusKind = this.#kinds()[0] ?? "list";
        this.tabKind = this.pageValue || (this.#kinds().includes("list") ? "list" : this.focusKind);

        // What the user is working in is the pane the keyboard acts on.
        this._onFocus = (event) => {
            const slot = event.target.closest?.("[data-layout-pane]");

            if (slot && this.rootTarget.contains(slot)) {
                this.focusKind = slot.dataset.layoutPane;
                this.rootTarget.querySelectorAll("[data-layout-focus]").forEach((el) => el.removeAttribute("data-layout-focus"));
            }
        };
        this.rootTarget.addEventListener("pointerdown", this._onFocus, true);
        this.rootTarget.addEventListener("focusin", this._onFocus);

        // And the pane under the mouse, so ⌥↩ and the rest act on what you
        // are pointing at without a click first. Only when the mouse MOVES: a
        // pane the keyboard just moved or split out from under a still mouse
        // stays the one the keys act on — ⌥⇧→ twice moves the same pane twice
        // — until the hand moves again. A browser reports a pointer event when
        // the page changes under a still pointer too, so moving is judged by
        // the coordinates, not by the event.
        this._onHover = (event) => {
            if ("mouse" !== event.pointerType || (event.clientX === this._pointerX && event.clientY === this._pointerY)) {
                return;
            }

            this._pointerX = event.clientX;
            this._pointerY = event.clientY;

            const slot = event.target.closest?.("[data-layout-pane]");

            if (slot && this.rootTarget.contains(slot) && slot.dataset.layoutPane !== this.focusKind) {
                this.focusKind = slot.dataset.layoutPane;
                this.rootTarget.querySelectorAll("[data-layout-focus]").forEach((el) => el.removeAttribute("data-layout-focus"));
            }
        };
        this.rootTarget.addEventListener("pointermove", this._onHover, { passive: true });

        // A pane without its header on a touch screen (#1176): nothing hovers
        // there, so a long press anywhere on it shows its controls (#press).
        this._onPress = (event) => this.#press(event);
        this.rootTarget.addEventListener("pointerdown", this._onPress);

        this._onOutside = (event) => {
            if (this.popover && false === this.popover.contains(event.target) && false === this.popoverAnchor?.contains(event.target)) {
                this.#closePopover();
            }

            // Shown by a long press, until a tap outside the pane. Not by a tap
            // in the menu the controls opened, which is drawn in the top layer
            // and so outside the pane in the DOM as well as on screen.
            this.rootTarget.querySelectorAll("[data-controls-shown]").forEach((slot) => {
                if (false === slot.contains(event.target) && true !== this.popover?.contains(event.target)) {
                    slot.removeAttribute("data-controls-shown");
                }
            });
        };
        document.addEventListener("pointerdown", this._onOutside, true);

        if (false === /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent)) {
            this.#altLabels(this.element);
        }

        // Anything can ask for the calendar, the address book or the tasks by
        // name — "Add to contacts" does, with an open_pane stream (panes.js).
        this._unregister = ["calendar", "contacts", "tasks"].map((kind) => registerPane(kind, {
            available: () => false === this.narrow.matches,
            isOpen: () => this.#kinds().some((key) => kindOf(key) === kind && "hidden" !== this.#state(key)) && (null === this.maxKind || kind === kindOf(this.maxKind)),
            open: ({ src } = {}) => this.#openByName(kind, src),
            close: () => this.#close(kind),
        }));

        // A view picked in a calendar's toolbar, for frameLoaded() to tell
        // from a step to the next month: the key of the calendar it was picked
        // in. A calendar the server drew is shown already; a parked one gets
        // room for its view on its first load.
        this.slots.forEach((slot) => {
            if (slot.querySelector("[data-pane-min-width]")) {
                slot.setAttribute("data-calendar-shown", "");
            }
        });

        this._onViewPick = (event) => {
            // The row of views, or the menu it folds into (#783).
            if (event.target.closest?.("[data-calendar-views] a, [data-calendar-views-fold] a")) {
                this._viewPicked = event.target.closest("[data-layout-pane]")?.dataset.layoutPane ?? null;
            }
        };
        this.element.addEventListener("click", this._onViewPick, true);

        // A change still waiting to be sent goes when the page does, not with
        // it. keepalive (#post) lets the request outlive the document.
        this._onLeave = () => {
            this.#snapshotPaneStates();
            this.#flush();

            // Looked at until now (#783): what arrives after this is news.
            if (this.hasNewsUrlValue && "" !== this.newsUrlValue && "" === this.pageValue) {
                fetch(this.newsUrlValue, { method: "POST", keepalive: true, headers: { "X-CSRF-Token": this.tokenValue, "X-Requested-With": "fetch" } }).catch(() => {});
            }
        };
        window.addEventListener("pagehide", this._onLeave);

        this.#arrange();
        this.#placeThumb(false);

        // The mail was asked for from a page without workspaces — a folder
        // in the sidebar of Settings or the admin panel (panes.js). That page
        // load drew the last workspace; if it has no list, the mail goes where
        // a folder opened in the mailbox would have taken it.
        if (mailWasAskedFor() && "" === this.pageValue) {
            this.#bringListForward();
        }

        // A calendar or task list from a sidebar row that switched workspace,
        // when the switch reloaded the page (#783, openFromSidebar).
        if ("" === this.pageValue) {
            this.#openAfterSwitch();
        }
    }

    disconnect() {
        window.removeEventListener("layout:open-mail", this._onOpenMail);
        clearTimeout(this._newsTimer);
        clearTimeout(this._newsSettle);
        this._fit?.disconnect();
        document.removeEventListener("click", this._closeMore);

        if (this._onNudge) {
            this.constructor.NEWS_EVENTS.forEach((name) => document.removeEventListener(name, this._onNudge));
            document.removeEventListener("visibilitychange", this._onVisible);
        }
        window.removeEventListener("pagehide", this._onLeave);
        this.element.removeEventListener("click", this._onViewPick, true);
        this.narrow.removeEventListener("change", this._onNarrow);
        this.element.removeEventListener("layout:pane-content", this._onPaneContent);
        document.removeEventListener("mail-pane:opened", this._onMessageOpened);
        this.rootTarget.removeEventListener("pointerdown", this._onFocus, true);
        this.rootTarget.removeEventListener("focusin", this._onFocus);
        this.rootTarget.removeEventListener("pointermove", this._onHover);
        this.rootTarget.removeEventListener("pointerdown", this._onPress);
        this._pressEnd?.();
        document.removeEventListener("pointerdown", this._onOutside, true);
        this._unregister.forEach((unregister) => unregister());
        this.#closePopover();
        this.#endDrag();
        this.element.classList.remove("is-resizing-row", "is-resizing-col");

        // Sent, not dropped: a Turbo visit disconnects this mid-pause.
        this.#flush();
    }

    // ── The pane menu ─────────────────────────────────────────────────────

    menu(event) {
        const button = event.currentTarget;
        const slot = button.closest("[data-layout-pane]");

        if (null === slot) {
            return;
        }

        if (this.popover && this.popoverAnchor === button) {
            this.#closePopover();

            return;
        }

        const kind = slot.dataset.layoutPane;
        this.focusKind = kind;
        this.menuKind = kind;

        const menu = this.#openPopover(this.menuTemplateTarget, button);
        const present = this.#kinds();
        const onPage = "" !== this.pageValue;

        // Each pane is in a workspace once — a calendar up to MAX_CALENDARS
        // times — so a split offers only what can still be added. Nothing
        // left: say so rather than show an empty menu.
        menu.querySelectorAll("[data-split-direction]").forEach((group) => {
            const offered = [...group.querySelectorAll("[data-menu-kind]")];
            offered.forEach((item) => { item.hidden = false === this.#canAdd(item.dataset.menuKind); });
            group.querySelector("[data-menu-all-shown]").hidden = offered.some((item) => false === item.hidden);
            group.hidden = onPage;
        });

        menu.querySelectorAll("[data-menu-show]").forEach((item) => {
            const current = item.dataset.menuShow === kindOf(kind);
            item.setAttribute("aria-checked", current ? "true" : "false");
            item.classList.toggle("is-current", current);
        });

        const maxed = this.maxKind === kind;
        menu.querySelector("[data-label-max]").hidden = maxed;
        menu.querySelector("[data-label-restore]").hidden = false === maxed;
        menu.querySelector("[data-menu-move]").hidden = null !== this.maxKind || onPage;
        menu.querySelector("[data-menu-close]").disabled = present.length < 2 && false === this.#isBorrowed(kind);

        // Minimise, Hide and On demand are for a pane of the layout, not one
        // borrowed at full width or the page's own.
        const placed = present.includes(kind) && false === onPage;
        const minimised = "min" === this.#state(kind);
        menu.querySelector("[data-menu-minimise]").hidden = false === placed;
        menu.querySelector("[data-label-minimise]").hidden = minimised;
        menu.querySelector("[data-label-unminimise]").hidden = false === minimised;
        menu.querySelector("[data-menu-hide]").hidden = false === placed;
        const demand = menu.querySelector("[data-menu-demand]");
        demand.hidden = false === placed;
        demand.setAttribute("aria-checked", true === this.#paneNode(kind)?.demand ? "true" : "false");
        demand.classList.toggle("is-current", true === this.#paneNode(kind)?.demand);
        const here = menu.querySelector("[data-menu-message-in]");
        const hosting = this.#workspace().messageIn === kind;
        here.hidden = false === placed || false === this.constructor.MESSAGE_HOSTS.includes(kindOf(kind));
        here.setAttribute("aria-checked", hosting ? "true" : "false");
        here.classList.toggle("is-current", hosting);
        menu.querySelectorAll(".layout-menu-sub:not([data-split-direction]):not([data-menu-move])").forEach((sub) => { sub.hidden = onPage; });
        menu.querySelectorAll("hr").forEach((rule) => { rule.hidden = onPage; });

        button.setAttribute("aria-expanded", "true");

        // The menu itself takes the focus, not its first row: a submenu opens
        // on focus-within, and focusing "Split right" opened its submenu before
        // anybody pointed at it — and kept it open beside the one hovered next.
        // Tab and the arrow keys go on from here (#menuKeys).
        menu.setAttribute("tabindex", "-1");
        menu.focus({ preventScroll: true });
        menu.addEventListener("keydown", (event) => this.#menuKeys(event, menu));
    }

    /**
     * Up and down through the rows on screen, right into a submenu, left out of
     * one — what a menu's arrow keys do everywhere else.
     */
    #menuKeys(event, menu) {
        const rows = [...menu.querySelectorAll(".layout-menu-item")]
            .filter((row) => null !== row.offsetParent && false === row.disabled);
        const at = rows.indexOf(document.activeElement);

        if ("ArrowDown" === event.key || "ArrowUp" === event.key) {
            event.preventDefault();

            const inSub = document.activeElement?.closest(".layout-submenu");
            const scope = rows.filter((row) => row.closest(".layout-submenu") === inSub);
            const here = scope.indexOf(document.activeElement);
            const next = "ArrowDown" === event.key ? here + 1 : here - 1;

            scope[(next + scope.length) % scope.length]?.focus();
        } else if ("ArrowRight" === event.key && at >= 0) {
            const sub = rows[at].closest(".layout-menu-sub");

            if (sub && null === rows[at].closest(".layout-submenu")) {
                event.preventDefault();
                sub.classList.add("is-open");
                sub.querySelector(".layout-submenu .layout-menu-item:not([hidden])")?.focus();
            }
        } else if ("ArrowLeft" === event.key && document.activeElement?.closest(".layout-submenu")) {
            event.preventDefault();

            const sub = document.activeElement.closest(".layout-menu-sub");
            sub.classList.remove("is-open");
            sub.querySelector(":scope > .layout-menu-item")?.focus();
        }
    }

    /** A submenu's row pressed: for touch, where there is no hover to open it. */
    toggleSubmenu(event) {
        const sub = event.currentTarget.closest(".layout-menu-sub");
        this.popover?.querySelectorAll(".layout-menu-sub.is-open").forEach((other) => other !== sub && other.classList.remove("is-open"));
        sub.classList.toggle("is-open");
    }

    splitFromMenu({ params: { direction, kind } }) {
        this.#closePopover();
        this.#split(this.menuKind, direction, this.#newKey(kind));
    }

    showFromMenu({ params: { kind } }) {
        this.#closePopover();
        this.#show(this.menuKind, this.#keyFor(kind, this.menuKind));
    }

    moveFromMenu({ params: { direction } }) {
        this.#closePopover();
        this.#move(this.menuKind, direction);
    }

    toggleMaxFromMenu() {
        this.#closePopover();
        this.#toggleMax(this.menuKind);
    }

    closeFromMenu() {
        this.#closePopover();
        this.#close(this.menuKind);
    }

    minimiseFromMenu() {
        this.#closePopover();
        this.#toggleMinimise(this.menuKind);
    }

    hideFromMenu() {
        this.#closePopover();
        this.#setState(this.menuKind, "hidden");
    }

    demandFromMenu() {
        this.#closePopover();
        this.#setDemand(this.menuKind, true !== this.#paneNode(this.menuKind)?.demand);
    }

    /** "Open conversations here" (#997), on or off for the pane the menu is on. */
    messageInFromMenu() {
        this.#closePopover();
        this.#setMessageIn(this.menuKind, this.#workspace().messageIn !== this.menuKind);
        this.#commit();
    }

    // ── Open, minimised, hidden ───────────────────────────────────────────

    /** A button in the top bar: the pane it names, shown or hidden. */
    togglePane({ params: { key } }) {
        if (null === this.#paneNode(key)) {
            return;
        }

        this.#setState(key, "hidden" === this.#state(key) ? "open" : "hidden");

        if ("hidden" !== this.#state(key)) {
            this.focusKind = key;
            this.#flagFocus(key);
        }
    }

    /**
     * A minimised pane's bar, clicked — or the bar a pane shows above the
     * conversation open over it (#997), which gives the pane its place back.
     */
    unminimise(event) {
        const key = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;

        if (key && "open" === this.#state(key) && this.#covered(key)) {
            this.#uncover(key);
            this.focusKind = key;

            return;
        }

        if (key) {
            this.#setState(key, "open");
            this.focusKind = key;
        }
    }

    /**
     * A sidebar row that shows and hides a pane (#t: "pane"): the first pane
     * of that kind in this workspace, opened when it is hidden or minimised
     * and hidden when it is open. A workspace without one gets it as a
     * calendar row would — switched to, or added at the edge.
     */
    toggleFromSidebar({ params: { kind } }) {
        const key = this.#kinds().find((other) => kindOf(other) === kind);

        if (undefined === key) {
            this.openFromSidebar({ params: { kind, src: this.slots.get(kind)?.dataset.layoutSrc ?? "" } });

            return;
        }

        this.togglePane({ params: { key } });
    }

    /** The card's "On demand" in edit mode: part of the draft, like the rest. */
    demandInEdit(event) {
        const key = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;
        const node = key ? this.#paneNode(key) : null;

        if (null === node || null === this.editing) {
            return;
        }

        if (event.currentTarget.checked && false === this.#othersShown(key, { demand: true })) {
            event.currentTarget.checked = false;
            this.#toast(this.stringsValue.lastShown);

            return;
        }

        this.#markDemand(node, key, event.currentTarget.checked);
        this.#drawToggles();
    }

    /** The card's "Open conversations here" in edit mode (#997): part of the draft. */
    messageInEdit(event) {
        const key = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;

        if (!key || null === this.editing) {
            return;
        }

        this.#setMessageIn(key, event.currentTarget.checked);
        this.#render();
    }

    /**
     * The card's "No header" in edit mode (#1176): part of the draft. Ticked
     * is the kind's default, so it is stored as the header asked back for,
     * and only then — LayoutPane::$header.
     */
    headerInEdit(event) {
        const key = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;
        const node = key ? this.#paneNode(key) : null;

        if (null === node || null === this.editing) {
            return;
        }

        if (event.currentTarget.checked) {
            delete node.header;
        } else {
            node.header = true;
        }

        this.#arrange();
    }

    /** The card's "Keep a bar while a conversation is open" in edit mode (#997). */
    messageBarInEdit(event) {
        if (null === this.editing) {
            return;
        }

        if (event.currentTarget.checked) {
            delete this.#workspace().messageBar;
        } else {
            this.#workspace().messageBar = false;
        }

        this.#arrange();
    }

    /** The ↙ in a pane at full width. */
    restore(event) {
        event?.preventDefault();
        this.#setMax(null);
    }

    // ── Tabs, below lg ────────────────────────────────────────────────────

    tab({ params: { kind } }) {
        this.tabKind = kind;
        this.#arrange();
    }

    // ── Dividers ──────────────────────────────────────────────────────────

    startResize(event) {
        if (0 !== event.button || this.narrow.matches) {
            return;
        }

        event.preventDefault();

        const divider = event.currentTarget;
        const { split, index, before, after, row } = this.#dividerContext(divider);

        if (null === split || undefined === before || undefined === after) {
            return;
        }

        // Beside a minimised pane there is no size to drag (app.css makes the
        // divider inert; this is the keyboard's and a stray pointer's guard).
        if ([before, after].some((cell) => null !== cell.querySelector(':scope > [data-pane-state="min"]'))) {
            return;
        }

        const startBefore = row ? before.getBoundingClientRect().width : before.getBoundingClientRect().height;
        const startAfter = row ? after.getBoundingClientRect().width : after.getBoundingClientRect().height;
        const total = startBefore + startAfter;
        const share = split.sizes[index] + split.sizes[index + 1];
        let [minBefore, minAfter] = [this.#minSize(split.children[index], row), this.#minSize(split.children[index + 1], row)];

        // Both minimums cannot be met — the window is smaller than this
        // arrangement wants. The divider still moves, within the middle.
        if (minBefore + minAfter > total) {
            minBefore = total * 0.15;
            minAfter = total * 0.15;
        }

        const origin = row ? event.clientX : event.clientY;
        divider.setPointerCapture(event.pointerId);
        divider.classList.add("is-dragging");
        this.element.classList.add(row ? "is-resizing-row" : "is-resizing-col");

        const move = (moved) => {
            const delta = (row ? moved.clientX : moved.clientY) - origin;
            const nextBefore = Math.min(total - minAfter, Math.max(minBefore, startBefore + delta));

            split.sizes[index] = share * nextBefore / total;
            split.sizes[index + 1] = share - split.sizes[index];
            this.#grow(before, split.sizes[index]);
            this.#grow(after, split.sizes[index + 1]);
            this.#foldShares();
            this.#updateEditSizes();
        };

        // Ends the drag however it ends, once. Heard on the window, not the
        // divider: a divider taken out of the page mid-drag (a render) never
        // hears its pointerup — nor its lostpointercapture, which goes to the
        // document — and the resize cursor, a class on the root, stayed on
        // everything until a reload.
        let ended = false;
        const up = () => {
            if (ended) {
                return;
            }

            ended = true;
            window.removeEventListener("pointermove", move);
            window.removeEventListener("pointerup", up);
            window.removeEventListener("pointercancel", up);
            divider.classList.remove("is-dragging");
            this.element.classList.remove("is-resizing-row", "is-resizing-col");
            this.#rememberSizes(split);
        };

        window.addEventListener("pointermove", move);
        window.addEventListener("pointerup", up);
        window.addEventListener("pointercancel", up);
    }

    /** Arrow keys on a focused divider; the arrows across its line, not along it. */
    nudge(event) {
        const { split, index, before, after, row } = this.#dividerContext(event.currentTarget);

        if (null === split || undefined === before || undefined === after) {
            return;
        }

        const keys = row ? { ArrowLeft: -1, ArrowRight: 1 } : { ArrowUp: -1, ArrowDown: 1 };
        const sign = keys[event.key];

        if (undefined === sign) {
            return;
        }

        event.preventDefault();

        const share = split.sizes[index] + split.sizes[index + 1];
        const step = share * this.constructor.NUDGE * sign;
        const min = share * 0.1;

        split.sizes[index] = Math.min(share - min, Math.max(min, split.sizes[index] + step));
        split.sizes[index + 1] = share - split.sizes[index];
        this.#grow(before, split.sizes[index]);
        this.#grow(after, split.sizes[index + 1]);
        this.#foldShares();
        this.#updateEditSizes();
        this.#rememberSizes(split);
    }

    /** Double-click: the two sides of this divider even again. */
    evenOut(event) {
        const { split, index, before, after } = this.#dividerContext(event.currentTarget);

        if (null === split || undefined === before || undefined === after) {
            return;
        }
        const half = (split.sizes[index] + split.sizes[index + 1]) / 2;

        split.sizes[index] = half;
        split.sizes[index + 1] = half;
        this.#grow(before, half);
        this.#grow(after, half);
        this.#foldShares();
        this.#updateEditSizes();
        this.#rememberSizes(split);
    }

    // ── Workspaces ────────────────────────────────────────────────────────

    switch({ params: { index } }) {
        this.#switchTo(Number(index));
    }

    /**
     * A tab the pointer rests on (or the keyboard reaches) has its redraw
     * fetched ahead (#783), so a click on it usually finds the answer there.
     * Only for a switch that redraws, and after a short rest, so sweeping
     * across the strip asks for nothing.
     */
    prefetch({ params: { index } }) {
        const to = this.doc.workspaces[Number(index)];

        window.clearTimeout(this._prefetchTimer);

        if (!to || Number(index) === this.doc.active || this.editing || "" !== this.pageValue || false === this.#redraws(this.#workspace(), to)) {
            return;
        }

        this._prefetchTimer = window.setTimeout(() => this.#redrawStream(to, this.#redrawTargets(to)).catch(() => {}), 120);
    }

    cancelPrefetch() {
        window.clearTimeout(this._prefetchTimer);
    }


    layoutMenu(event) {
        const button = event.currentTarget;

        if (this.popover && this.popoverAnchor === button) {
            this.#closePopover();

            return;
        }

        if (this.editing) {
            return;
        }

        const menu = this.#openPopover(this.layoutTemplateTarget, button);
        this.shapePick = null;
        this.#fillLayoutMenu(menu);
        button.setAttribute("aria-expanded", "true");
        menu.setAttribute("tabindex", "-1");
        menu.focus({ preventScroll: true });
    }

    pickShape({ params: { shape } }) {
        const spec = this.constructor.SHAPES[shape];
        const current = this.#kinds();
        const rest = ["list", "message", "calendar", "contacts", "tasks", "insights"].filter((kind) => false === current.includes(kind));

        this.shapePick = { shape, kinds: [...current, ...rest].slice(0, spec.slots) };
        this.#fillLayoutMenu(this.popover);
    }

    unpickShape() {
        this.shapePick = null;
        this.#fillLayoutMenu(this.popover);
    }

    /** One slot's choice. A kind already in another slot swaps places with it: each pane once. */
    pickSlot(event) {
        const select = event.currentTarget;
        const at = Number(select.dataset.slot);
        const kind = select.value;
        const kinds = this.shapePick.kinds;
        const other = kinds.indexOf(kind);

        if (-1 !== other && other !== at) {
            kinds[other] = kinds[at];
        }

        kinds[at] = kind;
        this.#fillLayoutMenu(this.popover);
    }

    shapeApply() {
        const tree = this.#shapeTree();

        this.#workspace().layout = tree;
        this.#forgetDevice(this.#workspace().id);
        this.maxKind = null;
        this.#closePopover();
        this.#commit();
        this.#toast(this.stringsValue.applied);
    }

    shapeAsNew() {
        if (this.doc.workspaces.length >= 9) {
            return;
        }

        const workspace = { id: newId("w"), name: this.#newName(), layout: this.#shapeTree() };

        this.doc.workspaces.push(workspace);
        this.#closePopover();
        this.#switchTo(this.doc.workspaces.length - 1);
        this.#toast(this.stringsValue.saved.replace("%name%", workspace.name));
    }

    newWorkspace() {
        if (this.doc.workspaces.length >= 9) {
            return;
        }

        const copy = structuredClone(this.#workspace());
        copy.id = newId("w");
        copy.name = this.#newName();
        this.#renameSplits(copy.layout);

        this.doc.workspaces.push(copy);
        this.#closePopover();
        this.#switchTo(this.doc.workspaces.length - 1);
        this.edit();
    }

    // ── Edit mode ─────────────────────────────────────────────────────────

    edit() {
        this.#closePopover();

        if (this.narrow.matches || this.editing || "" !== this.pageValue) {
            return;
        }

        this.#setMax(null, { quiet: true });
        this.editing = {
            snapshot: structuredClone(this.#workspace()),
            device: structuredClone(this.device[this.#workspace().id] ?? null),
            selected: this.#kinds().includes(this.focusKind) ? this.focusKind : this.#kinds()[0],
        };

        this.element.setAttribute("data-layout-editing", "");
        this.rootTarget.classList.add("is-editing");
        this.editBarTarget.hidden = false;
        this.trayTarget.hidden = false;
        this.nameInputTarget.value = this.#workspace().name;
        this.deleteButtonTarget.hidden = this.doc.workspaces.length < 2;
        // A folded, hidden or minimised pane is shown in edit mode, at its
        // share (#foldShares) — first, so the cards measure what is drawn.
        this.#foldShares();
        this.#decorate();
        this.nameInputTarget.focus({ preventScroll: true });
    }

    // ── The edit draft, for the settings dialog (#783) ────────────────────
    //
    // The two methods layout--workspace-settings calls through its outlet:
    // the dialog reads the workspace being edited and hands its choices back.
    // Public, because that is what an outlet reaches; nothing else calls them.

    /** A copy of the workspace being edited, or null outside edit mode. */
    draft() {
        return null === this.editing ? null : structuredClone(this.#workspace());
    }

    /**
     * The dialog's choices — groups, sidebar, targets, missing — into the
     * draft. Save workspace keeps them, Cancel drops them with the rest.
     */
    applySettings({ groups, sidebar, targets, missing }) {
        if (null === this.editing) {
            return;
        }

        Object.assign(this.#workspace(), { groups, sidebar, targets, missing });
        this.#drawWorkspaceTabs();
    }

    rename() {
        const name = this.nameInputTarget.value.trim();

        if ("" !== name) {
            this.#workspace().name = name.slice(0, 40);
            this.#drawWorkspaceTabs();
        }
    }

    saveEdit() {
        if (null === this.editing) {
            return;
        }

        // Edit mode lets a pane go below its minimum on the way to an
        // arrangement (see #roomFor). On the way out, each pane narrower than
        // its minimum takes what its row-neighbours can spare above theirs.
        this.#kinds().forEach((kind) => this.#widen(kind, this.#slotMin(kind, true)));

        // What the workspace looks like now becomes what a new device starts
        // from: this is the one place the user is deliberately arranging it.
        this.#adoptDeviceSizes(this.#workspace().layout);

        // Other account groups or another sidebar (#783) are the server's to
        // draw: the page is drawn again once the save is in.
        const before = this.editing.snapshot;
        const redraw = this.#redraws(before, this.#workspace());

        this.#leaveEdit();
        this.#commit();

        // Asked for in so many words, so sent now rather than after the pause
        // a burst of menu changes waits for: a reload straight after Save drew
        // the workspace from before it, because the save had not gone yet.
        const saved = this.#post();
        this.#toast(this.stringsValue.saved.replace("%name%", this.#workspace().name));

        if (redraw) {
            saved.finally(() => this.#redrawScoped());
        }
    }

    cancelEdit() {
        if (null === this.editing) {
            return;
        }

        this.doc.workspaces[this.doc.active] = this.editing.snapshot;

        if (null === this.editing.device) {
            delete this.device[this.#workspace().id];
        } else {
            this.device[this.#workspace().id] = this.editing.device;
        }

        this.#leaveEdit();
        this.#render();
        this.#drawWorkspaceTabs();

        // What was there before, which the server already has — unless this
        // is a new workspace (newWorkspace() starts one in edit mode), whose
        // copy is kept as it was made.
        this.#save();
    }

    async deleteWorkspace() {
        if (null === this.editing || this.doc.workspaces.length < 2) {
            return;
        }

        const name = this.#workspace().name;

        if (false === await askConfirm(this.stringsValue.deleteConfirm.replace("%name%", name))) {
            return;
        }

        this.#forgetDevice(this.#workspace().id);
        this.doc.workspaces.splice(this.doc.active, 1);
        this.doc.active = 0;
        this.#leaveEdit();
        this.maxKind = this.#deviceMax();
        this.#commit();
        this.#toast(this.stringsValue.deleted.replace("%name%", name));
    }

    /**
     * A click on a pane's card in edit mode selects that pane.
     *
     * Not a click on one of the card's own controls. The "Show on demand"
     * checkbox is one (#791): its click bubbled here, #decorate() redrew the
     * card from the stored layout — the box unticked, since the change had not
     * been made yet — and the change event then fired with the box already
     * off. The box could not be ticked at all. The label is skipped as well,
     * since a click on it is passed on to the box as a second click.
     */
    selectPane(event) {
        if (event.target.closest("select, button, input, label")) {
            return;
        }

        const kind = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;

        if (kind && this.editing) {
            this.editing.selected = kind;
            this.#decorate();
        }
    }

    changeKind(event) {
        const kind = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;

        const key = this.#keyFor(event.currentTarget.value, kind);

        this.#show(kind, key);
        this.editing.selected = key;
        this.#decorate();
    }

    removePane(event) {
        const kind = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;

        if (this.#kinds().length < 2) {
            this.#toast(this.stringsValue.onlyPane);

            return;
        }

        this.#remove(kind);
        this.editing.selected = this.#kinds()[0];
        this.#render();
    }

    edgeSplit({ params: { direction }, currentTarget }) {
        const kind = currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;
        const next = this.#offer();

        if (null === next) {
            this.#toast(this.stringsValue.allShown);

            return;
        }

        if (this.#insertBeside(kind, paneNode(next), direction, false)) {
            this.editing.selected = next;
            this.#render();
        }
    }

    addFromTray(event) {
        if (true === this._suppressClick) {
            this._suppressClick = false;

            return;
        }

        const kind = this.#newKey(event.params.kind);
        const target = this.editing?.selected ?? this.#kinds()[0];

        if (null === kind) {
            return;
        }

        if (this.#insertBeside(target, paneNode(kind), "row", false) || this.#insertBeside(target, paneNode(kind), "col", false, { quiet: true })) {
            this.editing.selected = kind;
            this.#render();
        }
    }

    dragPane(event) {
        const kind = event.currentTarget.closest("[data-layout-pane]")?.dataset.layoutPane;

        this.#startDrag(event, { kind, existing: true });
    }

    dragNew(event) {
        // A calendar dragged in beside another is a further one, with an id of
        // its own; anything else on screen is not in the tray at all.
        const kind = this.#newKey(event.params.kind);

        if (null !== kind) {
            this.#startDrag(event, { kind, existing: false });
        }
    }

    // ── Keyboard ──────────────────────────────────────────────────────────

    key(event) {
        if ("Escape" === event.key) {
            if (this.dragging) {
                this.#endDrag();
            } else if (this.popover) {
                this.#closePopover();
            }

            return;
        }

        // Which keys these are is the reader's keymap (#1147): see
        // assets/chords.js. What each does, and where it answers, is here.
        const action = chordAction(event);

        if (null === action) {
            return;
        }

        const field = null !== (event.target.closest?.("input, textarea, select, [contenteditable]:not([contenteditable='false'])") ?? null);
        const workspace = /^workspace_([1-9])$/.exec(action);

        // Switching workspace works at every width (#783); the rest of the
        // pane keys are for the side-by-side layout above lg.
        if (null !== workspace) {
            if (false === field) {
                event.preventDefault();
                this.#switchTo(Number(workspace[1]) - 1);
            }

            return;
        }

        // A held key in a field is a word move or a special character; not ours.
        if (this.narrow.matches || field) {
            return;
        }

        const towards = /^pane_(focus|move)_(left|right|up|down)$/.exec(action);
        const focus = this.#kinds().includes(this.focusKind) ? this.focusKind : this.#kinds()[0];
        const editing = Boolean(this.editing);
        let handled = true;

        if (null !== towards && false === editing) {
            "move" === towards[1] ? this.#move(focus, towards[2]) : this.#focusTowards(towards[2]);
        } else if ("pane_split_right" === action && false === editing) {
            this.#split(focus, "row");
        } else if ("pane_split_below" === action && false === editing) {
            this.#split(focus, "col");
        } else if ("pane_full_width" === action && false === editing) {
            this.#toggleMax(focus);
        } else if ("pane_close" === action && false === editing) {
            this.#close(focus);
        } else if ("pane_minimise" === action && false === editing) {
            this.#toggleMinimise(focus);
        } else if ("pane_hide" === action && false === editing) {
            this.#setState(focus, "hidden");
        } else if ("workspace_edit" === action) {
            this.editing ? this.saveEdit() : this.edit();
        } else if ("layout_menu" === action && false === editing) {
            this.element.querySelector("[data-layout-menu-button]")?.click();
        } else {
            handled = false;
        }

        if (handled) {
            event.preventDefault();
        }
    }

    // ── From the panes ────────────────────────────────────────────────────

    /**
     * A frame in the shell finished loading.
     *
     * The list: somebody went to the mail — a folder in the sidebar, a search.
     * It has to be on screen, whatever covers it: full width on another pane
     * gives way, a list the workspace does not show is borrowed at full width,
     * and below lg the list becomes the tab. The old calendar switch demoted
     * itself the same way (#755 replaced it).
     *
     * The calendar: a view PICKED in its toolbar, or the view a parked
     * calendar first loads with, gets the room it needs — a week or a month
     * is seven columns (CalendarView::minimumPaneWidth(), read from INSIDE the
     * frame because Turbo keeps the frame element's own attributes from the
     * first load). The pane is widened at its row-neighbours' expense, never
     * narrowed: a pane somebody dragged wider keeps its width. Its MINIMUM
     * stays the calendar's floor (Day's width), so the divider can still take
     * a month narrower; it used to rise with the view, which left a pane
     * showing Month unable to be dragged below 720px when Day was a click
     * away. Stepping to the next month is a load too, and does not throw a
     * pane dragged narrow wide again.
     */
    frameLoaded(event) {
        const frame = event.target;

        if ("inbox-list-frame" === frame?.id) {
            this.#bringListForward();

            return;
        }

        // Any calendar: the first's frame is `calendar-pane-frame`, a further
        // one's adds its id.
        if (false === (frame?.id ?? "").startsWith("calendar-pane-frame")) {
            return;
        }

        const wanted = Number(frame.querySelector("[data-pane-min-width]")?.dataset.paneMinWidth ?? 0);
        const slot = frame.closest("[data-layout-pane]");
        const key = slot?.dataset.layoutPane;

        if (false === Number.isFinite(wanted) || 0 === wanted || null === slot || undefined === key) {
            return;
        }

        const picked = key === this._viewPicked || false === slot.hasAttribute("data-calendar-shown");

        if (key === this._viewPicked) {
            this._viewPicked = null;
        }

        slot.setAttribute("data-calendar-shown", "");

        if (picked) {
            this.#widen(key, wanted);
        }
    }

    resized() {
        this.#updateEditSizes();
    }

    // ── Private: the tree ─────────────────────────────────────────────────

    #workspace() {
        return this.doc.workspaces[this.doc.active];
    }

    /** The kinds on screen in the active workspace, in reading order. */
    #kinds() {
        return leaves(this.#workspace().layout);
    }

    /**
     * What a split adds when nothing was picked: the first kind the workspace
     * does not show yet, in OFFER order, and with every kind on screen a
     * further calendar while there is room for one. As a key.
     */
    #offer() {
        const present = this.#kinds();
        const absent = this.constructor.OFFER.find((kind) => false === present.includes(kind));

        return absent ?? this.#newKey("calendar");
    }

    /** Whether a pane of `kind` can still be added to the active workspace. */
    #canAdd(kind) {
        const present = this.#kinds();

        return false === present.includes(kind)
            || ("calendar" === kind && present.filter((key) => "calendar" === kindOf(key)).length < this.constructor.MAX_CALENDARS);
    }

    /**
     * The key a new pane of `kind` gets: the kind itself when the workspace
     * does not show it, a further calendar (`calendar~<id>`) when it is a
     * calendar and there is room for another, else null — every other kind is
     * in a workspace once.
     */
    #newKey(kind) {
        // A calendar's key is its own across workspaces (see #ownCalendars),
        // so the plain one is taken while ANY workspace shows it.
        const taken = "calendar" === kind ? this.doc.workspaces.flatMap((workspace) => leaves(workspace.layout)) : this.#kinds();

        if (false === taken.includes(kind) && false === this.#kinds().includes(kind)) {
            return kind;
        }

        return this.#canAdd(kind) ? `${kind}~${newId("c")}` : null;
    }

    /**
     * Give each calendar in `workspace` whose key another workspace uses an
     * id of its own. A calendar is one pane wherever its key appears — one
     * frame, one remembered view — so a calendar copied into a new workspace,
     * or put there by a shape, would otherwise BE the other workspace's, and
     * picking Agenda in one switched both. The server does the same for
     * documents made before this (Workspaces::ownCalendars()).
     */
    #ownCalendars(workspace) {
        const elsewhere = new Set(this.doc.workspaces.filter((other) => other !== workspace).flatMap((other) => leaves(other.layout)));
        const visit = (node) => {
            if ("pane" === node.t) {
                if ("calendar" === node.kind && elsewhere.has(keyOf(node))) {
                    const before = keyOf(node);

                    node.id = newId("c");

                    if (this.maxKind === before) {
                        this.maxKind = keyOf(node);
                    }
                }

                return;
            }

            node.children.forEach(visit);
        };

        visit(workspace.layout);
    }

    /**
     * The key to put in the place of the pane `at` when `kind` is chosen for
     * it (Show instead, an edit card's picker): a calendar picked for a pane
     * that is not one is a further calendar while there is room, so the one
     * already on screen stays; anything else is the pane of that kind, which
     * swaps places if it is on screen elsewhere.
     */
    #keyFor(kind, at) {
        if (kindOf(at) === kind) {
            return at;
        }

        return "calendar" === kind ? (this.#newKey(kind) ?? kind) : kind;
    }

    /**
     * The section of the pane of `key`. A further calendar this page did not
     * draw is made here, from calendarTemplate, and parked; its frame is lazy
     * until #arrange() places it.
     */
    #slot(key) {
        if (this.slots.has(key) || "calendar" !== kindOf(key) || false === this.hasCalendarTemplateTarget) {
            return this.slots.get(key);
        }

        const id = key.split("~")[1] ?? "";

        if (false === /^[a-z0-9]{1,16}$/.test(id)) {
            return undefined;
        }

        const html = this.calendarTemplateTarget.innerHTML.replaceAll("__KEY__", key).replaceAll("__ID__", id);
        const holder = document.createElement("template");
        holder.innerHTML = html.trim();

        const slot = holder.content.firstElementChild;
        this.parkTarget.append(slot);
        this.slots.set(key, slot);

        return slot;
    }

    /** What the pane of `key` is called: its kind's name. */
    #name(key) {
        return this.stringsValue.kinds[kindOf(key)] ?? key;
    }

    #split(kind, direction, newKind = undefined) {
        const next = undefined === newKind ? this.#offer() : newKind;

        if (null === next) {
            this.#toast(this.stringsValue.allShown);

            return;
        }

        if ("" !== this.pageValue) {
            return;
        }

        if (this.#insertBeside(kind, paneNode(next), direction, false)) {
            this.maxKind = null;
            this.focusKind = next;
            this.tabKind = next;
            this.#commit();
        }
    }

    /**
     * Put `pane` beside the pane of `kind`: after it, or before it, in a split
     * of `direction`. Into the parent split when it already runs that way —
     * one row of three, not a row holding a row — else the pane becomes a
     * split of two. The pane being split gives up half its share.
     *
     * Refused, with a toast, when the pane is too small to hold both at their
     * minimums. Returns whether it happened.
     */
    #insertBeside(kind, pane, direction, before, { quiet = false } = {}) {
        const root = this.#workspace().layout;
        const found = findPane(root, kind);

        if (null === found || false === this.#roomFor(kind, keyOf(pane), direction, quiet)) {
            return false;
        }

        const { parent, index, node } = found;

        if (null !== parent && parent.dir === direction) {
            const half = parent.sizes[index] / 2;
            const at = before ? index : index + 1;

            parent.sizes[index] = half;
            parent.children.splice(at, 0, pane);
            parent.sizes.splice(at, 0, half);
        } else {
            const pair = split(direction, before ? [pane, node] : [node, pane]);

            if (null === parent) {
                this.#workspace().layout = pair;
            } else {
                parent.children[index] = pair;
            }
        }

        this.#workspace().layout = normalise(this.#workspace().layout);

        return true;
    }

    /**
     * Whether the pane of `kind` has room for itself and a pane of `other` in
     * `direction`.
     *
     * Not asked in edit mode. There the user is arranging on purpose, sees
     * every pane's share as it changes, and a move frees the room the moved
     * pane had — which a check against the target alone cannot see, so it
     * refused moves that fit. A pane left below its minimum there is one the
     * dividers can still fix before Save.
     */
    #roomFor(kind, other, direction, quiet = false) {
        const slot = this.slots.get(kind);

        if (this.editing || this.narrow.matches || undefined === slot || 0 === slot.offsetWidth) {
            return true;
        }

        const row = "row" === direction;
        const rect = slot.getBoundingClientRect();
        const have = (row ? rect.width : rect.height) - this.constructor.DIVIDER;
        const need = this.#slotMin(kind, row) + this.#slotMin(other, row);

        if (have >= need) {
            return true;
        }

        if (false === quiet) {
            this.#toast(this.stringsValue.noRoom.replace("%pane%", this.#name(kind)));
        }

        return false;
    }

    /** Put `kind` in the place of the pane `at`. A kind already elsewhere swaps places with it. */
    #show(at, kind) {
        if (at === kind) {
            return;
        }

        const root = this.#workspace().layout;
        const target = findPane(root, at);
        const other = findPane(root, kind);

        if (null === target) {
            return;
        }

        if (null !== other) {
            setKey(other.node, at);
            swapDemand(other.node, target.node);
        } else {
            // Something new in this place: on screen, whatever was here was,
            // and drawn as its kind is by default.
            delete target.node.demand;
            delete target.node.header;
        }

        setKey(target.node, kind);

        if (this.maxKind === at) {
            this.maxKind = kind;
        }

        this.focusKind = kind;
        this.tabKind = this.tabKind === at ? kind : this.tabKind;
        this.#commit();
    }

    #remove(kind) {
        const root = this.#workspace().layout;
        const found = findPane(root, kind);

        if (null === found || null === found.parent) {
            return false;
        }

        found.parent.children.splice(found.index, 1);
        found.parent.sizes.splice(found.index, 1);
        this.#workspace().layout = normalise(root);

        return true;
    }

    #close(kind) {
        if (this.#isBorrowed(kind)) {
            this.#setMax(null);

            return;
        }

        if (this.#kinds().length < 2) {
            this.#toast(this.stringsValue.onlyPane);

            return;
        }

        if (false === this.#remove(kind)) {
            return;
        }

        if (this.maxKind === kind) {
            this.maxKind = null;
        }

        this.focusKind = this.#kinds()[0];
        this.tabKind = this.#kinds().includes(this.tabKind) ? this.tabKind : this.focusKind;
        this.#commit();
    }

    /**
     * Swap with the neighbouring pane that way; with none, leave the group and
     * become a full-height column (left, right) or a full-width row (up, down)
     * at that edge of the window. The second is what makes any arrangement
     * reachable from any other by moves alone.
     */
    #move(kind, direction) {
        if (null !== this.maxKind || "" !== this.pageValue) {
            return;
        }

        const neighbour = this.#neighbour(kind, direction);
        const root = this.#workspace().layout;

        if (null !== neighbour) {
            const a = findPane(root, kind);
            const b = findPane(root, neighbour);
            setKey(a.node, neighbour);
            setKey(b.node, kind);
            swapDemand(a.node, b.node);
            this.focusKind = kind;
            this.#commit();
            this.#flagFocus(kind);

            return;
        }

        const horizontal = "left" === direction || "right" === direction;
        const before = "left" === direction || "up" === direction;

        if ("pane" === root.t || (root.dir === (horizontal ? "row" : "col") && root.children.some((child) => "pane" === child.t && keyOf(child) === kind))) {
            this.#toast(this.stringsValue.atEdge);

            return;
        }

        const demand = true === this.#paneNode(kind)?.demand;
        const header = true === this.#paneNode(kind)?.header;
        this.#remove(kind);
        const pane = paneNode(kind);
        const rest = this.#workspace().layout;

        if (demand) {
            pane.demand = true;
        }

        if (header) {
            pane.header = true;
        }
        this.#workspace().layout = normalise(split(horizontal ? "row" : "col", before ? [pane, rest] : [rest, pane], before ? [0.3, 0.7] : [0.7, 0.3]));
        this.focusKind = kind;
        this.#commit();
        this.#flagFocus(kind);
    }

    /** ⌥ + arrow: the nearest pane that way, by what is on screen. */
    #focusTowards(direction) {
        const kind = this.#neighbour(this.focusKind, direction);

        if (null === kind) {
            return;
        }

        this.focusKind = kind;
        this.#flagFocus(kind);
    }

    /** A ring round the pane the keyboard just moved to, until the pointer is used. */
    #flagFocus(kind) {
        this.rootTarget.querySelectorAll("[data-layout-focus]").forEach((el) => el.removeAttribute("data-layout-focus"));

        const slot = this.slots.get(kind);

        if (undefined === slot) {
            return;
        }

        slot.setAttribute("data-layout-focus", "");
        slot.setAttribute("tabindex", "-1");
        slot.focus({ preventScroll: true });
    }

    /** The pane on screen next to `kind` in `direction`: overlapping across, nearest along. */
    #neighbour(kind, direction) {
        const from = this.slots.get(kind)?.getBoundingClientRect();

        if (undefined === from || 0 === from.width) {
            return null;
        }

        let best = null;
        let bestScore = Infinity;

        for (const other of this.#kinds()) {
            if (other === kind) {
                continue;
            }

            const to = this.slots.get(other)?.getBoundingClientRect();

            if (undefined === to || 0 === to.width) {
                continue;
            }

            const acrossY = Math.min(to.bottom, from.bottom) - Math.max(to.top, from.top);
            const acrossX = Math.min(to.right, from.right) - Math.max(to.left, from.left);
            const fits = {
                left: to.right <= from.left + 2 && acrossY > 0,
                right: to.left >= from.right - 2 && acrossY > 0,
                up: to.bottom <= from.top + 2 && acrossX > 0,
                down: to.top >= from.bottom - 2 && acrossX > 0,
            }[direction];

            if (false === fits) {
                continue;
            }

            const along = { left: from.left - to.right, right: to.left - from.right, up: from.top - to.bottom, down: to.top - from.bottom }[direction];
            const offset = "left" === direction || "right" === direction
                ? Math.abs((to.top + to.bottom) / 2 - (from.top + from.bottom) / 2)
                : Math.abs((to.left + to.right) / 2 - (from.left + from.right) / 2);
            const score = along * 1000 + offset;

            if (score < bestScore) {
                bestScore = score;
                best = other;
            }
        }

        return best;
    }

    /**
     * A long press on a pane without its header, by touch or pen: its
     * controls stay shown (`data-controls-shown`, "A pane without its header"
     * in app.css) until a tap outside the pane (_onOutside). A mouse has hover
     * for that and is left alone.
     *
     * Held for LONG_PRESS without moving further than PRESS_SLOP: a finger
     * that moves is scrolling the list. What the press would otherwise do
     * when it lifts is swallowed — the click on the row under the finger, and
     * the context menu a long press opens on a touch screen — or showing the
     * controls would also open whatever the finger happened to be on.
     */
    #press(event) {
        const slot = event.target.closest?.("[data-pane-bare]");

        if ("mouse" === event.pointerType || !slot || null !== this.editing || false === this.rootTarget.contains(slot)) {
            return;
        }

        this._pressEnd?.();

        const { clientX: x, clientY: y } = event;
        const swallow = (follow) => {
            follow.preventDefault();
            follow.stopPropagation();
        };
        const end = () => {
            clearTimeout(timer);
            window.removeEventListener("pointermove", move);
            window.removeEventListener("pointerup", end);
            window.removeEventListener("pointercancel", end);
            this._pressEnd = null;
        };
        const move = (follow) => {
            if (Math.hypot(follow.clientX - x, follow.clientY - y) > this.constructor.PRESS_SLOP) {
                end();
            }
        };
        const timer = setTimeout(() => {
            end();
            slot.toggleAttribute("data-controls-shown", true);
            window.addEventListener("click", swallow, { capture: true, once: true });
            window.addEventListener("contextmenu", swallow, { capture: true, once: true });

            // Only the press's own click and menu, which come as the finger
            // lifts or before: whichever does not come must not take the next
            // tap with it.
            const lifted = () => setTimeout(() => {
                window.removeEventListener("click", swallow, { capture: true });
                window.removeEventListener("contextmenu", swallow, { capture: true });
            }, this.constructor.PRESS_FOLLOW);

            window.addEventListener("pointerup", lifted, { once: true });
            window.addEventListener("pointercancel", lifted, { once: true });
        }, this.constructor.LONG_PRESS);

        window.addEventListener("pointermove", move, { passive: true });
        window.addEventListener("pointerup", end);
        window.addEventListener("pointercancel", end);
        this._pressEnd = end;
    }

    /**
     * Whether the pane of `key` is drawn with its header row
     * (LayoutPane::showsHeader()). A pane this workspace does not place
     * answers as its kind would by default.
     */
    #showsHeader(key) {
        return false === this.constructor.HEADERLESS.includes(kindOf(key)) || true === this.#paneNode(key)?.header;
    }

    /** The pane node of `key` in the active workspace, or null. */
    #paneNode(key) {
        return findPane(this.#workspace().layout, key)?.node ?? null;
    }

    /**
     * What the pane of `key` is on this device: "open", "min" or "hidden"
     * (PaneState). What the device says, else what the layout makes it.
     */
    #state(key) {
        const stored = this.device[this.#workspace().id]?.p?.[key];
        const letter = ["o", "m", "h"].includes(stored) ? stored : (true === this.#paneNode(key)?.demand ? "h" : "o");

        return { o: "open", m: "min", h: "hidden" }[letter];
    }

    /**
     * Make the pane of `key` open, minimised or hidden on this device. The
     * cookie keeps only what differs from the layout's default. Refused, with
     * a word, when nothing would be left open.
     */
    #setState(key, state, { quiet = false } = {}) {
        const node = this.#paneNode(key);

        if (null === node || state === this.#state(key)) {
            return false;
        }

        if ("open" !== state && false === this.#othersShown(key)) {
            this.#toast(this.stringsValue.lastShown);

            return false;
        }

        const id = this.#workspace().id;
        const entry = this.device[id] ?? (this.device[id] = {});
        const letter = { open: "o", min: "m", hidden: "h" }[state];
        entry.p = entry.p ?? {};

        if (letter === (true === node.demand ? "h" : "o")) {
            delete entry.p[key];
        } else {
            entry.p[key] = letter;
        }

        this.#writeCookie();

        if (this.maxKind === key && "open" !== state) {
            this.maxKind = null;
            this.#rememberMax();
        }

        if (false === quiet) {
            this.#arrange();
        }

        return true;
    }

    #toggleMinimise(key) {
        this.#setState(key, "min" === this.#state(key) ? "open" : "min");
    }

    /**
     * Whether a pane other than `key` would still be open on screen — or,
     * with `demand`, still not on demand: the one a workspace opens with.
     */
    #othersShown(key, { demand = false } = {}) {
        return this.#kinds().some((other) => other !== key
            && (demand ? true !== this.#paneNode(other)?.demand : "open" === this.#state(other))
            && false === this.#isEmpty(other));
    }

    /**
     * Asked for by name: a hidden or minimised pane of the layout opens, and
     * one a conversation is open over (#997) comes out from under it.
     */
    #reveal(key) {
        if (key && null !== this.#paneNode(key) && "open" !== this.#state(key)) {
            this.#setState(key, "open");
        }

        if (key && this.#covered(key)) {
            this.#uncover(key);
        }
    }

    /**
     * Make the pane of `key` the one conversations open over (#997), or stop.
     * A pane can host only where the conversation has no pane of its own, so
     * choosing one takes the Message pane out of the workspace — the two are
     * one choice, where the conversation goes — and says so. The caller draws.
     */
    #setMessageIn(key, on) {
        const workspace = this.#workspace();

        if (false === on) {
            if (workspace.messageIn === key) {
                delete workspace.messageIn;
            }

            return;
        }

        if (false === this.constructor.MESSAGE_HOSTS.includes(kindOf(key))) {
            return;
        }

        if (leaves(workspace.layout).includes("message")) {
            this.#remove("message");

            if ("message" === this.maxKind) {
                this.maxKind = null;
                this.#rememberMax();
            }

            this.focusKind = this.focusKind === "message" ? key : this.focusKind;
        }

        workspace.messageIn = key;
        this.#toast(this.stringsValue.messageIn.replaceAll("%pane%", this.#name(key)));
    }

    /**
     * Drop a host that no longer holds (#997): its pane left the workspace,
     * or a Message pane came in — added from a menu, the tray, a shape — and
     * the conversation has a pane of its own again. Run before every draw, so
     * no change has to remember it; the server reads it the same way
     * (Workspace::parseMessageIn).
     */
    #settleMessageIn(workspace) {
        const key = workspace.messageIn;

        if (undefined === key) {
            return;
        }

        const panes = leaves(workspace.layout);

        if (false === panes.includes(key) || panes.includes("message") || false === this.constructor.MESSAGE_HOSTS.includes(kindOf(key))) {
            delete workspace.messageIn;
            delete workspace.messageBar;
        }
    }

    /**
     * The pane the open conversation goes over right now (#997), or null: the
     * workspace's host, from lg up, unless the list has the whole width (then
     * the message opens over the list, as it would without a host) or this is
     * a pane's own page.
     */
    #hostOnScreen() {
        const key = this.#workspace().messageIn;

        if (undefined === key || "" !== this.pageValue || this.narrow.matches || "list" === this.maxKind || false === this.#kinds().includes(key)) {
            return null;
        }

        return key;
    }

    /** Whether a conversation is open over the pane of `key` (#997). */
    #covered(key) {
        return key === this.#hostOnScreen()
            && true === this.slots.get(key)?.querySelector(":scope > .layout-card")?.hasAttribute("data-reading-open");
    }

    /** Give the pane of `key` its place back: the conversation over it closes, its row stays marked. */
    #uncover(key) {
        document.dispatchEvent(new CustomEvent("mail-pane:uncover", { detail: { key } }));
    }

    /**
     * Put the pane of `key` on demand, or take it off. Stored with the
     * workspace; the pane stays on screen either way, so nothing vanishes
     * under the pointer — on demand, its button is in the top bar now.
     */
    #setDemand(key, demand) {
        const node = this.#paneNode(key);

        if (null === node) {
            return;
        }

        if (demand && false === this.#othersShown(key, { demand: true })) {
            this.#toast(this.stringsValue.lastShown);

            return;
        }

        this.#markDemand(node, key, demand);
        this.#commit();

        if (demand) {
            this.#toast(this.stringsValue.onDemand.replace("%pane%", this.#name(key)));
        }
    }

    /** The flag on the node, and this device's state set so the pane stays as it is on screen. */
    #markDemand(node, key, demand) {
        const id = this.#workspace().id;
        const entry = this.device[id] ?? (this.device[id] = {});
        const shown = "hidden" !== this.#state(key);
        entry.p = entry.p ?? {};

        if (demand) {
            node.demand = true;
        } else {
            delete node.demand;
        }

        // Open stays open: a pane put on demand is "o" until it is hidden; a
        // pane taken off demand is open by default and needs no entry.
        if (demand && shown && "min" !== entry.p[key]) {
            entry.p[key] = "o";
        } else if (false === demand && "o" === entry.p[key]) {
            delete entry.p[key];
        }

        this.#writeCookie();
    }

    /** A pane's bar: its count, the line its pane wrote, and its title. */
    #drawBar(slot, key) {
        const bar = slot.querySelector(":scope > [data-pane-bar]");

        if (null === bar) {
            return;
        }

        const summary = slot.dataset.paneSummary ?? "";
        const count = slot.dataset.paneCount ?? "";
        const badge = bar.querySelector("[data-pane-bar-count]");
        const label = [this.#name(key), summary].filter((part) => "" !== part).join(" · ");

        bar.querySelector("[data-pane-bar-summary]").textContent = summary;
        badge.textContent = count;
        badge.hidden = "" === count || "0" === count;
        bar.title = `${label} — ${this.stringsValue.unminimise}`;
        bar.setAttribute("aria-label", bar.title);
    }

    /**
     * The top bar's buttons: one per pane shown on demand or hidden on this
     * device, pressed while it is on screen. Rebuilt only when the set
     * changes, so a button just pressed keeps the focus; and the sidebar's
     * rows that show and hide a pane, pressed the same way.
     */
    #drawToggles() {
        const keys = this.#kinds().filter((key) => true === this.#paneNode(key)?.demand || "hidden" === this.#state(key));

        if (this.hasPaneTogglesTarget) {
            const box = this.paneTogglesTarget;
            const current = [...box.querySelectorAll("[data-layout--workspace-key-param]")].map((button) => button.getAttribute("data-layout--workspace-key-param"));

            if (current.join("|") !== keys.join("|")) {
                box.replaceChildren(...keys.map((key) => {
                    const button = document.createElement("button");
                    const label = document.createElement("span");
                    const icon = this.#icon(key);

                    button.type = "button";
                    button.className = "pane-toggle";
                    button.dataset.action = "layout--workspace#togglePane";
                    button.setAttribute("data-layout--workspace-key-param", key);
                    icon.classList?.add("text-sm");
                    label.className = "max-xl:sr-only";
                    label.textContent = this.#name(key);
                    button.append(icon, label);

                    return button;
                }));
            }

            box.querySelectorAll("[data-layout--workspace-key-param]").forEach((button) => {
                const key = button.getAttribute("data-layout--workspace-key-param");
                const shown = "hidden" !== this.#state(key);

                button.setAttribute("aria-pressed", shown ? "true" : "false");
                button.title = (shown ? this.stringsValue.toggleHide : this.stringsValue.toggleShow).replace("%pane%", this.#name(key));
            });
        }

        document.querySelectorAll("[data-sidebar-pane-toggle]").forEach((row) => {
            const kind = row.dataset.sidebarPaneToggle;
            const shown = this.#kinds().some((key) => kindOf(key) === kind && "hidden" !== this.#state(key));

            row.setAttribute("aria-pressed", shown ? "true" : "false");
        });
    }

    #toggleMax(kind) {
        this.#setMax(this.maxKind === kind ? null : kind);
    }

    /**
     * Full width on and off. On a pane page there is no list behind the pane
     * (see the page shells), so leaving full width there is the mail, visited.
     */
    #setMax(kind, { quiet = false } = {}) {
        if (null === kind && "" !== this.pageValue) {
            Turbo.visit(this.inboxUrlValue);

            return;
        }

        // Asked again for what is already so — every folder opened in a
        // workspace without a list asks for the list at full width — it is left
        // alone: a render moves every pane, and a pane moved is a pane whose
        // controllers start over, with whatever was being typed in it.
        if (kind === this.maxKind) {
            return;
        }

        // Full width on a hidden or minimised pane is that pane, open.
        if (null !== kind && this.#kinds().includes(kind) && "open" !== this.#state(kind)) {
            this.#setState(kind, "open", { quiet: true });
        }

        this.maxKind = kind;
        this.#rememberMax();

        if (false === quiet) {
            this.#render();
        }
    }

    /** Whether a pane that comes and goes has nothing to show (insight--pane). */
    #isEmpty(kind) {
        return true === this.slots.get(kind)?.hasAttribute("data-pane-empty");
    }

    #isBorrowed(kind) {
        return null !== this.maxKind && kind === this.maxKind && false === this.#kinds().includes(kind);
    }

    /**
     * Somebody asked for the mail: put the list where it can be seen. See
     * frameLoaded().
     */
    #bringListForward() {
        if (this.narrow.matches) {
            if ("list" !== this.tabKind) {
                this.tabKind = "list";
                this.#arrange();
            }

            return;
        }

        const present = this.#kinds();

        if (present.includes("list") && (null === this.maxKind || "list" === this.maxKind || "message" === this.maxKind)) {
            return;
        }

        if ("" !== this.pageValue) {
            return;
        }

        if (present.includes("list")) {
            this.#setMax(null);

            return;
        }

        // No list here: the first workspace that has one, in the order of
        // the tabs, which is where the mail was put. Only with none anywhere
        // is the list borrowed at full width over this one. Not from edit
        // mode, which keeps its workspace until it is saved or cancelled.
        const other = this.doc.workspaces.findIndex((workspace) => leaves(workspace.layout).includes("list"));

        if (-1 === other || null !== this.editing) {
            this.#setMax("list");

            return;
        }

        // No toast: the tab sliding over, with a spark, says where the mail went.
        this._switchedBy = "spark";
        this.#switchTo(other);

        // That workspace may have something else at full width on this
        // device: the list is what was asked for.
        this.#bringListForward();
    }

    /** openPane() from anywhere: on screen, beside what is there, showing `src`. */
    #openByName(kind, src) {
        // The first pane of that kind this workspace shows — for a calendar,
        // whichever calendar that is — or a new one with a key of its own.
        const shown = this.#kinds().find((key) => kindOf(key) === kind) ?? null;
        const key = shown ?? (kindOf(this.maxKind) === kind ? this.maxKind : (this.#newKey(kind) ?? kind));

        if (null === shown && key !== this.maxKind) {
            const root = this.#workspace().layout;
            const pane = paneNode(key);

            this.#workspace().layout = normalise("split" === root.t && "row" === root.dir
                ? { ...root, children: [...root.children, pane], sizes: [...root.sizes.map((size) => size * 0.7), 0.3] }
                : split("row", [root, pane], [0.7, 0.3]));
            this.#commit();
        } else if (null !== this.maxKind && key !== this.maxKind) {
            this.#setMax(null);
        }

        this.#reveal(key);

        const frame = this.#slot(key)?.querySelector("turbo-frame");

        if (frame && src) {
            if (new URL(src, location.href).href === frame.src) {
                frame.reload();
            } else {
                frame.src = src;
            }
        }
    }

    /**
     * Where the pane of `kind` was in the active workspace when it was last
     * shown there — a path, `/tasks?view=lists&list=7` — or null for its
     * start (`data-layout-src`). Kept per workspace and per device, beside the
     * divider positions, in localStorage; not on a pane page, which shows
     * whatever its own address says.
     */
    #paneState(kind) {
        if (false === this.constructor.STATE_KINDS.includes(kind) || "" !== this.pageValue) {
            return null;
        }

        return this.#paneStates()[this.#workspace().id]?.[kind] ?? null;
    }

    /**
     * Note where the active workspace's contacts and tasks are: when it is
     * left, and when the page goes. Read from the frame's `src`, which Turbo
     * sets as a navigation starts. Not on every frame load, which was how it
     * started: a load begun for one workspace can finish after a quick switch
     * to another, and was then put down as the other's.
     */
    #snapshotPaneStates() {
        if ("" !== this.pageValue) {
            return;
        }

        const shown = [...this.#kinds(), this.maxKind];

        this.constructor.STATE_KINDS.filter((kind) => shown.includes(kind)).forEach((kind) => {
            const frame = this.slots.get(kind)?.querySelector("turbo-frame");

            if (frame && false === frame.hasAttribute("data-layout-lazy")) {
                this.#keepPaneState(kind, frame.getAttribute("src"));
            }
        });
    }

    /**
     * Send the pane's frame to `wanted`. A remembered place can have gone — a
     * contact deleted since. Its address then answers 404, which Turbo meets
     * by leaving the frame as it was, stuck on an address that is not there;
     * or with a page that has no frame for the pane, which Turbo answers by
     * visiting that page whole, taking the mail with it. Either way the place
     * is forgotten and the pane goes to its start instead.
     */
    #restore(frame, kind, wanted, start) {
        if (wanted !== start) {
            const back = () => {
                frame.removeEventListener("turbo:before-fetch-response", answered);
                frame.removeEventListener("turbo:frame-missing", missing);
                this.#forgetPaneState(kind);
                queueMicrotask(() => frame.setAttribute("src", start));
            };
            const answered = (event) => {
                frame.removeEventListener("turbo:before-fetch-response", answered);

                if (false === event.detail.fetchResponse?.succeeded) {
                    back();
                }
            };
            const missing = (event) => {
                event.preventDefault();
                back();
            };

            frame.addEventListener("turbo:before-fetch-response", answered);
            frame.addEventListener("turbo:frame-missing", missing, { once: true });
            frame.addEventListener("turbo:frame-load", () => frame.removeEventListener("turbo:frame-missing", missing), { once: true });
        }

        frame.setAttribute("src", wanted);
    }

    #forgetPaneState(kind) {
        const states = this.#paneStates();

        delete states[this.#workspace().id]?.[kind];

        try {
            localStorage.setItem(this.constructor.STATE_STORE, JSON.stringify(states));
        } catch {
            // Nothing kept, nothing to forget.
        }
    }

    /** Note where the pane of `kind` now is, for the active workspace. */
    #keepPaneState(kind, src) {
        const start = this.slots.get(kind)?.dataset.layoutSrc;

        if ("" !== this.pageValue || !src || !start) {
            return;
        }

        const place = new URL(src, location.href);

        // Only the pane's own pages: a frame that ended up elsewhere is not a
        // place to come back to.
        if (place.origin !== location.origin || false === place.pathname.startsWith(new URL(start, location.href).pathname)) {
            return;
        }

        const states = this.#paneStates();
        const ids = new Set(this.doc.workspaces.map((workspace) => workspace.id));
        const id = this.#workspace().id;

        states[id] = { ...(states[id] ?? {}), [kind]: place.pathname + place.search };
        Object.keys(states).forEach((key) => ids.has(key) || delete states[key]);

        try {
            localStorage.setItem(this.constructor.STATE_STORE, JSON.stringify(states));
        } catch {
            // Private mode, or full: the pane just starts at its start.
        }
    }

    #paneStates() {
        try {
            const states = JSON.parse(localStorage.getItem(this.constructor.STATE_STORE) ?? "{}");

            return null !== states && "object" === typeof states ? states : {};
        } catch {
            return {};
        }
    }

    /**
     * Give the pane of `kind` at least `width` pixels, out of its row
     * neighbours' room above their own minimums. Only ever wider.
     */
    #widen(kind, width) {
        const found = this.#rowCellOf(kind);

        if (null === found || this.narrow.matches || null !== this.maxKind) {
            return;
        }

        const { split: row, index, cells } = found;
        const have = cells[index].getBoundingClientRect().width;

        if (have >= width) {
            return;
        }

        const widths = cells.map((cell) => cell.getBoundingClientRect().width);
        const total = widths.reduce((sum, value) => sum + value, 0);
        let need = width - have;

        widths.forEach((cellWidth, i) => {
            if (i === index || need <= 0) {
                return;
            }

            const spare = Math.max(0, cellWidth - this.#minSize(row.children[i], true));
            const take = Math.min(spare, need);
            widths[i] -= take;
            widths[index] += take;
            need -= take;
        });

        const share = row.sizes.reduce((sum, value) => sum + value, 0);
        row.sizes = widths.map((cellWidth) => share * cellWidth / total);
        cells.forEach((cell, i) => this.#grow(cell, row.sizes[i]));
        this.#foldShares();
        this.#rememberSizes(row);
    }

    /** The nearest row split above the pane of `kind`, its cells, and which cell holds the pane. */
    #rowCellOf(kind) {
        let el = this.slots.get(kind);

        while (el && el !== this.bodyTarget) {
            const cell = el.parentElement;

            if (cell?.classList.contains("layout-cell") && "row" === cell.parentElement?.dataset.dir) {
                const splitEl = cell.parentElement;
                const node = findSplit(this.#workspace().layout, splitEl.dataset.layoutSplit);
                const cells = [...splitEl.children].filter((child) => child.classList.contains("layout-cell"));

                return null === node ? null : { split: node, index: cells.indexOf(cell), cells };
            }

            el = cell;
        }

        return null;
    }

    /** How small a subtree can get across `row` (width) or down (height), dividers included. */
    #minSize(node, row) {
        if ("pane" === node.t) {
            return this.#slotMin(keyOf(node), row);
        }

        const mins = node.children.map((child) => this.#minSize(child, row));
        const along = (node.dir === "row") === row;

        return along ? mins.reduce((sum, value) => sum + value, 0) + this.constructor.DIVIDER * (mins.length - 1) : Math.max(...mins);
    }

    #slotMin(kind, row) {
        const slot = this.#slot(kind);

        // Folded away, it takes no room to leave (see app.css); edit mode
        // shows it, and there it needs its room like any other.
        if (null === this.editing && this.#isEmpty(kind)) {
            return 0;
        }

        return Number(row ? slot?.dataset.minW : slot?.dataset.minH) || 200;
    }

    #switchTo(index) {
        if (this.editing) {
            this.#toast(this.stringsValue.editFirst);

            return;
        }

        if (index < 0 || index >= this.doc.workspaces.length) {
            return;
        }

        // Where the workspace being left has its panes, before it is left.
        this.#snapshotPaneStates();

        // A pane page draws one pane and no workspace around it: the choice
        // is saved and the mail visited, which draws the workspace chosen.
        if ("" !== this.pageValue) {
            this.doc.active = index;
            this.#post().finally(() => Turbo.visit(this.inboxUrlValue));

            return;
        }

        // Other account groups or another sidebar (#783): what the server
        // narrows — the sidebar, the list, the counts, the calendars — is
        // drawn again from one stream, which does not wait for the save. The panes
        // themselves switch here as for any workspace, without a reload.
        const from = this.doc.workspaces[this.doc.active];
        const to = this.doc.workspaces[index];
        const redraw = this.#redraws(from, to);

        // What the new workspace shows, named before its panes are placed —
        // and its frames held, so none of them loads on its own with the old
        // scope while the one stream for all of them is on its way.
        const targets = redraw ? this.#redrawTargets(to) : [];
        const stream = redraw ? this.#redrawStream(to, targets, true) : null;
        const held = redraw ? this.#holdFrames(targets) : [];

        // The latest switch owns the frames it holds; an earlier one still
        // waiting for its stream sees it was overtaken (#applyRedraw).
        this._switches = (this._switches ?? 0) + 1;
        this._heldNow = held;

        this.doc.active = index;
        this.maxKind = this.#deviceMax();
        this.focusKind = this.#kinds()[0];
        this.tabKind = this.#kinds().includes("list") ? "list" : this.focusKind;
        this.#closePopover();
        this.#commit();

        if (redraw) {
            this._lastRedraw = this._switches;
            this.#applyRedraw(to, targets, stream, held, this.#post(), this._switches);
        } else {
            window.setTimeout(() => this.#pollNews(), 400);
        }
    }

    /** Whether going from one workspace to the other changes what the server narrows (#783). */
    #redraws(from, to) {
        return JSON.stringify(from.groups ?? null) !== JSON.stringify(to.groups ?? null) || sidebarOf(from) !== sidebarOf(to);
    }

    /**
     * The frames a switch to `workspace` draws again, each with where it will
     * point (#783): both sidebar frames, the mail list where the page is on a
     * list, and its calendar, tasks and Happening soon panes — where each was
     * left in that workspace (#paneState), else where it is, else where it
     * starts. The same answer before the switch (a hovered tab) as during it,
     * so what was fetched ahead is what the click asks for.
     *
     * @return {Array<[string, string]>} frame id and path
     */
    #redrawTargets(workspace) {
        const targets = [];
        const path = (url) => {
            const parsed = new URL(url, window.location.href);

            return parsed.pathname + parsed.search;
        };

        if (this.hasSidebarUrlValue) {
            [["workspace-sidebar", "0"], ["workspace-sidebar-drawer", "1"]].forEach(([id, drawer]) => {
                if (document.getElementById(id)) {
                    targets.push([id, `${this.sidebarUrlValue}?drawer=${drawer}`]);
                }
            });
        }

        if (document.getElementById("inbox-list-frame") && /^\/mail\/(?!message\/|thread\/)/.test(window.location.pathname)) {
            targets.push(["inbox-list-frame", window.location.pathname + window.location.search]);
        }

        const states = this.#paneStates()[workspace.id] ?? {};

        for (const key of leaves(workspace.layout)) {
            if (false === ["calendar", "tasks", "insights"].includes(kindOf(key))) {
                continue;
            }

            const slot = this.slots.get(key);
            const frame = slot?.querySelector("turbo-frame");
            const placed = frame && false === frame.hasAttribute("data-layout-lazy") ? frame.getAttribute("src") : null;
            const url = (this.constructor.STATE_KINDS.includes(key) ? states[key] : null) ?? placed ?? slot?.dataset.layoutSrc;

            if (frame?.id && url) {
                targets.push([frame.id, path(url)]);
            }
        }

        return targets;
    }

    /**
     * The one stream that fills those frames (WorkspaceRedrawController),
     * asked for once: a hovered tab's ask is kept a little while for its
     * click, and `take` is the click, which uses it up.
     */
    #redrawStream(workspace, targets, take = false) {
        const query = targets.map(([id, url]) => `f[]=${encodeURIComponent(`${id} ${url}`)}`).join("&");
        const key = `${workspace.id}?${query}`;

        this._redraws ??= new Map();

        const kept = this._redraws.get(key);
        let stream = kept && Date.now() - kept.at < this.constructor.REDRAW_KEPT ? kept.stream : null;

        if (null === stream) {
            stream = fetch(`${this.redrawUrlValue.replace("__ID__", encodeURIComponent(workspace.id))}?${query}`, {
                headers: { Accept: "text/vnd.turbo-stream.html" },
                credentials: "same-origin",
            }).then((response) => {
                // A redirect to the sign-in page answers 200 with a page, not
                // a stream: as failed as an error, and drawn the slow way.
                const streamed = String(response.headers.get("Content-Type")).includes("turbo-stream");

                return response.ok && streamed ? response.text() : Promise.reject(new Error(String(response.status)));
            });

            // Whether it has landed, which #applyRedraw reads: an answer
            // fetched ahead is drawn at once, with nothing dimmed first.
            stream.settled = false;
            stream.then(() => { stream.settled = true; }, () => { stream.settled = true; });

            this._redraws.set(key, { at: Date.now(), stream });
            stream.catch(() => this._redraws?.delete(key));
        }

        if (take) {
            this._redraws.delete(key);
        }

        return stream;
    }

    /**
     * Hold the panes a stream will fill: disabled, a frame loads nothing and
     * drops a load under way, so no answer for the old scope lands over the
     * new one. The sidebar and the list do not load by themselves on a switch.
     */
    #holdFrames(targets) {
        return targets
            .map(([id, url]) => [document.getElementById(id), url])
            .filter(([frame]) => frame && frame.closest("[data-layout-pane]") && "inbox-list-frame" !== frame.id)
            .map(([frame, url]) => {
                frame.disabled = true;

                // Pointed where the stream draws it from, which a disabled
                // frame does not load: a frame drawn by a stream otherwise has
                // no address to be loaded again from.
                frame.src = url;

                return frame;
            });
    }

    /**
     * Put the new workspace's frames on screen at once (#783). The scoped
     * parts go faint straight away, so nothing old reads as the new
     * workspace's; the stream is rendered by Turbo in one go; then the held
     * panes are let go as loaded. What the stream does not bring — it failed,
     * a frame's answer was left out, the list moved on meanwhile — is loaded
     * again the slow way, once the switch is saved.
     *
     * `saved` is the switch's save, `ticket` which switch this is: one
     * overtaken by a later switch draws nothing.
     */
    async #applyRedraw(workspace, targets, stream, held, saved, ticket) {
        const release = (frames) => frames.forEach((frame) => { frame.disabled = false; });

        // Let go without loading (complete), for a reload to load once.
        const settle = (frames) => {
            frames.forEach((frame) => frame.setAttribute("complete", ""));
            release(frames);
        };
        const listAt = window.location.pathname + window.location.search;

        // Dimmed in the same frame the new layout is drawn in (#switchTo
        // commits it just before), so the old content never shows at full
        // strength in the new arrangement. Not for an answer already here
        // (a hovered tab's): that is drawn before the next frame anyway.
        if (true !== stream.settled) {
            this.#markStale(true);
        }

        let html = null;

        try {
            html = await stream;
        } catch {
            html = null;
        }

        // Switched again meanwhile. The later switch holds and draws its own
        // frames; the ones only this switch held are let go and loaded again
        // once the later choice is saved, which is what they will read.
        if (ticket !== this._switches) {
            // By one that draws nothing itself (same scope as this one's
            // target): everything is loaded again the slow way.
            if (ticket === this._lastRedraw) {
                await this.#post();
                settle(held);
                this.#markStale(false);
                this.#redrawScoped();

                return;
            }

            const mine = held.filter((frame) => false === (this._heldNow ?? []).includes(frame));

            await this.#post();
            settle(mine);
            mine.forEach((frame) => redrawFrame(frame));

            return;
        }

        const template = document.createElement("template");
        template.innerHTML = html ?? "";

        // The list clicked away from while the stream was on its way keeps
        // where it went; it is loaded again below rather than put back.
        const listMoved = listAt !== window.location.pathname + window.location.search;
        const elements = [...template.content.querySelectorAll("turbo-stream")]
            .filter((element) => false === (listMoved && "inbox-list-frame" === element.getAttribute("target")));

        if (0 === elements.length && false === listMoved) {
            await saved;
            settle(held);
            this.#markStale(false);
            this.#redrawScoped();

            return;
        }

        document.documentElement.append(...elements);
        await Promise.all(elements.map((element) => element.render?.().catch(() => {})));

        // The rail comes or goes with its new contents, in the same frame.
        this.#showRail(workspace);

        const drawn = new Set(elements.map((element) => element.getAttribute("target")));
        const missing = targets.map(([id]) => id).filter((id) => false === drawn.has(id));

        // Filled, so Turbo should not load them again for being shown: marked
        // complete, and eager, since a lazy frame Turbo never loaded itself
        // would otherwise ignore the next link clicked inside it.
        held.filter((frame) => drawn.has(frame.id)).forEach((frame) => {
            frame.setAttribute("complete", "");
            frame.setAttribute("loading", "eager");
        });
        release(held.filter((frame) => drawn.has(frame.id)));

        // Calendars and task lists parked by this workspace, drawn for the
        // last one: loaded again, as before.
        this.element.querySelectorAll("[data-layout-pane] turbo-frame[complete]").forEach((frame) => {
            if (false === drawn.has(frame.id) && false === missing.includes(frame.id) && (frame.id.startsWith("calendar-pane-frame") || "tasks-pane-frame" === frame.id)) {
                frame.reload();
            }
        });

        // What a frame load would have done: a calendar widens for its view.
        held.filter((frame) => drawn.has(frame.id)).forEach((frame) => this.frameLoaded({ target: frame }));

        document.getElementById("search-shell")?.setAttribute("data-mail--search-space-value", null == workspace.groups ? "" : workspace.name);
        this.#markStale(false);

        // Left out of the stream: loaded once the switch is saved, which is
        // what they read; a held pane is let go only then.
        if (missing.length > 0) {
            saved.finally(() => {
                settle(held.filter((frame) => missing.includes(frame.id)));
                this.#reloadFrames(missing);
            });
        }

        this.#pollNews();
    }

    /** Frames by id loaded again where they point: a sidebar from its own URL, the list from the page's. */
    #reloadFrames(ids) {
        ids.forEach((id) => {
            const frame = document.getElementById(id);

            if (null === frame) {
                return;
            }

            if (id.startsWith("workspace-sidebar") && this.hasSidebarUrlValue) {
                frame.src = `${this.sidebarUrlValue}?drawer=${"workspace-sidebar-drawer" === id ? 1 : 0}&_=${Date.now()}`;
            } else if ("inbox-list-frame" === id && !frame.src) {
                frame.src = window.location.pathname + window.location.search;
            } else if (frame.src) {
                frame.reload();
            }
        });
    }

    /**
     * The sidebar's rail and the burger, there or not as the workspace has a
     * sidebar or none (#783). The panes take the room the rail leaves or give
     * it back, so they are told the row changed, as after any rearrangement.
     */
    #showRail(workspace) {
        const none = null === sidebarOf(workspace);
        const rails = [...document.querySelectorAll(".sidebar-boundary")];
        const changed = rails.some((rail) => rail.hasAttribute("data-no-sidebar") !== none);

        rails.forEach((rail) => rail.toggleAttribute("data-no-sidebar", none));

        const burger = document.querySelector("[data-ui--sidebar-drawer-target='burger']");
        burger?.classList.toggle("invisible", none);
        burger?.toggleAttribute("aria-hidden", none);

        if (changed) {
            document.dispatchEvent(new CustomEvent("layout:changed"));
            window.dispatchEvent(new CustomEvent("side-pane:changed"));
            window.dispatchEvent(new Event("resize"));
        }
    }

    /** The scoped parts faint while the new workspace's are on their way. */
    #markStale(stale) {
        document.documentElement.toggleAttribute("data-workspace-redrawing", stale);
    }

    /**
     * Draw again what the workspace's groups and sidebar decide (#783), in
     * place: the sidebar's frames (rail and drawer), the mail list, every
     * pane frame that has loaded, and what the top bar knows of the scope.
     * Called once the workspace on screen is saved, which is what the server
     * reads to narrow them.
     */
    #redrawScoped() {
        const workspace = this.#workspace();

        this.#showRail(workspace);

        [["workspace-sidebar", "0"], ["workspace-sidebar-drawer", "1"]].forEach(([id, drawer]) => {
            const frame = document.getElementById(id);

            if (frame && this.hasSidebarUrlValue) {
                frame.src = `${this.sidebarUrlValue}?drawer=${drawer}&_=${Date.now()}`;
            }
        });

        const list = document.getElementById("inbox-list-frame");

        if (list && !list.src) {
            list.src = window.location.pathname + window.location.search;
        }

        this.element.querySelectorAll("[data-layout-pane] turbo-frame[src]").forEach((frame) => redrawFrame(frame));

        document.getElementById("search-shell")?.setAttribute("data-mail--search-space-value", null == workspace.groups ? "" : workspace.name);

        this.#pollNews();
    }

    /**
     * A row of a sidebar of the user's own that opens a pane, not the mail
     * list (#783): a calendar or a task list. It opens in the workspace's
     * target for that kind, else the first pane of it. A workspace with none
     * either switches to one that has one — whose accounts include the row's,
     * when one does — or adds the pane at the right-hand edge, as it says.
     */
    openFromSidebar({ params: { kind, src, account, calendar, home } }) {
        src = src || undefined;
        const workspace = this.#workspace();
        const keys = this.#kinds().filter((key) => kindOf(key) === kind);

        if (0 === keys.length) {
            if ("edge" === (workspace.missing ?? "switch")) {
                this.#openByName(kind, src);

                return;
            }

            const owner = Number(account) || null;
            const has = (other) => other !== workspace && JSON.stringify(other.layout).includes(`"${kind}`);
            // A local calendar fits the workspace it was placed in (#783).
            const fits = (other) => (home ? other.id === home : null === owner || this.#shows(other, owner));
            const index = this.doc.workspaces.findIndex((other) => has(other) && fits(other));
            const fallback = this.doc.workspaces.findIndex((other) => has(other));
            const chosen = -1 !== index ? index : fallback;

            if (-1 === chosen) {
                this.#openByName(kind, src);

                return;
            }

            sessionStorage.setItem("plmail.openAfterSwitch", JSON.stringify({ kind, src }));
            this._switchedBy = "spark";
            this.#switchTo(chosen);
            this.#openAfterSwitch();

            return;
        }

        const wanted = workspace.targets?.[kind];
        const key = keys.includes(wanted) ? wanted : keys[0];
        const frame = this.#slot(key)?.querySelector("turbo-frame");

        // A calendar row narrows the pane to that calendar; the same row again,
        // on a pane already narrowed to it, shows them all (#783). The pane's
        // own address is its key's: the first is bare, the others say ?pane=.
        if ("calendar" === kind && calendar && src) {
            const url = new URL(src, location.href);
            const paneId = key.includes("~") ? key.split("~")[1] : null;
            const shown = frame?.querySelector(`[data-pane-only="${calendar}"]`);

            if (null !== paneId) {
                url.searchParams.set("pane", paneId);
            }

            url.searchParams.set("only", shown ? "all" : String(calendar));
            src = url.pathname + url.search;
        }

        if (null !== this.maxKind && key !== this.maxKind) {
            this.#setMax(null);
        }

        this.#reveal(key);

        if (frame && src) {
            if (new URL(src, location.href).href === frame.src) {
                frame.reload();
            } else {
                frame.src = src;
            }
        }

        this.focusKind = key;
        this.#flagFocus(key);
    }

    /**
     * What a sidebar row asked for before its workspace switch, opened once
     * the workspace it switched to is on screen — now, or after the reload a
     * switch to other accounts makes (connect() calls this too).
     */
    #openAfterSwitch() {
        const pending = sessionStorage.getItem("plmail.openAfterSwitch");

        if (null === pending) {
            return;
        }

        const { kind, src } = JSON.parse(pending);

        if (false === this.#kinds().some((key) => kindOf(key) === kind)) {
            return;
        }

        sessionStorage.removeItem("plmail.openAfterSwitch");
        this.#openByName(kind, src);
    }

    /**
     * Where a conversation from a search result opens (#783): here, when this
     * workspace has a mail list and shows its account; otherwise the first
     * workspace with a list that names the account, else the first with a
     * list over every account. The choice is saved and the conversation
     * visited — a whole page, since the accounts change what everything shows.
     */
    #openMailFor(event) {
        const { url, account } = event.detail;
        const hasList = (workspace) => JSON.stringify(workspace.layout).includes('"kind":"list"');
        const shows = (workspace) => this.#shows(workspace, account);

        if (this.editing || "" !== this.pageValue || (hasList(this.#workspace()) && shows(this.#workspace()))) {
            return;
        }

        const named = this.doc.workspaces.findIndex((workspace) => hasList(workspace) && null != workspace.groups && this.#shows(workspace, account));
        const index = -1 !== named ? named : this.doc.workspaces.findIndex((workspace) => hasList(workspace) && null == workspace.groups);

        if (-1 === index || index === this.doc.active) {
            return;
        }

        event.preventDefault();
        this.#snapshotPaneStates();
        this.doc.active = index;
        this._switchedBy = "spark";
        this.#drawWorkspaceTabs();
        this.#post().finally(() => Turbo.visit(url));
    }

    /**
     * Whether a workspace shows an account: every workspace over all
     * accounts does, a scoped one when one of its groups holds it (#783).
     * The groups' accounts come from the server (groupsValue).
     */
    #shows(workspace, account) {
        if (null == workspace.groups) {
            return true;
        }

        return workspace.groups.some((group) => (this.groupsValue?.[group] ?? []).includes(account));
    }

    /**
     * Ask again at the moment the server named (unix seconds): the next event
     * or task coming within the hour, or midnight. Capped, because a timer
     * set days ahead does not survive a laptop's sleep reliably — waking
     * brings the page back into view, which asks anyway.
     */
    #scheduleNews(next) {
        clearTimeout(this._newsTimer);

        if (!next) {
            return;
        }

        const wait = Math.min(Math.max(next * 1000 - Date.now(), 1000), 6 * 60 * 60 * 1000);
        this._newsTimer = window.setTimeout(() => this.#pollNews(), wait);
    }

    /** The other workspaces' "new" counts and the Happening soon dot (#783). */
    async #pollNews() {
        if (false === this.hasNewsUrlValue || "" === this.newsUrlValue || document.hidden) {
            return;
        }

        try {
            const response = await fetch(this.newsUrlValue, {
                method: "POST",
                headers: { "X-CSRF-Token": this.tokenValue, "X-Requested-With": "fetch" },
            });

            if (false === response.ok) {
                return;
            }

            const { tabs, soon, next } = await response.json();

            this.news = tabs;
            this.#scheduleNews(next);
            this.#drawWorkspaceTabs();
            document.querySelectorAll("[data-layout-soon]").forEach((dot) => { dot.hidden = !soon; });
        } catch {
            // The next poll tries again; a count is not worth a toast.
        }
    }

    #newName() {
        const taken = new Set(this.doc.workspaces.map((workspace) => workspace.name));
        let n = this.doc.workspaces.length + 1;

        while (taken.has(this.stringsValue.newName.replace("%n%", n))) {
            n++;
        }

        return this.stringsValue.newName.replace("%n%", n);
    }

    #renameSplits(node) {
        if ("split" === node.t) {
            node.id = newId("s");
            node.children.forEach((child) => this.#renameSplits(child));
        }
    }

    #shapeTree() {
        const { shape, kinds } = this.shapePick;

        return normalise(this.constructor.SHAPES[shape].build(kinds.map((kind) => ({ t: "pane", kind }))));
    }

    // ── Private: drawing ──────────────────────────────────────────────────

    /** Save, then draw. Every change ends here. */
    #commit() {
        this.#ownCalendars(this.#workspace());
        this.#render();
        this.#drawWorkspaceTabs();
        this.#save();
    }

    /**
     * Draw the active workspace: build the splits and cells, move every pane
     * into its cell (or the park), and throw away the old splits, which by
     * then hold no panes.
     */
    #render() {
        this.#settleMessageIn(this.#workspace());

        const layout = this.#workspace().layout;
        const old = [...this.bodyTarget.children];
        const built = this.#build(layout);

        // Full width on a pane the workspace does not show: borrowed for as
        // long as it is at full width, in a cell of its own.
        if (null !== this.maxKind && false === leaves(layout).includes(this.maxKind)) {
            const cell = document.createElement("div");
            cell.className = "layout-cell";
            cell.setAttribute("data-layout-borrowed", "");
            cell.append(this.#slot(this.maxKind));
            this.bodyTarget.append(built, cell);
        } else {
            this.bodyTarget.append(built);
        }

        const shown = new Set(leaves(layout));

        if (null !== this.maxKind) {
            shown.add(this.maxKind);
        }

        // Parked before the old splits go, or a pane that left the workspace
        // would go with the split it was still in.
        this.slots.forEach((slot, kind) => {
            if (false === shown.has(kind) && slot.parentElement !== this.parkTarget) {
                this.parkTarget.append(slot);
            }
        });

        // What is left of the old tree holds no panes now. A pane that WAS the
        // old tree — a workspace of one — has been moved into a new cell, and
        // must not be taken with it.
        old.forEach((el) => {
            if (el !== built && false === el.hasAttribute("data-layout-pane")) {
                el.remove();
            }
        });

        this.#arrange();

        if (this.editing) {
            this.#decorate();
        }
    }

    #build(node) {
        if ("pane" === node.t) {
            return this.#slot(keyOf(node));
        }

        const sizes = this.#sizesFor(node);
        const el = document.createElement("div");
        el.className = "layout-split";
        el.dataset.layoutSplit = node.id;
        el.dataset.dir = node.dir;

        node.children.forEach((child, i) => {
            if (i > 0) {
                el.append(this.#divider(node));
            }

            const cell = document.createElement("div");
            cell.className = "layout-cell";
            this.#grow(cell, sizes[i]);
            cell.append(this.#build(child));
            el.append(cell);
        });

        return el;
    }

    #divider(node) {
        const divider = document.createElement("div");
        divider.className = "layout-divider";
        divider.setAttribute("role", "separator");
        divider.setAttribute("tabindex", "0");
        divider.setAttribute("aria-orientation", "row" === node.dir ? "vertical" : "horizontal");
        divider.setAttribute("aria-label", this.stringsValue.divider);
        divider.setAttribute("title", this.stringsValue.dividerHint);
        divider.dataset.action = "pointerdown->layout--workspace#startResize keydown->layout--workspace#nudge dblclick->layout--workspace#evenOut";

        return divider;
    }

    /**
     * Everything that follows from the layout without rebuilding it: which pane
     * is at full width, where the open message lives, the tab strip, the lazy
     * frames of panes that just came on screen. Run on connect too, where the
     * server drew the tree and this only settles what the server could not
     * know — the window's width.
     */
    #arrange() {
        const present = this.#kinds();
        const narrow = this.narrow.matches;

        this.slots.forEach((slot, kind) => slot.toggleAttribute("data-maxed", kind === this.maxKind));
        this.rootTarget.toggleAttribute("data-layout-max", null !== this.maxKind);

        if (null === this.maxKind) {
            delete this.rootTarget.dataset.layoutMax;
        } else {
            this.rootTarget.dataset.layoutMax = this.maxKind;
        }

        // Below lg: one pane at a time. The message is never a tab, and a
        // pane with nothing to show (data-pane-empty) is not one until it has.
        const tabs = present.filter((kind) => "message" !== kind && false === this.#isEmpty(kind));

        if (false === tabs.includes(this.tabKind)) {
            this.tabKind = tabs[0] ?? present[0];
        }

        const current = this.pageValue || (null !== this.maxKind && false === present.includes(this.maxKind) ? this.maxKind : this.tabKind);
        this.slots.forEach((slot, kind) => slot.toggleAttribute("data-tab-current", kind === current));
        this.#drawPaneTabs(tabs, current);

        this.#placeReading(present.includes("message") && false === narrow && "list" !== this.maxKind, this.#hostOnScreen());

        // A pane that has just come on screen fetches what it shows: the
        // server parks an empty lazy frame for every pane it did not draw. A
        // pane this workspace left somewhere (#paneState) goes back there.
        for (const kind of [...present, this.maxKind]) {
            const slot = this.slots.get(kind);
            const frame = slot?.querySelector("turbo-frame");
            const wanted = this.#paneState(kind) ?? slot?.dataset.layoutSrc;

            if (!frame || !wanted) {
                continue;
            }

            if (frame.hasAttribute("data-layout-lazy")) {
                frame.removeAttribute("data-layout-lazy");
                this.#restore(frame, kind, wanted, slot.dataset.layoutSrc);
            } else if (this.constructor.STATE_KINDS.includes(kind) && samePlace(frame.getAttribute("src") ?? slot.dataset.layoutSrc, wanted) === false) {
                this.#restore(frame, kind, wanted, slot.dataset.layoutSrc);
            }
        }

        // What each pane is on this device, its bar, and the buttons and
        // sidebar rows that show and hide it. A parked pane is open: it is
        // another workspace's business what it is there.
        this.slots.forEach((slot, key) => {
            const state = present.includes(key) ? this.#state(key) : "open";

            if (slot.dataset.paneState !== state) {
                slot.dataset.paneState = state;
            }

            slot.toggleAttribute("data-pane-bare", false === this.#showsHeader(key));
            this.#drawBar(slot, key);
        });
        this.#drawToggles();

        this.#foldShares();

        document.dispatchEvent(new CustomEvent("layout:changed"));
        window.dispatchEvent(new CustomEvent("side-pane:changed"));
    }

    /**
     * A cell's share of its split: kept in `data-share` and drawn as its
     * flex-grow. Kept apart from the flex-grow because #foldShares may draw
     * something else there for a while.
     */
    #grow(cell, share) {
        cell.dataset.share = String(share);
        cell.style.flexGrow = share.toFixed(4);
    }

    /**
     * The shares of a split with a folded pane in it (data-pane-empty, a
     * hidden one, or a minimised one at its bar's fixed size; see app.css),
     * drawn so the cells left on screen still fill it.
     *
     * The shares add up to one, and a flex container whose grows add up to
     * less than one hands out only that fraction of its room: fold a pane
     * with a fifth and the panes beside it filled four fifths, with nothing
     * after them. So the open cells are drawn at their shares over what is
     * still open, which keeps their proportions to each other. Only drawn:
     * the shares themselves (data-share, the layout, the device's cookie)
     * are untouched, so the pane opens again at the size it had. Not in edit
     * mode, which shows the folded pane at its share.
     */
    #foldShares() {
        const root = this.bodyTarget.querySelector(":scope > .layout-split");

        if (root) {
            this.#foldSplit(root);
        }
    }

    /**
     * One split of #foldShares, deepest first, and what the split as a whole
     * is to its own parent: "open" while any pane in it is, "min" when every
     * pane left in it is a bar, "folded" when none is left at all. A split of
     * bars is drawn at its bars' size, and a split of nothing folds away with
     * the divider beside it, as a single pane would (`data-cell-state`, see
     * app.css) — or a column of minimised panes would keep its whole share,
     * blank under its bars.
     */
    #foldSplit(el) {
        const children = [...el.children];
        const cells = children.filter((child) => child.classList.contains("layout-cell"));
        const states = cells.map((cell) => {
            const inner = cell.firstElementChild;
            let state = "open";

            if (inner?.classList.contains("layout-split")) {
                state = this.#foldSplit(inner);
            } else if (inner?.matches('[data-pane-empty], [data-pane-state="hidden"]')) {
                state = "folded";
            } else if (inner?.matches('[data-pane-state="min"]')) {
                state = "min";
            }

            // In edit mode every pane is shown at its share, and a pane at
            // full width is drawn wherever it is.
            if (null !== this.editing || null !== cell.querySelector("[data-maxed]")) {
                state = "open";
            }

            if (inner?.classList.contains("layout-split") && "open" !== state) {
                cell.dataset.cellState = state;
            } else {
                delete cell.dataset.cellState;
            }

            return state;
        });

        // A cell sized to what it holds (#fits) grows by nothing, so it is
        // left out of what the open cells' shares are scaled over, as a
        // folded one is: the room it leaves goes to the rest.
        const fits = this.#fits(el, cells, states);
        const shares = cells.map((cell) => Number(cell.dataset.share ?? parseFloat(cell.style.flexGrow)) || 0);
        const open = shares.reduce((sum, share, i) => ("open" === states[i] && false === fits[i] ? sum + share : sum), 0);
        const scale = (states.some((state) => "open" !== state) || fits.includes(true)) && open > 0 ? 1 / open : 1;

        cells.forEach((cell, i) => {
            cell.style.flexGrow = ("open" === states[i] ? shares[i] * scale : shares[i]).toFixed(4);
        });

        // A divider stands only between two cells still on screen.
        let seen = false;

        children.forEach((child) => {
            if (child.classList.contains("layout-divider")) {
                child.toggleAttribute("data-divider-folded", true);
            } else if (child.classList.contains("layout-cell") && "folded" !== states[cells.indexOf(child)]) {
                const before = child.previousElementSibling;

                if (seen && before?.classList.contains("layout-divider")) {
                    before.removeAttribute("data-divider-folded");
                }

                seen = true;
            }
        });

        // The ceiling of each pane sized to what it holds: its share of what
        // the split has left once the dividers still standing are taken out.
        const gutters = children.filter((child) => child.classList.contains("layout-divider") && false === child.hasAttribute("data-divider-folded")).length;

        cells.forEach((cell, i) => {
            if (fits[i]) {
                cell.toggleAttribute("data-cell-fit", true);
                cell.style.setProperty("--fit-max", `calc((100% - ${gutters} * var(--spacing-gutter)) * ${(shares[i] / (open + shares[i])).toFixed(4)})`);
            } else {
                cell.removeAttribute("data-cell-fit");
                cell.style.removeProperty("--fit-max");
            }
        });

        if (states.every((state) => "folded" === state)) {
            return "folded";
        }

        return states.every((state) => "folded" === state || "min" === state) ? "min" : "open";
    }

    /**
     * Which cells of a split are drawn at the height of what their pane holds,
     * with their share as the ceiling rather than the size (#1176): a pane
     * marked `data-pane-fit` (Happening soon), open, in a column, beside at
     * least one other open cell to take the room it leaves. Across a row its
     * height is the row's whatever it holds, and alone among bars the room it
     * left would stand empty under it. Not in edit mode, where every pane is
     * shown at its share to be sized, and not at full width.
     */
    #fits(split, cells, states) {
        const column = "col" === split.dataset.dir && null === this.editing && null === this.maxKind;

        return cells.map((cell, i) => column
            && "open" === states[i]
            && true === cell.firstElementChild?.matches("[data-pane-fit]")
            && states.some((state, j) => j !== i && "open" === state && false === cells[j].firstElementChild?.matches("[data-pane-fit]")));
    }

    /**
     * The open message's element goes where the message is read: its own pane
     * beside the list, the pane it opens over (#997), or the list's card,
     * where it takes the list's place. `data-reading-open` follows it, because
     * mail--mail-pane keeps it on whichever card holds the message (its
     * _setOpen()). `data-message-beside` says the list stays on screen —
     * mail--mail-pane asks it (_besideList) — which it does in both of the
     * first two.
     */
    #placeReading(beside, host = null) {
        const reading = this.element.querySelector("[data-mail--mail-pane-target='reading']");
        const at = beside ? "message" : (host ?? "list");
        const card = this.slots.get(at)?.querySelector(":scope > .layout-card");

        this.rootTarget.toggleAttribute("data-message-beside", "list" !== at);
        this.rootTarget.toggleAttribute("data-message-bare", null !== host && false === this.#workspace().messageBar);
        this.slots.forEach((slot, key) => slot.toggleAttribute("data-message-host", key === host && false === beside));

        if (null === reading || undefined === card || null === card || reading.parentElement === card) {
            return;
        }

        const open = reading.parentElement.hasAttribute("data-reading-open");
        reading.parentElement.removeAttribute("data-reading-open");

        if ("list" === at) {
            card.append(reading);
        } else {
            card.prepend(reading);
        }

        card.toggleAttribute("data-reading-open", open);
    }

    #drawPaneTabs(tabs, current) {
        const nav = this.paneTabsTarget;
        nav.hidden = tabs.length < 2;
        nav.replaceChildren(...tabs.map((kind) => {
            const button = document.createElement("button");
            button.type = "button";
            button.className = "layout-tab";
            button.dataset.action = "layout--workspace#tab";
            button.setAttribute("data-layout--workspace-kind-param", kind);
            button.setAttribute("aria-pressed", kind === current ? "true" : "false");
            button.append(this.#icon(kind), document.createTextNode(this.#name(kind)));

            // How many things a pane that comes and goes has to say.
            const count = this.slots.get(kind)?.dataset.paneCount;

            if (count && "0" !== count) {
                const badge = document.createElement("span");
                badge.className = "layout-tab-badge";
                badge.textContent = count;
                button.append(badge);
            }

            return button;
        }));
    }

    #drawWorkspaceTabs() {
        if (false === this.hasWorkspaceTabsTarget) {
            return;
        }

        const thumb = this.workspaceTabsTarget.querySelector("[data-workspace-thumb]");
        // getAttribute, not dataset: the double dash in the Stimulus param's
        // name has no camelCase dataset key, so it read undefined and no
        // switch ever slid.
        const before = this.workspaceTabsTarget.querySelector("[aria-pressed='true']")?.getAttribute("data-layout--workspace-index-param") ?? undefined;

        // Everything but the highlight goes. The highlight stays in place: it
        // carries the switch's glow, and taking it out and back in restarts a
        // running animation — a "new" count landing just after a switch drew
        // the tabs again and played the glow twice.
        [...this.workspaceTabsTarget.children].forEach((child) => {
            if (child !== thumb) {
                child.remove();
            }
        });

        this.workspaceTabsTarget.append(...this.doc.workspaces.map((workspace, index) => {
            const button = document.createElement("button");
            const name = document.createElement("span");
            button.type = "button";
            button.className = "workspace-tab";
            button.dataset.action = "layout--workspace#switch pointerenter->layout--workspace#prefetch focus->layout--workspace#prefetch pointerleave->layout--workspace#cancelPrefetch";
            button.setAttribute("data-layout--workspace-index-param", String(index));
            button.setAttribute("aria-pressed", index === this.doc.active ? "true" : "false");
            name.className = "truncate";
            name.textContent = workspace.name;
            button.append(name);

            // Its "new" count, or a dot for something about to happen (#783).
            const news = index === this.doc.active ? null : (this.news?.[workspace.id] ?? null);

            if (news && news.count > 0) {
                const pill = document.createElement("span");
                pill.className = "workspace-new";
                pill.textContent = news.count > 99 ? "99+" : String(news.count);
                pill.title = (this.stringsValue.newCount ?? "%count%").replace("%count%", String(news.count));
                button.append(pill);
            } else if (news && news.soon) {
                const dot = document.createElement("span");
                dot.className = "workspace-soon";
                dot.title = this.stringsValue.soon ?? "";
                button.append(dot);
            }

            return button;
        }));

        // Slides only when the active tab changed; a rename or a new tab
        // just puts it where it belongs.
        const switched = undefined !== before && String(this.doc.active) !== before;

        this.#placeThumb(switched);

        if (switched) {
            this.#glow(this._switchedBy ?? "bloom");
        }

        this._switchedBy = null;
        this.#fitTabs();
    }

    /**
     * The tabs as long as they fit (#783): every tab at least TAB_MIN wide.
     * Below that the strip folds to the active tab and a "more" tab of the
     * same look, which opens the others as a list and carries their new
     * counts. Measured against the room the bar leaves the strip — the bar's
     * width less its fixed controls and the search field's smallest size —
     * so folding does not itself make room and unfold it again.
     */
    #fitTabs() {
        if (false === this.hasWorkspaceTabsTarget) {
            return;
        }

        const nav = this.workspaceTabsTarget;
        const bar = nav.parentElement;
        const count = this.doc.workspaces.length;

        if (null === bar || count < 2) {
            nav.removeAttribute("data-folded");

            return;
        }

        const style = getComputedStyle(bar);
        const gap = parseFloat(style.columnGap) || 0;
        let fixed = parseFloat(style.paddingLeft) + parseFloat(style.paddingRight);

        [...bar.children].forEach((child) => {
            if (child === nav || child.offsetParent === null || "absolute" === getComputedStyle(child).position) {
                return;
            }

            const grows = parseFloat(getComputedStyle(child).flexGrow) > 0;
            fixed += (grows ? this.constructor.SEARCH_MIN : child.offsetWidth) + gap;
        });

        const room = bar.clientWidth - fixed;
        const folded = room < count * this.constructor.TAB_MIN + 6 + (count - 1) * 2;

        nav.toggleAttribute("data-folded", folded);
        this.#drawFoldedMenu(folded);
    }

    /** The "more" tab and its list, when the strip is folded. */
    #drawFoldedMenu(folded) {
        const nav = this.workspaceTabsTarget;

        nav.querySelector("[data-workspace-more]")?.remove();
        nav.querySelector("[data-workspace-more-list]")?.remove();

        if (false === folded) {
            return;
        }

        const more = document.createElement("button");
        more.type = "button";
        more.className = "workspace-tab workspace-more";
        more.setAttribute("data-workspace-more", "");
        more.setAttribute("aria-haspopup", "true");
        more.setAttribute("aria-expanded", "false");
        more.setAttribute("aria-label", this.stringsValue.moreWorkspaces ?? "");
        more.innerHTML = '<i class="fa-solid fa-chevron-down text-[10px]" aria-hidden="true"></i>';

        const waiting = this.doc.workspaces.reduce((sum, workspace, index) => sum + (index === this.doc.active ? 0 : (this.news?.[workspace.id]?.count ?? 0)), 0);
        const soon = this.doc.workspaces.some((workspace, index) => index !== this.doc.active && this.news?.[workspace.id]?.soon);

        if (waiting > 0 || soon) {
            const mark = document.createElement("span");
            mark.className = waiting > 0 ? "workspace-new" : "workspace-soon";
            mark.textContent = waiting > 0 ? (waiting > 99 ? "99+" : String(waiting)) : "";
            more.append(mark);
        }

        const list = document.createElement("div");
        list.className = "workspace-more-list";
        list.setAttribute("data-workspace-more-list", "");
        list.hidden = true;

        nav.querySelectorAll(".workspace-tab:not([data-workspace-more])").forEach((tab) => {
            const copy = tab.cloneNode(true);
            copy.classList.add("workspace-tab-listed");
            copy.addEventListener("click", () => { list.hidden = true; more.setAttribute("aria-expanded", "false"); });
            list.append(copy);
        });

        more.addEventListener("click", (event) => {
            event.stopPropagation();
            list.hidden = !list.hidden;
            more.setAttribute("aria-expanded", list.hidden ? "false" : "true");
        });

        nav.append(more, list);
    }

    /**
     * The switch's glow (app.css, .workspace-glow): `spark` when plMail
     * switched by itself, `bloom` when the user did. Full motion only, which
     * the stylesheet decides; the -0/-1 ending alternates so the same effect
     * twice in a row starts again.
     */
    #glow(effect) {
        const nav = this.hasWorkspaceTabsTarget ? this.workspaceTabsTarget : null;

        if (null === nav) {
            return;
        }

        this._glowTurn = 1 - (this._glowTurn ?? 1);
        nav.dataset.glow = `${effect}-${this._glowTurn}`;
    }

    /**
     * The highlight under the active workspace tab. Its own element, so a
     * switch can slide it from one tab to the other rather than the pressed
     * background jumping (see app.css, .workspace-tab-thumb).
     */
    #placeThumb(slide) {
        const nav = this.hasWorkspaceTabsTarget ? this.workspaceTabsTarget : null;
        const thumb = nav?.querySelector("[data-workspace-thumb]");
        const active = nav?.querySelector("[aria-pressed='true']");

        if (!thumb || !active || 0 === active.offsetWidth) {
            return;
        }

        nav.toggleAttribute("data-thumb-sliding", slide);
        thumb.style.transform = `translateX(${active.offsetLeft}px)`;
        thumb.style.width = `${active.offsetWidth}px`;
        nav.setAttribute("data-thumb-ready", "");
    }

    #icon(key) {
        return this.iconTemplateTarget.content.querySelector(`[data-icon-kind="${kindOf(key)}"]`)?.cloneNode(true) ?? document.createTextNode("");
    }

    #fillLayoutMenu(menu) {
        const list = menu.querySelector("[data-preset-workspaces]");
        const alt = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent) ? "⌥" : "Alt+";

        list.replaceChildren(...this.doc.workspaces.map((workspace, index) => {
            const button = document.createElement("button");
            const name = document.createElement("span");
            const key = document.createElement("kbd");
            button.type = "button";
            button.className = "layout-preset-workspace";
            button.dataset.action = "layout--workspace#switch";
            button.setAttribute("data-layout--workspace-index-param", String(index));
            button.setAttribute("aria-pressed", index === this.doc.active ? "true" : "false");
            name.className = "truncate flex-1 text-left";
            name.textContent = workspace.name;
            key.className = "kbd";
            key.textContent = `${alt}${index + 1}`;
            const outline = document.createElement("span");
            outline.className = "layout-thumb is-small";
            outline.setAttribute("aria-hidden", "true");
            outline.append(thumb(workspace.layout));
            button.append(outline, name, key);

            return button;
        }));

        menu.querySelectorAll("[data-shape]").forEach((button) => {
            const spec = this.constructor.SHAPES[button.dataset.shape];
            const holder = button.querySelector("[data-shape-thumb]");
            const sample = spec.build(Array.from({ length: spec.slots }, () => ({ t: "pane", kind: "list" })));
            holder.replaceChildren(thumb(normalise(sample)));
            button.setAttribute("aria-pressed", this.shapePick?.shape === button.dataset.shape ? "true" : "false");
        });

        const slots = menu.querySelector("[data-preset-slots]");
        slots.hidden = null === this.shapePick;
        menu.querySelectorAll("[data-preset-new]").forEach((button) => { button.disabled = this.doc.workspaces.length >= 9; });

        if (null === this.shapePick) {
            return;
        }

        // The chosen shape, drawn with a picker in each slot.
        const spec = this.constructor.SHAPES[this.shapePick.shape];
        const markers = this.shapePick.kinds.map((kind, i) => ({ t: "pane", kind, slot: i }));
        const preview = menu.querySelector("[data-preset-preview]");
        preview.replaceChildren(this.#slotPreview(spec.build(markers)));
    }

    #slotPreview(node) {
        if ("pane" === node.t) {
            const label = this.slotTemplateTarget.content.firstElementChild.cloneNode(true);
            const select = label.querySelector("select");
            select.dataset.slot = String(node.slot);
            select.value = node.kind;
            label.querySelector("[data-slot-label]").textContent = String(node.slot + 1);

            return label;
        }

        const el = document.createElement("div");
        el.className = `layout-slot-split is-${node.dir}`;
        node.children.forEach((child, i) => {
            const cell = document.createElement("div");
            cell.style.flexGrow = String(node.sizes?.[i] ?? 1);
            cell.append(this.#slotPreview(child));
            el.append(cell);
        });

        return el;
    }

    // ── Private: popovers ─────────────────────────────────────────────────

    #openPopover(template, anchor) {
        this.#closePopover();

        const popover = template.content.firstElementChild.cloneNode(true);
        this.element.append(popover);

        if (false === /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent)) {
            this.#altLabels(popover);
        }

        popover.showPopover?.();
        this.popover = popover;
        this.popoverAnchor = anchor;

        // Right edge under the anchor, kept inside the window either way; above
        // the anchor when there is no room below. Submenus open to the left
        // when the menu is near the right edge.
        const box = anchor.getBoundingClientRect();
        const menu = popover.getBoundingClientRect();
        const left = Math.max(8, Math.min(box.right - menu.width, window.innerWidth - menu.width - 8));
        const below = box.bottom + 6;
        const top = below + menu.height > window.innerHeight - 8 ? Math.max(8, box.top - menu.height - 6) : below;

        popover.style.left = `${left}px`;
        popover.style.top = `${top}px`;
        popover.classList.toggle("opens-left", left + menu.width + 240 > window.innerWidth);

        return popover;
    }

    #closePopover() {
        this.popoverAnchor?.setAttribute("aria-expanded", "false");
        this.popover?.remove();
        this.popover = null;
        this.popoverAnchor = null;
    }

    /** ⌥ written as Alt for a keyboard that says Alt. */
    #altLabels(root) {
        root.querySelectorAll("[data-alt-key]").forEach((key) => {
            key.textContent = key.textContent.replace("⌥⇧", "Alt+Shift+").replace("⌥", "Alt+");
        });
    }

    #toast(message) {
        if (message) {
            showToast(message);
        }
    }

    // ── Private: edit mode ────────────────────────────────────────────────

    /** Edit mode's card on every pane on screen, and the tray offering the rest. */
    #decorate() {
        const present = this.#kinds();

        this.slots.forEach((slot, kind) => {
            let card = slot.querySelector(":scope > .layout-edit-card");

            if (false === present.includes(kind)) {
                card?.remove();
                slot.removeAttribute("data-edit-selected");

                return;
            }

            if (null === card) {
                card = this.overlayTemplateTarget.content.firstElementChild.cloneNode(true);
                slot.append(card);
            }

            card.querySelector("select").value = kindOf(kind);
            const icon = this.#icon(kind);
            icon.setAttribute?.("data-edit-icon", "");
            card.querySelector("[data-edit-icon]")?.replaceWith(icon);
            card.querySelector("[data-edit-name]").textContent = this.#name(kind);
            card.querySelector("[data-edit-demand]").checked = true === this.#paneNode(kind)?.demand;
            card.querySelector("[data-edit-header-row]").toggleAttribute("data-switch-off", false === this.constructor.HEADERLESS.includes(kindOf(kind)));
            card.querySelector("[data-edit-header]").checked = false === this.#showsHeader(kind);
            const hosting = this.#workspace().messageIn === kind;
            card.querySelector("[data-edit-message-in-row]").toggleAttribute("data-switch-off", false === this.constructor.MESSAGE_HOSTS.includes(kindOf(kind)));
            card.querySelector("[data-edit-message-in]").checked = hosting;
            card.querySelector("[data-edit-message-bar-row]").toggleAttribute("data-switch-off", false === hosting);
            card.querySelector("[data-edit-message-bar]").checked = false !== this.#workspace().messageBar;
            slot.toggleAttribute("data-edit-selected", kind === this.editing.selected);
        });

        const chips = [...this.trayTarget.querySelectorAll("[data-tray-kind]")];

        chips.forEach((chip) => { chip.hidden = false === this.#canAdd(chip.dataset.trayKind); });
        this.trayTarget.querySelector("[data-tray-empty]").hidden = chips.some((chip) => false === chip.hidden);
        this.#updateEditSizes();
    }

    /** Each card's share of the workspace, live while a divider moves. */
    #updateEditSizes() {
        if (!this.editing) {
            return;
        }

        const box = this.bodyTarget.getBoundingClientRect();

        this.slots.forEach((slot) => {
            const label = slot.querySelector(":scope > .layout-edit-card [data-edit-size]");

            if (null === label || 0 === box.width) {
                return;
            }

            const rect = slot.getBoundingClientRect();
            const wide = Math.round(rect.width / box.width * 100);
            const high = Math.round(rect.height / box.height * 100);

            label.textContent = high < 99
                ? `${this.stringsValue.widePercent.replace("%n%", wide)} · ${this.stringsValue.highPercent.replace("%n%", high)}`
                : this.stringsValue.widePercent.replace("%n%", wide);
        });
    }

    #leaveEdit() {
        this.editing = null;
        this.element.removeAttribute("data-layout-editing");
        this.rootTarget.classList.remove("is-editing");
        this.editBarTarget.hidden = true;
        this.trayTarget.hidden = true;
        this.slots.forEach((slot) => {
            slot.querySelector(":scope > .layout-edit-card")?.remove();
            slot.removeAttribute("data-edit-selected");
        });
        this.#foldShares();
    }

    // ── Private: dragging in edit mode ────────────────────────────────────

    #startDrag(event, source) {
        if (0 !== event.button || null === this.editing) {
            return;
        }

        const origin = { x: event.clientX, y: event.clientY };
        this.dragging = { source, started: false, target: null, zone: null };

        const move = (moved) => {
            const drag = this.dragging;

            if (null === drag) {
                return;
            }

            if (false === drag.started) {
                if (Math.hypot(moved.clientX - origin.x, moved.clientY - origin.y) < 5) {
                    return;
                }

                drag.started = true;
                document.body.classList.add("is-dragging-pane");
                drag.ghost = document.createElement("div");
                drag.ghost.className = "layout-ghost";
                drag.ghost.append(this.#icon(source.kind), document.createTextNode(this.#name(source.kind)));
                document.body.append(drag.ghost);
            }

            drag.ghost.style.left = `${moved.clientX}px`;
            drag.ghost.style.top = `${moved.clientY}px`;
            this.#trackDrop(moved.clientX, moved.clientY);
        };

        const up = () => {
            document.removeEventListener("pointermove", move);
            document.removeEventListener("pointerup", up);
            document.removeEventListener("pointercancel", up);

            if (this.dragging?.started) {
                this._suppressClick = true;
                window.setTimeout(() => { this._suppressClick = false; }, 0);
                this.#drop();
            }

            this.#endDrag();
        };

        document.addEventListener("pointermove", move);
        document.addEventListener("pointerup", up);
        document.addEventListener("pointercancel", up);
    }

    /** Which pane the pointer is over, and which part: an edge within a quarter of it, or the middle. */
    #trackDrop(x, y) {
        const drag = this.dragging;
        const slot = document.elementFromPoint(x, y)?.closest?.("[data-layout-pane]");
        const kind = slot?.dataset.layoutPane;

        if (!slot || false === this.#kinds().includes(kind) || (drag.source.existing && kind === drag.source.kind)) {
            drag.target = null;
            this.dropTarget.hidden = true;

            return;
        }

        const rect = slot.getBoundingClientRect();
        const edges = {
            left: (x - rect.left) / rect.width,
            right: (rect.right - x) / rect.width,
            top: (y - rect.top) / rect.height,
            bottom: (rect.bottom - y) / rect.height,
        };
        const [edge, distance] = Object.entries(edges).sort((a, b) => a[1] - b[1])[0];
        const zone = distance < 0.25 ? edge : "middle";
        const box = { left: rect.left, top: rect.top, width: rect.width, height: rect.height };

        if ("left" === zone || "right" === zone) {
            box.width /= 2;
            box.left += "right" === zone ? rect.width / 2 : 0;
        }

        if ("top" === zone || "bottom" === zone) {
            box.height /= 2;
            box.top += "bottom" === zone ? rect.height / 2 : 0;
        }

        drag.target = kind;
        drag.zone = zone;

        Object.assign(this.dropTarget.style, {
            left: `${box.left + 4}px`,
            top: `${box.top + 4}px`,
            width: `${box.width - 8}px`,
            height: `${box.height - 8}px`,
        });

        const label = "middle" === zone
            ? (drag.source.existing ? this.stringsValue.dropSwap : this.stringsValue.dropReplace)
            : this.stringsValue[`drop_${zone}`];
        this.dropTarget.querySelector("[data-drop-label]").textContent = (label ?? "").replace("%pane%", this.#name(kind));
        this.dropTarget.hidden = false;
    }

    #drop() {
        const { source, target, zone } = this.dragging;

        if (null === target) {
            return;
        }

        if ("middle" === zone) {
            this.#show(target, source.kind);
            this.editing.selected = source.kind;
            this.#decorate();

            return;
        }

        const direction = "left" === zone || "right" === zone ? "row" : "col";
        const before = "left" === zone || "top" === zone;

        if (false === this.#roomFor(target, source.kind, direction)) {
            return;
        }

        const pane = paneNode(source.kind);

        if (source.existing) {
            if (true === this.#paneNode(source.kind)?.demand) {
                pane.demand = true;
            }

            if (true === this.#paneNode(source.kind)?.header) {
                pane.header = true;
            }

            this.#remove(source.kind);
        }

        this.#insertBeside(target, pane, direction, before, { quiet: true });
        this.editing.selected = source.kind;
        this.#render();
    }

    #endDrag() {
        this.dragging?.ghost?.remove();
        this.dragging = null;
        document.body.classList.remove("is-dragging-pane");

        if (this.hasDropTarget) {
            this.dropTarget.hidden = true;
        }
    }

    // ── Private: what is remembered ───────────────────────────────────────

    /** This device's shares for a split, when it has a usable set; else the workspace's. */
    #sizesFor(node) {
        const stored = this.device[this.#workspace().id]?.s?.[node.id];

        if (Array.isArray(stored) && stored.length === node.sizes.length && stored.every((size) => size > 0)) {
            const total = stored.reduce((sum, size) => sum + size, 0);

            return stored.map((size) => size / total);
        }

        return node.sizes;
    }

    /**
     * A divider was let go. The device remembers where; in edit mode the
     * workspace's own proportions follow, saved with the workspace.
     */
    #rememberSizes(node) {
        const id = this.#workspace().id;
        const entry = this.device[id] ?? (this.device[id] = {});
        entry.s = entry.s ?? {};
        entry.s[node.id] = node.sizes.map((size) => Math.round(size * 1000) / 1000);
        this.#writeCookie();
    }

    #rememberMax() {
        const id = this.#workspace().id;
        const entry = this.device[id] ?? (this.device[id] = {});

        if (null === this.maxKind || "" !== this.pageValue) {
            delete entry.m;
        } else {
            entry.m = this.maxKind;
        }

        this.#writeCookie();
    }

    #deviceMax() {
        const kind = this.device[this.#workspace().id]?.m ?? null;

        return this.#kinds().includes(kind) ? kind : null;
    }

    #forgetDevice(id) {
        delete this.device[id];
        this.#writeCookie();
    }

    /** Copy the device's shares into the workspace, for edit mode's Save. */
    #adoptDeviceSizes(node) {
        if ("split" !== node.t) {
            return;
        }

        node.sizes = this.#sizesFor(node);
        node.children.forEach((child) => this.#adoptDeviceSizes(child));
    }

    #readCookie() {
        const raw = document.cookie.split("; ").find((part) => part.startsWith(`${this.cookieValue}=`));

        if (undefined === raw) {
            return {};
        }

        try {
            const value = JSON.parse(decodeURIComponent(raw.slice(this.cookieValue.length + 1)));

            return value && "object" === typeof value ? value : {};
        } catch {
            return {};
        }
    }

    /**
     * Pruned to the workspaces and splits that still exist before writing, so
     * the cookie stays well under its 4 KiB however long somebody keeps
     * rearranging. DeviceLayout refuses anything over 3,500 bytes.
     */
    #writeCookie() {
        const kept = {};

        this.doc.workspaces.forEach((workspace) => {
            const entry = this.device[workspace.id];

            if (undefined === entry) {
                return;
            }

            const splits = splitIds(workspace.layout);
            const keys = leaves(workspace.layout);
            const sizes = Object.fromEntries(Object.entries(entry.s ?? {}).filter(([id]) => splits.has(id)));
            const states = Object.fromEntries(Object.entries(entry.p ?? {}).filter(([key, state]) => keys.includes(key) && ["o", "m", "h"].includes(state)));
            kept[workspace.id] = {
                ...(Object.keys(sizes).length ? { s: sizes } : {}),
                ...(entry.m ? { m: entry.m } : {}),
                ...(Object.keys(states).length ? { p: states } : {}),
            };
        });

        this.device = kept;

        const value = encodeURIComponent(JSON.stringify(kept));
        const secure = "https:" === location.protocol ? "; Secure" : "";
        document.cookie = `${this.cookieValue}=${value}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`;
    }

    /**
     * Post the document, coalesced: a burst of changes is one write. Whole,
     * so a write that is lost is repaired by the next. On a refusal the page
     * keeps what it has and says so; the server's copy is the last good one.
     */
    #save() {
        clearTimeout(this._saveTimer);
        this._saveTimer = window.setTimeout(() => this.#post(), 250);
    }

    /** A save still waiting out its pause, sent now. Nothing waiting, nothing sent. */
    #flush() {
        if (null != this._saveTimer) {
            this.#post();
        }
    }

    async #post() {
        clearTimeout(this._saveTimer);
        this._saveTimer = null;

        // Edit mode is a draft: Save workspace sends it (after leaving edit
        // mode), Cancel and leaving the page throw it away. Sent as it went,
        // a Cancel put the old arrangement back on screen while the server
        // kept the edited one, which the next load then drew.
        if (null !== this.editing) {
            return;
        }

        try {
            const response = await fetch(this.saveUrlValue, {
                method: "POST",
                headers: { "Content-Type": "application/json", "X-CSRF-Token": this.tokenValue, "X-Requested-With": "fetch" },
                body: JSON.stringify(this.doc),
                keepalive: true,
            });

            if (false === response.ok) {
                this.#toast(this.stringsValue.saveFailed);
            }
        } catch {
            this.#toast(this.stringsValue.saveFailed);
        }
    }

    #dividerContext(divider) {
        const el = divider.parentElement;
        const split = findSplit(this.#workspace().layout, el.dataset.layoutSplit);
        const cells = [...el.children].filter((child) => child.classList.contains("layout-cell"));
        const index = [...el.children].filter((child) => child.classList.contains("layout-divider")).indexOf(divider);

        return { split, index, before: cells[index], after: cells[index + 1], row: "row" === el.dataset.dir };
    }
}

// ── The tree, as plain functions over the stored shape ────────────────────────

function newId(prefix) {
    return `${prefix}${Math.random().toString(36).slice(2, 10)}`;
}

function split(dir, children, sizes = null) {
    return { t: "split", id: newId("s"), dir, children, sizes: sizes ?? children.map(() => 1 / children.length) };
}

/**
 * A pane's key: its kind, or `calendar~<id>` for a calendar after the first
 * (LayoutPane::key()). Everything here that names a pane — the slots, the
 * focus, the full-width pane, the tree searches — names it by key, because a
 * workspace can show several calendars; only drawing and naming one asks
 * what it shows (kindOf()).
 */
function keyOf(node) {
    return node.id ? `${node.kind}~${node.id}` : node.kind;
}

/** Whether two addresses are the same page of a pane (path and query). */
function samePlace(a, b) {
    if (!a || !b) {
        return a === b;
    }

    const [x, y] = [new URL(a, location.href), new URL(b, location.href)];

    return x.pathname === y.pathname && x.search === y.search;
}

/** What the pane of a key shows. */
/**
 * Load a frame again for a new scope (#783), without cutting off a load
 * already under way: a pane the switch has just drawn is fetching for the
 * first time, and reload() then aborts that fetch and leaves the frame empty
 * with its spinner. That fetch may have left before the switch was saved, so
 * it is reloaded once it is in. A frame that has not started (a lazy one off
 * screen) is left alone: it will read the new scope when it does.
 */
function redrawFrame(frame) {
    if (frame.hasAttribute("busy")) {
        frame.addEventListener("turbo:frame-load", () => frame.reload(), { once: true });
    } else if (frame.complete) {
        frame.reload();
    }
}

/**
 * A workspace's sidebar (#783): its id, "mail" for the built-in one, null for
 * none. A workspace saved before sidebars existed has no key and means "mail";
 * null is a choice and stays null.
 */
function sidebarOf(workspace) {
    return undefined === workspace.sidebar ? "mail" : workspace.sidebar;
}

function kindOf(key) {
    return String(key ?? "").split("~")[0];
}

/** A pane node for a key. */
function paneNode(key) {
    const [kind, id] = String(key).split("~");

    return id ? { t: "pane", kind, id } : { t: "pane", kind };
}

/**
 * A pane's flags go with it when a swap rewrites two leaves: on demand, and
 * its header asked back (#1176).
 */
function swapDemand(a, b) {
    for (const flag of ["demand", "header"]) {
        const [first, second] = [true === a[flag], true === b[flag]];

        if (second) {
            a[flag] = true;
        } else {
            delete a[flag];
        }

        if (first) {
            b[flag] = true;
        } else {
            delete b[flag];
        }
    }
}

/** Make `node` the pane of `key` (a swap moves panes by rewriting their leaves). */
function setKey(node, key) {
    const next = paneNode(key);

    node.kind = next.kind;

    if (next.id) {
        node.id = next.id;
    } else {
        delete node.id;
    }
}

/** The pane keys in a tree, in reading order. */
function leaves(node) {
    return "pane" === node.t ? [keyOf(node)] : node.children.flatMap(leaves);
}

function splitIds(node, ids = new Set()) {
    if ("split" === node.t) {
        ids.add(node.id);
        node.children.forEach((child) => splitIds(child, ids));
    }

    return ids;
}

/** The pane of `key`, with its parent split and its index there (parent null at the root). */
function findPane(node, key, parent = null, index = -1) {
    if ("pane" === node.t) {
        return keyOf(node) === key ? { node, parent, index } : null;
    }

    for (let i = 0; i < node.children.length; i++) {
        const found = findPane(node.children[i], key, node, i);

        if (null !== found) {
            return found;
        }
    }

    return null;
}

function findSplit(node, id) {
    if ("split" !== node.t) {
        return null;
    }

    if (node.id === id) {
        return node;
    }

    for (const child of node.children) {
        const found = findSplit(child, id);

        if (null !== found) {
            return found;
        }
    }

    return null;
}

/**
 * The tree in the form the server stores (LayoutSplit::parse() does the same):
 * a split of one is that one, a split inside a split of the same direction is
 * folded into it, and the shares sum to one.
 */
function normalise(node) {
    if ("pane" === node.t) {
        return node;
    }

    const children = [];
    const sizes = [];

    node.children.forEach((child, i) => {
        const inner = normalise(child);
        const share = node.sizes[i] ?? 1;

        if ("split" === inner.t && inner.dir === node.dir) {
            const total = inner.sizes.reduce((sum, size) => sum + size, 0);
            inner.children.forEach((grandchild, j) => {
                children.push(grandchild);
                sizes.push(share * inner.sizes[j] / total);
            });
        } else {
            children.push(inner);
            sizes.push(share);
        }
    });

    if (1 === children.length) {
        return children[0];
    }

    const total = sizes.reduce((sum, size) => sum + size, 0);

    return { ...node, children, sizes: sizes.map((size) => size / total) };
}

/** A small outline of a tree, for the Layout menu. */
function thumb(node) {
    const el = document.createElement("span");

    if ("pane" === node.t) {
        el.className = `layout-thumb-pane is-${node.kind}`;

        return el;
    }

    el.className = `layout-thumb-split is-${node.dir}`;
    node.children.forEach((child, i) => {
        const cell = document.createElement("span");
        cell.style.flexGrow = String(node.sizes[i]);
        cell.append(thumb(child));
        el.append(cell);
    });

    return el;
}

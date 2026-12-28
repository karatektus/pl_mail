import { Controller } from "@hotwired/stimulus";
import { keepChoice } from "../../keep_choice.js";

/**
 * Frame heights by message body, handed from a body to the one that replaces
 * it. A new frame starts at its minimum until it has measured itself, and a
 * reader who pressed "Block images" beside the date, halfway down the mail,
 * would be thrown back to the top by the page getting that short.
 */
const heights = new Map();

/**
 * The parent side of the sandboxed reading frame.
 *
 * The frame has no allow-same-origin, so this controller cannot touch its
 * document at all — not to measure it, not to style it, not to unblock an
 * image. Everything crosses as a postMessage, and that constraint IS the
 * security property: a body that this code cannot reach into is a body that
 * cannot reach back.
 *
 * Three conversations:
 *   frame → here   "height"  the content measured itself; resize to fit
 *   frame → here   "link"    a link is under the cursor; show/hide the preview
 *   frame → here   "key"     a key was pressed in the message; see ui--shortcuts
 *   frame → here   "mailto"  a mailto: link was clicked; open it in the dock
 *   frame → here   "pointerdown"  the message was pressed; an open menu closes
 *   frame → here   "render"  how the frame drew the mail on a dark sheet: whether
 *                            it was adapted, or is being shown as sent (#230)
 *   here  → frame  "theme"   the live mail-sheet colours, which CSS custom
 *                            properties cannot carry across a document boundary,
 *                            and whether that sheet is dark
 *   here  → frame  "show-images"  "Show images" was clicked
 *   here  → frame  "original"     "Show as sent" / "Show dark" was clicked
 */
export default class extends Controller {
    static targets = ["frame", "status", "row", "original", "originalGroup", "originalLabel", "images", "imagesLabel", "blockImages", "zoomGroup", "zoomToggle", "zoomOut", "zoomIn"];
    static values  = { minHeight: { type: Number, default: 80 } };

    connect() {
        this.onMessage = this.handleMessage.bind(this);
        window.addEventListener("message", this.onMessage);

        const bodyId = this.element.closest(".mail-message-body")?.id;
        if (heights.has(bodyId)) {
            this.frameTarget.style.height = heights.get(bodyId);
            heights.delete(bodyId);
        }

        // The frame may already have loaded before this controller connected —
        // srcdoc content is parsed synchronously and Stimulus connects on the
        // next microtask, so `load` can be gone by the time we could listen,
        // and with it the frame's first height report. Now that we ARE
        // listening, ask for a fresh measurement (the frame dedupes its own
        // reports, so it will not re-send the lost one unprompted). Both the
        // theme and the request are idempotent, and run on connect and on load
        // in case either happened first.
        this.sync = () => {
            this.postTheme();
            this.post({ plmail: "measure" });
        };
        this.frameTarget.addEventListener("load", this.sync);
        this.sync();

        // A theme changed while the message is open — System following the
        // machine into the night, or the theme picked in another tab and
        // repainted here — changes the sheet under the frame, and the frame
        // cannot see it. The root's class and theme are what every theme
        // change goes through.
        this.themeObserver = new MutationObserver(() => this.postTheme());
        this.themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ["class", "data-theme", "style"] });

        this.followHead();
    }

    disconnect() {
        window.removeEventListener("message", this.onMessage);
        this.themeObserver?.disconnect();
        this.headObserver?.disconnect();
        this.rowObserver?.disconnect();
        this.headChoices?.removeEventListener("click", this.onHeadChoice);
        if (this.headChoices) this.headChoices.hidden = true;
    }

    /**
     * The row's links beside the date once the row above the mail has scrolled
     * under the message's sticky header, and gone again when it is back.
     *
     * Measured against the header's own height, which labels and a narrow pane
     * change, so the observer is rebuilt when that does.
     */
    followHead() {
        const view = this.element.closest("[data-message-view]");
        const head = view?.querySelector("[data-message-head]");

        this.headChoices = head?.querySelector("[data-view-choices-head]") ?? null;

        if (!this.headChoices || !this.hasRowTarget) return;

        this.onHeadChoice = (event) => {
            const choice = event.target.closest("[data-head-choice]")?.dataset.headChoice;

            if ("images" === choice) this.toggleImages();
            if ("original" === choice) this.toggleOriginal();
        };
        this.headChoices.addEventListener("click", this.onHeadChoice);

        let scroller = view.parentElement;
        while (scroller && !/auto|scroll/.test(getComputedStyle(scroller).overflowY)) {
            scroller = scroller.parentElement;
        }

        this.headObserver = new ResizeObserver(() => {
            this.rowObserver?.disconnect();
            this.rowObserver = new IntersectionObserver(([entry]) => {
                // A row that is not drawn (nothing to choose, collapsed
                // message) has no height, and nothing to stand in for.
                const row = entry.boundingClientRect;
                this.rowIsAway = 0 !== row.height && row.bottom <= (entry.rootBounds?.top ?? 0) + 1;
                this.syncHead();
            }, { root: scroller, rootMargin: `-${Math.round(head.offsetHeight)}px 0px 0px 0px`, threshold: [0, 1] });
            this.rowObserver.observe(this.rowTarget);
        });
        this.headObserver.observe(head);
    }

    /** The links beside the date, as the row's own stand: which there are, and what each says. */
    syncHead() {
        if (!this.headChoices) return;

        const links = {
            images:   this.hasImagesTarget ? this.imagesTarget : null,
            original: this.hasOriginalGroupTarget && !this.originalGroupTarget.hidden ? this.originalTarget : null,
        };

        for (const [name, link] of Object.entries(links)) {
            const button = this.headChoices.querySelector(`[data-head-choice="${name}"]`);

            button.hidden = null === link;
            if (null === link) continue;

            const label = link.textContent.trim();
            button.setAttribute("aria-pressed", link.getAttribute("aria-pressed"));
            button.title = label;
            button.querySelector("[data-head-choice-label]").textContent = label;
        }

        this.headChoices.hidden = !this.rowIsAway || Object.values(links).every((link) => null === link);
    }

    handleMessage(event) {
        // The frame is an opaque origin, so event.origin is "null" and proves
        // nothing. Identity comes from the window itself: only OUR frame's
        // contentWindow is our frame.
        if (!this.hasFrameTarget || event.source !== this.frameTarget.contentWindow) return;

        const data = event.data;
        if (!data || typeof data !== "object") return;

        if (data.plmail === "height") {
            const height = Number(data.height);
            if (Number.isFinite(height) && height > 0) {
                this.frameTarget.style.height = `${Math.max(height, this.minHeightValue)}px`;
            }
        }

        if (data.plmail === "link") {
            this.showLink(data.href);
        }

        if (data.plmail === "render") {
            this.showRender(true === data.adapted, true === data.original);
        }

        if (data.plmail === "zoom") {
            this.showZoom(data);
        }

        if (data.plmail === "mailto") {
            this.openMailto(data.href);
        }

        // A press inside the message, for the menus that close when somebody
        // presses elsewhere (outside_press.js). No coordinates and no target
        // cross: "somewhere in the message" is all a menu needs to know.
        if (data.plmail === "pointerdown") {
            document.dispatchEvent(new CustomEvent("mail:frame-pointerdown"));
        }

        // A key pressed inside the message, for ui--shortcuts. Re-announced as
        // an event of our own rather than as a synthetic keydown: nothing else
        // listening for keys should mistake this for the keyboard, and the
        // values are coerced here because they crossed from a document that
        // renders a stranger's markup.
        if (data.plmail === "key" && typeof data.key === "string") {
            document.dispatchEvent(new CustomEvent("mail:frame-key", {
                detail: {
                    key: data.key,
                    shiftKey: true === data.shiftKey,
                    ctrlKey: true === data.ctrlKey,
                    metaKey: true === data.metaKey,
                    altKey: true === data.altKey,
                },
            }));
        }
    }

    /**
     * The hovered link's destination, shown the way a browser's own status bar
     * shows it — and rendered HERE rather than in the frame, so a message
     * cannot draw a status bar of its own claiming a different destination.
     *
     * textContent, never innerHTML: the href is attacker-controlled text.
     */
    showLink(href) {
        if (!this.hasStatusTarget) return;

        if (!href) {
            this.statusTarget.classList.add("hidden");
            this.statusTarget.textContent = "";
            return;
        }

        this.statusTarget.textContent = String(href).slice(0, 300);
        this.statusTarget.classList.remove("hidden");
    }

    /**
     * A mailto: from the message, opened in plMail's own composer.
     *
     * The href is the sender's text, so it is checked to be a mailto: here and
     * goes no further than a query parameter — the server parses it
     * (MailtoLink) and keeps only the fields a link may set. The dock is filled
     * the way every compose link fills it; on a page without one, the same URL
     * as a page visit is redirected into the mailbox's dock by the server.
     */
    openMailto(href) {
        if (typeof href !== "string" || !/^mailto:/i.test(href)) return;

        const url  = `/compose/new?mailto=${encodeURIComponent(href)}`;
        const dock = document.querySelector("turbo-frame#compose_dock");

        if (null === dock) {
            window.location.assign(url);
            return;
        }

        // The same link a second time — after the first window was sent or
        // closed — leaves `src` as it was, and a frame told to load the URL
        // it already has does not fetch it again. The click did nothing.
        if (dock.getAttribute("src") === url) {
            dock.reload();
            return;
        }

        dock.src = url;
    }

    /**
     * "Show as sent" above a message adapted to the dark sheet, "Show dark"
     * above one being shown as sent, and nothing under any other (#230).
     *
     * Drawn here, outside the frame, like "Show images": the frame says what
     * it did, and only this page can draw the control that undoes it — a
     * button inside the mail would be one the mail could forge. Per message
     * and kept for that message and this reader; the menu beside it keeps the
     * sender (SenderExceptionPurpose::AsSent). The frame starts from the
     * message's own choice, else the sender's.
     */
    syncRowVisibility() {
        if (!this.hasRowTarget) return;

        const hasOriginal = this.hasOriginalGroupTarget && !this.originalGroupTarget.hidden;
        const hasZoom = this.hasZoomGroupTarget && !this.zoomGroupTarget.hidden;
        this.rowTarget.hidden = !this.hasImagesTarget && !hasOriginal && !hasZoom;
    }

    showRender(adapted, original) {
        if (!this.hasOriginalTarget) return;

        this.originalGroupTarget.hidden = !(adapted || original);
        this.syncRowVisibility();
        this.originalTarget.setAttribute("aria-pressed", original ? "true" : "false");
        this.originalLabelTarget.textContent = original
            ? this.originalTarget.dataset.labelAdapted
            : this.originalTarget.dataset.labelOriginal;
        this.syncHead();
    }

    showZoom(data) {
        if (!this.hasZoomGroupTarget) return;

        const scale = Number(data.scale);
        const min = Number(data.min) || 0.35;
        const max = Number(data.max) || 2.0;
        const overflows = true === data.overflows;
        const scaled = Number.isFinite(scale) && Math.abs(scale - 1) >= 0.02;

        this.zoomGroupTarget.hidden = !(overflows || scaled);
        this.syncRowVisibility();

        if (this.hasZoomToggleTarget) {
            const pct = Math.round((Number.isFinite(scale) ? scale : 1) * 100);
            const fitLabel = this.zoomToggleTarget.dataset.labelFit;
            const actualLabel = this.zoomToggleTarget.dataset.labelActual;
            this.zoomToggleTarget.textContent = scaled ? `${pct}%` : fitLabel;
            this.zoomToggleTarget.title = scaled ? actualLabel : fitLabel;
            this.zoomToggleTarget.setAttribute("aria-label", scaled ? `${actualLabel} (${pct}%)` : fitLabel);
            this.zoomToggleTarget.setAttribute("aria-pressed", scaled ? "true" : "false");
        }
        if (this.hasZoomOutTarget) {
            this.zoomOutTarget.disabled = Number.isFinite(scale) && scale <= min + 0.01;
        }
        if (this.hasZoomInTarget) {
            this.zoomInTarget.disabled = Number.isFinite(scale) && scale >= max - 0.01;
        }
    }

    zoomIn() {
        this.post({ plmail: "zoom", action: "in" });
    }

    zoomOut() {
        this.post({ plmail: "zoom", action: "out" });
    }

    toggleZoom() {
        this.post({ plmail: "zoom", action: "fit" });
    }

    /** Turns this message, and keeps the choice for it and this reader (keep_choice.js). */
    toggleOriginal() {
        const on = this.originalTarget.getAttribute("aria-pressed") !== "true";

        this.post({ plmail: "original", on });
        keepChoice(this.originalTarget, { on: on ? "1" : "0" });
    }

    /**
     * "Show images" and "Block images", kept for this message and this reader.
     *
     * Showing needs no server to happen: the blocked body already carries a
     * signed proxy URL for every image it hid, so it is a message posted into
     * the frame, and the server is told afterwards. The reader's browser still
     * never talks to the sender; the URLs swapped in point at our own proxy.
     *
     * Blocking is the server's: the body is drawn again without the images. It
     * waits for a "Show images" still on its way, which would otherwise land
     * last and win.
     */
    async toggleImages() {
        const button = this.imagesTarget;

        if (button.getAttribute("aria-pressed") !== "true") {
            this.post({ plmail: "show-images" });
            this.keepingImages = keepChoice(button);

            button.setAttribute("aria-pressed", "true");
            button.removeAttribute("title");
            this.imagesLabelTarget.textContent = button.dataset.labelBlock;
            this.syncHead();
            return;
        }

        if (button.disabled) return;
        button.disabled = true;

        await this.keepingImages;

        const body = this.element.closest(".mail-message-body");
        if (body) heights.set(body.id, this.frameTarget.style.height);

        this.blockImagesTarget.requestSubmit();
    }

    /**
     * The mail sheet's colours, read from the app's own computed styles.
     *
     * The frame cannot inherit them: custom properties stop at the document
     * boundary, and there is no way in from outside. So they are read here,
     * where the cascade has already resolved whichever theme is active, and
     * posted across as concrete values.
     */
    postTheme() {
        const styles = getComputedStyle(this.element);
        const rgb = (name) => {
            const value = styles.getPropertyValue(name).trim();
            return value ? `rgb(${value})` : "";
        };

        this.post({
            plmail: "theme",
            vars: {
                sheet: rgb("--rgb-sheet"),
                ink:   rgb("--rgb-sheet-ink"),
                link:  rgb("--rgb-sheet-link"),
            },
            dark: this.sheetIsDark(styles.getPropertyValue("--rgb-sheet")),
        });
    }

    /**
     * Whether the sheet the frame sits on is dark (#230).
     *
     * Measured rather than looked up: the stylesheet already decided — the
     * dark reading pane switch, the theme, System's answer from the machine,
     * a tint the user gave the main pane — and the sheet's own colour is the
     * one place all of those meet. Dark is below 0.18 on the WCAG luminance
     * scale, a middle grey: every theme's light sheet is above 0.85 and every
     * dark theme's surface below 0.05, so the line only matters for a tint.
     */
    sheetIsDark(channels) {
        const parts = String(channels).trim().split(/[\s,]+/).map(Number);
        if (parts.length < 3 || parts.some((part) => !Number.isFinite(part))) return false;

        const [r, g, b] = parts.map((part) => {
            const c = part / 255;
            return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
        });

        return 0.2126 * r + 0.7152 * g + 0.0722 * b < 0.18;
    }

    post(message) {
        const frame = this.hasFrameTarget ? this.frameTarget.contentWindow : null;
        // "*" is the only option: an opaque origin has no name to address, so
        // there is no targetOrigin that would ever match. Safe because the
        // recipient is a window we created and hold a handle to.
        if (frame) frame.postMessage(message, "*");
    }
}

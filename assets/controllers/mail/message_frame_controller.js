import { Controller } from "@hotwired/stimulus";
import { keepChoice } from "../../keep_choice.js";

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
 *   here  → frame  "show-images"  the reader clicked the bar
 *   here  → frame  "original"     "Show as sent" / "Show dark" was clicked
 */
export default class extends Controller {
    static targets = ["frame", "status", "original", "originalLabel", "originalRow", "always"];
    static values  = { minHeight: { type: Number, default: 80 } };

    connect() {
        this.onMessage = this.handleMessage.bind(this);
        window.addEventListener("message", this.onMessage);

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
        this.headToggle?.removeEventListener("click", this.onHeadToggle);
        if (this.headToggle) this.headToggle.hidden = true;
    }

    /**
     * "Show as sent" beside the date once the one above the mail has scrolled
     * under the message's sticky header, and gone again when it is back.
     *
     * Measured against the header's own height, which labels and a narrow pane
     * change, so the observer is rebuilt when that does.
     */
    followHead() {
        const view = this.element.closest("[data-message-view]");
        const head = view?.querySelector("[data-message-head]");

        this.headToggle = head?.querySelector("[data-dark-reading-head]") ?? null;

        if (!this.headToggle || !this.hasOriginalRowTarget) return;

        this.onHeadToggle = () => this.toggleOriginal();
        this.headToggle.addEventListener("click", this.onHeadToggle);

        let scroller = view.parentElement;
        while (scroller && !/auto|scroll/.test(getComputedStyle(scroller).overflowY)) {
            scroller = scroller.parentElement;
        }

        this.headObserver = new ResizeObserver(() => {
            this.rowObserver?.disconnect();
            this.rowObserver = new IntersectionObserver(([entry]) => {
                // A row that is not drawn (light sheet, collapsed message)
                // has no height, and nothing to stand in for.
                const row = entry.boundingClientRect;
                this.headToggle.hidden = 0 === row.height || row.bottom > (entry.rootBounds?.top ?? 0) + 1;
            }, { root: scroller, rootMargin: `-${Math.round(head.offsetHeight)}px 0px 0px 0px`, threshold: [0, 1] });
            this.rowObserver.observe(this.originalRowTarget);
        });
        this.headObserver.observe(head);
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
     * Drawn here, outside the frame, like the images bar: the frame says what
     * it did, and only this page can draw the control that undoes it — a
     * button inside the mail would be one the mail could forge. Per message
     * and kept for that message, unless the reader keeps it for the sender
     * (SenderExceptionPurpose::AsSent); the frame starts from either.
     */
    showRender(adapted, original) {
        if (!this.hasOriginalTarget) return;

        this.originalTarget.hidden = !(adapted || original);
        if (this.hasOriginalRowTarget) this.originalRowTarget.hidden = !(adapted || original);

        // "Always show … as sent" is offered once the reader has seen it so.
        this.alwaysTargets.forEach((form) => { form.hidden = !original; });
        this.originalTarget.setAttribute("aria-pressed", original ? "true" : "false");

        if (this.hasOriginalLabelTarget) {
            this.originalLabelTarget.textContent = original
                ? this.originalTarget.dataset.labelAdapted
                : this.originalTarget.dataset.labelOriginal;
        }

        if (this.headToggle) {
            const label = original ? this.originalTarget.dataset.labelAdapted : this.originalTarget.dataset.labelOriginal;

            this.headToggle.setAttribute("aria-pressed", original ? "true" : "false");
            this.headToggle.title = label;
            this.headToggle.querySelector("[data-dark-reading-head-label]").textContent = label;
        }
    }

    /** Turns this message, and keeps the choice for it (keep_choice.js). */
    toggleOriginal() {
        const on = this.originalTarget.getAttribute("aria-pressed") !== "true";

        this.post({ plmail: "original", on });
        keepChoice(this.originalTarget, { on: on ? "1" : "0" });
    }

    /** Called by the images bar (see remote_images_controller). */
    showImages() {
        this.post({ plmail: "show-images" });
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

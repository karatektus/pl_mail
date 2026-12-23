import { Controller } from "@hotwired/stimulus";
import { pdfRect, stampAnchor, trimAlpha } from "../../pdf_geometry.js";
import { protectionFor } from "../../pdf_protection.js";
import { requestFailed } from "../../request_errors.js";
import FrameTarget from "../compose/frame_target_controller.js";

/** The frame a reply opens in at the foot of its conversation (_reply_zone). */
const INLINE_FRAME = "compose_inline";

/**
 * Signing a PDF by drawing on it, and replying with the signed copy.
 *
 * WHAT THIS IS NOT
 *
 * A visual signature: a picture of a name, stamped onto a page. It is not
 * PAdES, it carries no certificate, and it proves nothing about whether the
 * document was altered afterwards. Nothing in the interface may claim
 * otherwise — see the translations, which are careful about this.
 *
 * WHY IT IS A SEPARATE CONTROLLER
 *
 * It rides on the same element as mail--pdf-viewer and talks to it through the
 * handful of methods that controller marks as the signing layer's surface.
 * Reading a PDF is the feature most people will ever use, and it stays whole
 * and testable without any of this.
 *
 * THE ORDER OF OPERATIONS, WHICH IS THE WHOLE DESIGN
 *
 *   draw → trim → arm → click → (drag) → flatten → reply
 *
 * The ink is drawn on its own canvas at four times the size it is shown at,
 * trimmed to what was actually drawn, and becomes a PNG. From then on it is an
 * IMAGE, never a set of strokes — which is what lets a saved signature, and
 * typed text drawn into an image the same way (#1198), be placed by exactly
 * the same code as one drawn a moment ago.
 *
 * An image is ARMED before it is anywhere: a ghost of it follows the pointer
 * over the pages, and the click puts it down there (#1198). Every placement
 * adds a stamp — a signature and a date have to share a page — and each has
 * its own remove button. The signed copy carries all of them.
 *
 * Placement is stored in PDF user-space points from the moment it is committed.
 * assets/pdf_geometry.js holds that arithmetic and says at length why.
 *
 * WHY pdf-lib IS IMPORTED BY NAME AND pdf.js IS NOT
 *
 * `import("@cantoo/pdf-lib")` is a literal, which AssetMapper resolves through
 * the importmap — the house mechanism, used here because it fits. pdf.js could
 * not use it: that library needs stable DIRECTORY prefixes for its cmaps and
 * fonts, and AssetMapper digests every filename it compiles, so it is vendored
 * under public/ and imported from a variable instead. The split is deliberate
 * and this is the whole of the reason for it.
 *
 * Still lazy either way: a dynamic import is not preloaded, and nobody who
 * merely reads a PDF should pay to parse the library for writing on one.
 *
 * A PROTECTED DOCUMENT (#1195)
 *
 * Opened with the password the reader was given — see documentPassword() on
 * mail--pdf-viewer. pdf-lib decrypts as it parses and saves in the clear, so
 * the signed copy gets the password put back before anything is done with it,
 * unless the reader unticks "Keep the password on the signed copy". Only the
 * password: every permission is granted, and assets/pdf_protection.js says
 * why. The reply and the download get the same file.
 *
 * A document that only restricts printing or copying opens in pdf.js with no
 * password asked, because its user password is empty. Those restrictions are
 * ignored, so its signed copy is a plain PDF. pdf-lib still has to be told the
 * empty password, which is why an absent one is passed as "" rather than left
 * out: left out, pdf-lib refuses every encrypted document, empty password or
 * not.
 *
 * **Download unlocked** is the other way out, for any encrypted document,
 * restricted or password-protected: the file as it arrived, with no
 * encryption. pdf.js reports the encryption when the document opens (the
 * mail--pdf-viewer:opened event), so that is when the button is shown.
 *
 * | Values     |                                                             |
 * |------------|-------------------------------------------------------------|
 * | action     | where the signed copy is posted                              |
 * | token      | the CSRF token for that post                                 |
 * | filename   | what the signed copy is called, for the download only        |
 * | unlockedFilename | what the unlocked copy is called                      |
 * | encryptedText | why signing waits on a document not yet opened with its password |
 * | unreadableText | and why it is unavailable on one that will not parse    |
 * | savedUrl   | the saved signature, when there is one — empty when not      |
 *
 * | Targets    |                                                             |
 * |------------|-------------------------------------------------------------|
 * | pad, ink, apply | the drawing pad, its canvas, its "Place on page"        |
 *
 * The pad's grip has no target: it calls startResize/resize/endResize and
 * resizeKey with itself as the event's currentTarget.
 * | textPad, text, textApply | the typed-text pad, its field, its "Place on page" |
 * | surface    | the reader's scroller, where the pointer is followed         |
 * | stamps     | where placed stamps and the ghost are put                    |
 * | stampTemplate | one stamp's markup: the image box, resize corner, ×       |
 * | placing    | "Click on the page…", shown while a stamp is armed           |
 * | sheet      | reply and download, shown while there is a stamp             |
 * | reason     | why nothing can be written yet                               |
 * | form, file, frameField | the post that carries the signed copy        |
 * | unlocked   | "Download unlocked", shown for an encrypted document         |
 * | keepField  | the "Keep the password" row, shown when a password opened it |
 * | keep       | its checkbox                                                 |
 */
export default class extends Controller {
    static targets = [
        "pad", "ink", "apply",
        "textPad", "text", "textApply",
        "surface", "stamps", "stampTemplate", "placing",
        "sheet", "reason", "form", "file", "frameField",
        "unlocked", "keepField", "keep",
    ];
    static values = {
        action: String,
        token: String,
        filename: String,
        unlockedFilename: String,
        encryptedText: String,
        unreadableText: String,
        savedUrl: String,
    };

    /**
     * The ink canvas is backed at four times the size it is displayed at.
     *
     * Not a nicety. A stamp captured at 1× looks right on screen and prints as
     * a blurred smear, because the page it lands on is rendered at whatever
     * resolution the reader chooses — and the one document people most want to
     * sign is the one they are going to print.
     */
    static SUPERSAMPLE = 4;

    /**
     * How tall a text stamp lands on the page, in PDF points: the height of
     * its image, which puts the letters at about eleven points — the size of
     * the text on the forms people are asked to date. A signature is sized by
     * the page's width instead (SIGNATURE_WIDTH); a date sized that way would
     * be as wide as a signature, whatever it said.
     */
    static TEXT_POINTS = 16;

    /** A placed signature's width, as a fraction of its page's width. */
    static SIGNATURE_WIDTH = 1 / 6;

    /** The pad's canvas never gets shorter than its h-28, in CSS pixels. */
    static INK_MIN_HEIGHT = 112;

    /** Nor taller than this share of the reader, so the pages stay in view. */
    static INK_MAX_SHARE = 0.7;

    /** How far one arrow key moves the grip, in CSS pixels. */
    static INK_KEY_STEP = 24;

    /** The size text is drawn at before it becomes an image, in pixels. */
    static TEXT_PIXELS = 160;

    connect() {
        this._stamps = [];
        this._armed = null;
        this._drawing = false;
        this._busy = false;
        this._grab = null;
        this._resizing = null;
        this._onKey = (event) => this.#armedKey(event);

        // The page stack is what changes size on a zoom: the reader rebuilds
        // every canvas at the new scale. Watching the stack rather than one
        // canvas keeps every stamp on its page through that, on every page.
        this._sizes = new ResizeObserver(() => this.#drawStamps());
        this._sizes.observe(this.#stack());
    }

    disconnect() {
        this._sizes?.disconnect();
        this.#disarm();

        for (const stamp of this._stamps) {
            URL.revokeObjectURL(stamp.image.url);
        }

        this._stamps = [];
        this._releaseDownload();
    }

    // ── The pads ──────────────────────────────────────────────────────────

    /** Open the drawing pad, unless the document refuses to be written on. */
    async open(event) {
        event?.preventDefault();

        if (false === await this.#mayWrite()) {
            return;
        }

        this.#disarm();
        this.textPadTarget.hidden = true;
        this.padTarget.hidden = false;

        this.#prepareInk();
    }

    close(event) {
        event?.preventDefault();
        this.padTarget.hidden = true;
    }

    /**
     * Open the field for typed text, which places like a signature does.
     *
     * Shown and focused BEFORE the document is checked, unlike the drawing
     * pad: the check parses the whole document with pdf-lib, the first time
     * after loading it, and whatever was typed in that second went nowhere.
     * A document that cannot be written on takes the field away again.
     */
    async openText(event) {
        event?.preventDefault();

        this.#disarm();
        this.padTarget.hidden = true;
        this.textPadTarget.hidden = false;
        this.textChanged();
        this.textTarget.focus();

        if (false === await this.#mayWrite()) {
            this.textPadTarget.hidden = true;
        }
    }

    closeText(event) {
        event?.preventDefault();
        this.textPadTarget.hidden = true;
    }

    textChanged() {
        this.textApplyTarget.disabled = "" === this.textTarget.value.trim();
    }

    /**
     * Today's date where the cursor is, in the interface language's format.
     *
     * The language comes from <html lang>, which is the one plMail is shown in,
     * rather than from the browser's: a German form filled in from a browser
     * set to English still wants 18.12.2026, and the person chose German here.
     * `dateStyle: "medium"` because it is the style that reads as a date on a
     * form in every language plMail has — "short" is two-digit years in English.
     */
    insertDate(event) {
        event?.preventDefault();

        const lang = document.documentElement.lang || undefined;
        const today = new Intl.DateTimeFormat(lang, { dateStyle: "medium" }).format(new Date());
        const field = this.textTarget;

        field.setRangeText(today, field.selectionStart ?? field.value.length, field.selectionEnd ?? field.value.length, "end");
        field.focus();
        this.textChanged();
    }

    startStroke(event) {
        event.preventDefault();

        this._drawing = true;
        this.inkTarget.setPointerCapture?.(event.pointerId);

        const context = this.inkTarget.getContext("2d");

        context.beginPath();
        context.moveTo(...this.#inkPoint(event));
    }

    /**
     * `pointermove` carries coalesced events on a fast stroke.
     *
     * A quick signature moves further between frames than between input
     * samples, and a line drawn from frame to frame is visibly polygonal. The
     * coalesced list is what the pointer actually did.
     */
    stroke(event) {
        if (false === this._drawing) {
            return;
        }

        event.preventDefault();

        const context = this.inkTarget.getContext("2d");

        for (const point of event.getCoalescedEvents?.() ?? [event]) {
            context.lineTo(...this.#inkPoint(point));
        }

        context.stroke();
    }

    endStroke(event) {
        if (false === this._drawing) {
            return;
        }

        this._drawing = false;
        this.inkTarget.releasePointerCapture?.(event.pointerId);
        this.applyTarget.disabled = false;
    }

    clear(event) {
        event?.preventDefault();

        this.#prepareInk();
        this.applyTarget.disabled = true;
    }

    /**
     * Drag the grip above the pad to make the canvas taller or shorter.
     *
     * Upwards is taller, because the pad sits at the bottom of the reader. The
     * height lives only on the canvas's style: it is not remembered, and
     * closing and reopening the pad keeps it only for as long as the reader
     * is open.
     */
    startResize(event) {
        event.preventDefault();

        event.currentTarget.setPointerCapture?.(event.pointerId);
        this._resizing = {
            y: event.clientY,
            height: this.inkTarget.getBoundingClientRect().height,
        };
    }

    resize(event) {
        if (null === this._resizing) {
            return;
        }

        event.preventDefault();
        this.#setInkHeight(this._resizing.height + this._resizing.y - event.clientY);
    }

    endResize(event) {
        if (null === this._resizing) {
            return;
        }

        this._resizing = null;
        event.currentTarget.releasePointerCapture?.(event.pointerId);
    }

    /** The grip is a separator, so the arrow keys move it too. */
    resizeKey(event) {
        const step = { ArrowUp: 1, ArrowDown: -1 }[event.key];

        if (undefined === step) {
            return;
        }

        event.preventDefault();

        const height = this.inkTarget.getBoundingClientRect().height;

        this.#setInkHeight(height + step * this.constructor.INK_KEY_STEP);
    }

    /**
     * Pick up the signature saved in Settings, without drawing anything.
     *
     * Goes through exactly the same path as a fresh scribble, because a stamp
     * is an IMAGE from the moment it is captured rather than a set of strokes.
     * That was the point of expressing it that way: this method fetches the
     * image and hands it to #arm(), like apply() does with the ink.
     */
    async useSaved(event) {
        event?.preventDefault();

        if (false === await this.#mayWrite()) {
            return;
        }

        let response;

        try {
            response = await fetch(this.savedUrlValue, { credentials: "same-origin" });
        } catch {
            requestFailed(null);
            return;
        }

        // The click asked for the saved signature; not getting it has to say so.
        if (requestFailed(response)) {
            return;
        }

        const blob = await response.blob();
        const bitmap = await createImageBitmap(blob);
        const image = {
            bytes: await blob.arrayBuffer(),
            url: URL.createObjectURL(blob),
            ratio: bitmap.width / bitmap.height,
        };

        bitmap.close();
        this.padTarget.hidden = true;
        this.textPadTarget.hidden = true;

        this.#arm(image, "signature");
    }

    /** Turn the ink into a stamp, ready to be put down where the reader clicks. */
    async apply(event) {
        event?.preventDefault();

        const image = await this.#captureInk();

        if (null === image) {
            return;
        }

        this.padTarget.hidden = true;

        this.#arm(image, "signature");
    }

    /** The same for typed text. A submit, so Enter in the field does it too. */
    async applyText(event) {
        event?.preventDefault();

        const text = this.textTarget.value.trim();

        if ("" === text) {
            return;
        }

        const image = await this.#renderText(text);

        this.textPadTarget.hidden = true;
        this.textTarget.value = "";

        this.#arm(image, "text");
    }

    // ── Placing it (#1198) ────────────────────────────────────────────────
    //
    // A stamp is not put anywhere until the reader says where. It used to be
    // dropped in the middle of the page being read, and almost every signature
    // line is at the foot of one, so the first thing anybody did was drag it
    // there — on a phone, past the edge of the screen. Now it follows the
    // pointer over the pages and a click puts it down, centred on the click.
    // Dragging and the corner handle stay, for the last millimetre.
    //
    // WHY THE PLACEMENT IS FRACTIONS OF THE PAGE
    //
    // Not pixels, and not client coordinates. A stamp belongs to the page it
    // was put on, so it has to survive the two things that move a page under
    // it: scrolling the reader, and zooming it. Fractions of the canvas box
    // survive both, and the box is re-measured every time a stamp is drawn.
    //
    // A `position: fixed` stamp in client coordinates would have been simpler
    // and wrong twice — it would sit still while the document scrolled, and
    // fixed does not escape a clipping ancestor with a backdrop-filter, which
    // is exactly what the modal panel is.

    /** The pointer is over the pages: move the ghost to it. */
    hover(event) {
        if (null === this._armed) {
            return;
        }

        const hit = this.#pageAtPoint(event.clientX, event.clientY);

        if (null === hit) {
            this._armed.ghost.hidden = true;

            return;
        }

        this.#drawBox(this._armed.ghost, hit.slot.canvas, this.#centredAt(hit, this._armed));
        this._armed.ghost.hidden = false;
    }

    leave() {
        if (null !== this._armed) {
            this._armed.ghost.hidden = true;
        }
    }

    /** The click that puts an armed stamp down. Anywhere off a page does nothing. */
    placeAt(event) {
        if (null === this._armed) {
            return;
        }

        const hit = this.#pageAtPoint(event.clientX, event.clientY);

        if (null === hit) {
            return;
        }

        event.preventDefault();

        this.#place(this._armed, this.#centredAt(hit, this._armed));
    }

    /** The × on a placed stamp. */
    remove(event) {
        event.preventDefault();
        event.stopPropagation();

        const element = event.currentTarget.closest("[data-stamp]");
        const index = this._stamps.findIndex((stamp) => stamp.element === element);

        if (-1 === index) {
            return;
        }

        const [stamp] = this._stamps.splice(index, 1);

        stamp.element.remove();
        URL.revokeObjectURL(stamp.image.url);

        this.sheetTarget.hidden = 0 === this._stamps.length;
    }

    grab(event) {
        // The × is inside the stamp, and a pointer captured here would take
        // its click away from it. And while another stamp is being placed, a
        // press on this one is the click that puts that one down, on top.
        if (null !== event.target.closest("[data-remove]") || null !== this._armed) {
            return;
        }

        const stamp = this.#stampOf(event.currentTarget);
        const slot = null === stamp ? null : this.viewer?.pageAt(stamp.placement.page);

        if (null === slot || undefined === slot) {
            return;
        }

        event.preventDefault();

        this._grab = {
            stamp,
            resize: null !== event.target.closest("[data-resize]"),
            x: event.clientX,
            y: event.clientY,
            from: { ...stamp.placement },
            canvas: { width: slot.canvas.offsetWidth, height: slot.canvas.offsetHeight },
        };

        event.currentTarget.setPointerCapture?.(event.pointerId);
    }

    drag(event) {
        if (null === this._grab) {
            return;
        }

        event.preventDefault();

        const grab = this._grab;
        const placement = grab.stamp.placement;

        if (true === grab.resize) {
            // A floor, because a stamp dragged down to nothing cannot be
            // dragged back — there is no handle left to take hold of.
            const width = grab.from.width + (event.clientX - grab.x) / grab.canvas.width;

            placement.width = Math.max(0.02, width);
        } else {
            placement.x = grab.from.x + (event.clientX - grab.x) / grab.canvas.width;
            placement.y = grab.from.y + (event.clientY - grab.y) / grab.canvas.height;
        }

        this.#drawStamp(grab.stamp);
    }

    drop(event) {
        if (null === this._grab) {
            return;
        }

        event.currentTarget.releasePointerCapture?.(event.pointerId);
        this._grab = null;
    }

    // ── Committing it ─────────────────────────────────────────────────────

    /** Flatten, then post the result as a reply draft's attachment. */
    async reply(event) {
        event?.preventDefault();

        const signed = await this.#flatten();

        if (null === signed) {
            return;
        }

        const file = new File([signed], this.filenameValue, { type: "application/pdf" });
        const transfer = new DataTransfer();

        transfer.items.add(file);
        this.fileTarget.files = transfer.files;
        this.#aimAt(this.#composeFrame());

        // A real form submitted by Turbo, so the compose window comes back into
        // the frame that asked for it and modal_controller closes the dialog on
        // turbo:submit-end with no code of ours. _message_actions does the same.
        this.formTarget.requestSubmit();
    }

    /**
     * Where the reply window goes: inline under its own conversation when that
     * conversation is on screen, the dock otherwise.
     *
     * Decided on the click, not baked into the markup, because the reader is
     * opened from more than the conversation: a chip on a list row opens it
     * with no conversation shown, or with another one shown. Aimed at a
     * `compose_inline` that is not there, Turbo submitted the form as a page,
     * drew the window as the whole page at /compose/reply-signed/…, reloaded
     * it for its missing <head>, and that reload is a GET on a POST-only
     * route: a 405, over a draft that had in fact been made. Aimed at the
     * `compose_inline` of another conversation, the reply would open under
     * the wrong thread.
     *
     * Below md it is the dock whatever is on screen, for the reason
     * compose--frame-target gives.
     */
    #composeFrame() {
        const thread = new URL(this.formTarget.action, window.location.origin).searchParams.get("thread");

        if (null === thread || window.matchMedia(FrameTarget.MOBILE_QUERY).matches) {
            return FrameTarget.DOCK_FRAME;
        }

        const zone = document.getElementById(`reply_zone_${thread}`);

        // Visible, not merely present: a pane can be hidden with a
        // conversation still in it, and a window opened there is not seen.
        return true === zone?.checkVisibility() && null !== zone.querySelector(`#${INLINE_FRAME}`)
            ? INLINE_FRAME
            : FrameTarget.DOCK_FRAME;
    }

    /**
     * Point the form at a frame: the frame Turbo renders into, and the `frame`
     * the server reads off the query to decide what kind of window it draws.
     */
    #aimAt(frame) {
        const url = new URL(this.formTarget.action, window.location.origin);

        url.searchParams.set("frame", frame);
        this.formTarget.action = `${url.pathname}${url.search}`;
        this.formTarget.dataset.turboFrame = frame;
        this.frameFieldTarget.value = frame;
    }

    /** Flatten, and hand the result straight to the reader instead. */
    async download(event) {
        event?.preventDefault();

        const signed = await this.#flatten();

        if (null === signed) {
            return;
        }

        this.#offer(signed, this.filenameValue);
    }

    // ── Unlocked ──────────────────────────────────────────────────────────

    /**
     * The reader has opened the document: offer what its protection allows.
     *
     * "Download unlocked" for anything encrypted, and the keep-the-password
     * choice only where there is a password to keep.
     */
    opened(event) {
        const { locked = false, encrypted = false } = event.detail ?? {};

        this.unlockedTarget.hidden = true !== encrypted;
        this.keepFieldTarget.hidden = true !== locked;
    }

    /**
     * The document as it arrived, saved again with no encryption.
     *
     * Every restriction goes with the encryption: a PDF without /Encrypt has
     * no permissions to enforce. Not signed, even when a stamp is placed: this
     * button is about the protection, and folding a signature into it would
     * hand out a signed copy nobody asked for. Saved in the browser like the
     * signed copy, so the password is still never sent anywhere.
     */
    async downloadUnlocked(event) {
        event?.preventDefault();

        if (true === this._busy) {
            return;
        }

        this._busy = true;

        try {
            const doc = await this.#openDocument();

            this.#offer(await doc.save(), this.unlockedFilenameValue);
        } catch (error) {
            console.error("[pdf-sign]", error);
            this.reasonTarget.textContent = this.unreadableTextValue;
            this.reasonTarget.hidden = false;
        } finally {
            this._busy = false;
        }
    }

    // ── Private ───────────────────────────────────────────────────────────

    /** The reading controller riding the same element. */
    get viewer() {
        return this.application.getControllerForElementAndIdentifier(this.element, "mail--pdf-viewer");
    }

    /**
     * Why this document cannot be signed yet, or null when it can.
     *
     * A protected document can be signed once the reader has opened it, and
     * not before: until then there is no password to open it with. That is
     * the one case with its own wording, asked of the reader rather than
     * read off pdf-lib's error, because pdf-lib answers a missing password
     * and a malformed file with errors that only differ in their message.
     *
     * Anything else that will not parse gets the other wording. Telling
     * somebody their document is protected when it is in fact malformed sends
     * them off looking for a password that does not exist.
     */
    async #refusal() {
        if (false === this.viewer.isOpen()) {
            return this.encryptedTextValue;
        }

        try {
            await this.#openDocument();

            return null;
        } catch (error) {
            console.error("[pdf-sign]", error);

            return this.unreadableTextValue;
        }
    }

    /**
     * The document as pdf-lib sees it, decrypted when it was protected.
     *
     * A copy of the bytes every time: pdf-lib may hold on to what it is given,
     * and the reader's original has to stay as it arrived for the next open.
     * "" for no password, never undefined — see the class docblock.
     */
    async #openDocument() {
        const { PDFDocument } = await import("@cantoo/pdf-lib");

        return PDFDocument.load(this.viewer.documentBytes().slice(0), {
            password: this.viewer.documentPassword() ?? "",
        });
    }

    /**
     * Put the password back on the signed copy, unless the reader said not to.
     *
     * Only the password: pdf_protection.js grants every permission and says
     * why. A document that opened with no password is left unencrypted,
     * whatever printing or copying restrictions it carried — protectionFor()
     * answers null for it.
     *
     * The checkbox is the reader's (#1195): on by default, because the sender
     * chose the password and can open what comes back, and off for whoever
     * wants a plain copy. It is only shown when there is a password to keep,
     * so a hidden one is never read as a choice.
     *
     * AES-256 whatever the original used, pdf-lib's default. Re-encrypting a
     * 2005 RC4 file with RC4 would keep a cipher that is broken, for the sake
     * of viewers older than the ones that already read AES-256.
     */
    #protect(doc) {
        const password = this.viewer.documentPassword();

        if (null === password || (this.hasKeepTarget && false === this.keepTarget.checked)) {
            return;
        }

        const options = protectionFor(password);

        if (null !== options) {
            doc.encrypt(options);
        }
    }

    /** Hand bytes to the browser as a download, under the name given. */
    #offer(bytes, filename) {
        this._releaseDownload();
        this._downloadUrl = URL.createObjectURL(new Blob([bytes], { type: "application/pdf" }));

        const link = document.createElement("a");

        link.href = this._downloadUrl;
        link.download = filename;
        link.click();
    }

    /**
     * Clamped between the pad's own height and most of the reader, then
     * re-backed with what is drawn kept in place.
     */
    #setInkHeight(wanted) {
        const most = this.element.getBoundingClientRect().height * this.constructor.INK_MAX_SHARE;
        const least = this.constructor.INK_MIN_HEIGHT;
        const height = Math.round(Math.max(least, Math.min(wanted, Math.max(least, most))));

        if (height === Math.round(this.inkTarget.getBoundingClientRect().height)) {
            return;
        }

        this.inkTarget.style.height = `${height}px`;
        this.#prepareInk(true);
    }

    /**
     * Sized to what it is shown at, backed at four times that.
     *
     * Resizing a canvas wipes it, so `keep` copies the ink out first and puts
     * it back at the top left, unscaled: a stroke is the size it was drawn at,
     * and the pad only grows or shrinks around it.
     */
    #prepareInk(keep = false) {
        const canvas = this.inkTarget;
        const box = canvas.getBoundingClientRect();
        const scale = this.constructor.SUPERSAMPLE;
        let previous = null;

        if (keep && canvas.width > 0 && canvas.height > 0) {
            previous = document.createElement("canvas");
            previous.width = canvas.width;
            previous.height = canvas.height;
            previous.getContext("2d").drawImage(canvas, 0, 0);
        }

        canvas.width = Math.round(box.width * scale);
        canvas.height = Math.round(box.height * scale);

        const context = canvas.getContext("2d");

        context.clearRect(0, 0, canvas.width, canvas.height);

        if (null !== previous) {
            context.drawImage(previous, 0, 0);
        }

        context.lineWidth = 2.5 * scale;
        context.lineCap = "round";
        context.lineJoin = "round";
        // Ink, not theme colour: this is going onto somebody else's document,
        // where the reader's chosen accent has no meaning.
        context.strokeStyle = "#111827";
    }

    #inkPoint(event) {
        const box = this.inkTarget.getBoundingClientRect();
        const scale = this.inkTarget.width / box.width;

        return [(event.clientX - box.left) * scale, (event.clientY - box.top) * scale];
    }

    /**
     * The ink, trimmed to itself, as a PNG.
     *
     * Untrimmed it carries the whole empty pad, so the mark lands wherever
     * inside the placement box it happened to be drawn rather than where the
     * box was put — and it is mostly transparent padding either way.
     */
    async #captureInk() {
        const canvas = this.inkTarget;
        const context = canvas.getContext("2d");
        const bounds = trimAlpha(context.getImageData(0, 0, canvas.width, canvas.height));

        if (null === bounds) {
            return null;
        }

        const cut = document.createElement("canvas");

        cut.width = bounds.width;
        cut.height = bounds.height;
        cut.getContext("2d").drawImage(
            canvas,
            bounds.left, bounds.top, bounds.width, bounds.height,
            0, 0, bounds.width, bounds.height,
        );

        const blob = await new Promise((resolve) => cut.toBlob(resolve, "image/png"));

        return {
            bytes: await blob.arrayBuffer(),
            url: URL.createObjectURL(blob),
            ratio: bounds.width / bounds.height,
        };
    }

    /**
     * The document with every stamp drawn into it, as bytes.
     *
     * The placements are converted here and not before: the reader may have
     * been zoomed or the window resized since a box was put down, and a box on
     * screen is only ever a view of where it goes. One image per stamp, even
     * when two carry the same signature — embedding is per stamp so that a
     * stamp removed before this never leaves an orphan image in the file.
     */
    async #flatten() {
        if (true === this._busy || 0 === this._stamps.length) {
            return null;
        }

        this._busy = true;

        try {
            const { degrees } = await import("@cantoo/pdf-lib");

            const doc = await this.#openDocument();
            const pages = doc.getPages();

            for (const stamp of this._stamps) {
                const slot = this.viewer.pageAt(stamp.placement.page);
                const page = pages[stamp.placement.page - 1];

                // Back into client coordinates at the last moment, because
                // that is what the viewport transform is expressed in.
                const canvas = slot.canvas.getBoundingClientRect();
                const box = this.#box(slot.canvas, stamp);

                const rect = pdfRect(this.viewer.displayViewport(slot), canvas, {
                    left: canvas.left + (box.left - slot.canvas.offsetLeft),
                    top: canvas.top + (box.top - slot.canvas.offsetTop),
                    width: box.width,
                    height: box.height,
                });

                const anchor = stampAnchor(rect, page.getRotation().angle);
                const png = await doc.embedPng(stamp.image.bytes);

                page.drawImage(png, {
                    x: anchor.x,
                    y: anchor.y,
                    width: anchor.width,
                    height: anchor.height,
                    rotate: degrees(anchor.rotate),
                });
            }

            // Last, so the stamps are inside what gets encrypted.
            this.#protect(doc);

            return await doc.save();
        } catch (error) {
            console.error("[pdf-sign]", error);

            return null;
        } finally {
            this._busy = false;
        }
    }

    // ── Private: placing ──────────────────────────────────────────────────

    /** Can anything be written on this document? Says why not, when not. */
    async #mayWrite() {
        const refusal = await this.#refusal();

        if (null !== refusal) {
            this.reasonTarget.textContent = refusal;
            this.reasonTarget.hidden = false;

            return false;
        }

        this.reasonTarget.hidden = true;

        return true;
    }

    /**
     * Hold an image ready to be put down, with a ghost of it under the pointer.
     *
     * Escape is listened for on the window, in the CAPTURE phase. The dialog
     * closes on Escape from a document listener, and a plain keydown action
     * here would run after it — so Escape would close the whole reader instead
     * of putting the stamp back. Capturing on the window runs first and stops
     * the event there. Enter puts the stamp in the middle of the page being
     * read, which is the way to place one without a pointer.
     */
    #arm(image, kind) {
        this.#disarm();

        const ghost = this.#stampElement(image);

        ghost.dataset.ghost = "";
        ghost.hidden = true;
        ghost.classList.add("pointer-events-none", "opacity-60");
        ghost.querySelectorAll("[data-resize], [data-remove]").forEach((node) => node.remove());
        this.stampsTarget.append(ghost);

        this._armed = { image, kind, ghost };
        this.surfaceTarget.classList.add("cursor-crosshair");
        this.placingTarget.hidden = false;

        window.addEventListener("keydown", this._onKey, { capture: true });
    }

    /** Put the armed image back without placing it. Its image goes with it. */
    #disarm() {
        if (null === this._armed) {
            return;
        }

        window.removeEventListener("keydown", this._onKey, { capture: true });

        URL.revokeObjectURL(this._armed.image.url);
        this._armed.ghost.remove();
        this._armed = null;
        this.surfaceTarget.classList.remove("cursor-crosshair");
        this.placingTarget.hidden = true;
    }

    #armedKey(event) {
        if ("Escape" === event.key) {
            event.preventDefault();
            event.stopPropagation();

            this.#disarm();

            return;
        }

        if ("Enter" === event.key && false === event.isComposing) {
            const slot = this.viewer?.currentPage();

            if (null === slot || undefined === slot) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            const box = slot.canvas.getBoundingClientRect();

            this.#place(this._armed, this.#centredAt({ slot, x: 0.5, y: 0.5, box }, this._armed));
        }
    }

    /** Turn the armed image into a placed stamp, and stop placing. */
    #place(armed, placement) {
        const element = this.#stampElement(armed.image);
        const stamp = { image: armed.image, placement, element };

        this._stamps.push(stamp);
        this.stampsTarget.append(element);

        // Not #disarm()'s revoke: the image now belongs to the placed stamp.
        window.removeEventListener("keydown", this._onKey, { capture: true });
        armed.ghost.remove();
        this._armed = null;
        this.surfaceTarget.classList.remove("cursor-crosshair");
        this.placingTarget.hidden = true;

        this.#drawStamp(stamp);
        this.sheetTarget.hidden = false;
    }

    /**
     * The page under a point, and where on it the point is, as fractions.
     *
     * Asked of the canvases' boxes rather than of event.target: the ghost and
     * the placed stamps sit over the pages, and a click on top of a stamp is
     * still a click on the page under it.
     */
    #pageAtPoint(clientX, clientY) {
        for (let number = 1; null !== (this.viewer?.pageAt(number) ?? null); number += 1) {
            const slot = this.viewer.pageAt(number);
            const box = slot.canvas.getBoundingClientRect();

            if (clientX >= box.left && clientX <= box.right && clientY >= box.top && clientY <= box.bottom) {
                return {
                    slot,
                    box,
                    x: (clientX - box.left) / box.width,
                    y: (clientY - box.top) / box.height,
                };
            }
        }

        return null;
    }

    /**
     * A placement centred on a point of a page, kept on the page.
     *
     * A signature is a sixth of the page wide. Text is TEXT_POINTS tall, so a
     * date is the size of the form's own print rather than the size of a
     * signature; its width follows from its image's proportions.
     */
    #centredAt(hit, armed) {
        const canvas = hit.slot.canvas;
        let width = this.constructor.SIGNATURE_WIDTH;

        if ("text" === armed.kind) {
            const viewport = this.viewer.displayViewport(hit.slot);
            const pageHeightPoints = viewport.height / viewport.scale;
            const height = this.constructor.TEXT_POINTS / pageHeightPoints;

            width = (height * canvas.offsetHeight * armed.image.ratio) / canvas.offsetWidth;
        }

        width = Math.min(width, 1);

        const height = (width * canvas.offsetWidth) / armed.image.ratio / canvas.offsetHeight;
        const clamp = (value, size) => Math.min(Math.max(value, 0), Math.max(1 - size, 0));

        return {
            page: hit.slot.number,
            x: clamp(hit.x - width / 2, width),
            y: clamp(hit.y - height / 2, height),
            width,
        };
    }

    /** One stamp's element, from the template, carrying its image. */
    #stampElement(image) {
        const element = this.stampTemplateTarget.content.firstElementChild.cloneNode(true);

        element.style.backgroundImage = `url(${image.url})`;
        element.dataset.ratio = String(image.ratio);

        return element;
    }

    #stampOf(element) {
        return this._stamps.find((stamp) => stamp.element === element) ?? null;
    }

    /** A stamp's box in the reader, from its placement and its page's size. */
    #box(canvas, stamp) {
        const width = stamp.placement.width * canvas.offsetWidth;

        return {
            left: canvas.offsetLeft + stamp.placement.x * canvas.offsetWidth,
            top: canvas.offsetTop + stamp.placement.y * canvas.offsetHeight,
            width,
            height: width / stamp.image.ratio,
        };
    }

    #drawBox(element, canvas, placement) {
        const box = this.#box(canvas, { placement, image: { ratio: Number(element.dataset.ratio) } });

        element.style.left = `${box.left}px`;
        element.style.top = `${box.top}px`;
        element.style.width = `${box.width}px`;
        element.style.height = `${box.height}px`;
    }

    #drawStamp(stamp) {
        const slot = this.viewer?.pageAt(stamp.placement.page);

        if (null === slot || undefined === slot) {
            return;
        }

        this.#drawBox(stamp.element, slot.canvas, stamp.placement);
        stamp.element.hidden = false;
    }

    #drawStamps() {
        for (const stamp of this._stamps) {
            this.#drawStamp(stamp);
        }
    }

    /** The reader's page stack, which the stamps sit beside. */
    #stack() {
        return this.surfaceTarget.querySelector('[data-mail--pdf-viewer-target="stack"]');
    }

    /**
     * One line of text, drawn as an image the way ink is captured.
     *
     * An image rather than pdf-lib's drawText(), for two reasons. Placing,
     * dragging, resizing and flattening then go through the code that already
     * does it for a signature, with nothing to keep in step. And drawText()
     * with the standard fonts writes WinAnsi only, so a name in Japanese, or a
     * date in a script plMail is translated into, would fail to save; the
     * browser draws any script the reader can type.
     *
     * In the interface's own font, in ink: the same dark grey as a signature,
     * not the theme's text colour, because this is going onto somebody else's
     * document. The cost is that the text cannot be selected in the signed
     * copy, which a stamp next to a signature does not need.
     */
    async #renderText(text) {
        const size = this.constructor.TEXT_PIXELS;
        const font = `${size}px ${getComputedStyle(this.element).fontFamily}`;
        const measure = document.createElement("canvas").getContext("2d");

        measure.font = font;

        const pad = Math.round(size * 0.08);
        const canvas = document.createElement("canvas");

        canvas.width = Math.ceil(measure.measureText(text).width) + pad * 2;
        canvas.height = Math.ceil(size * 1.3);

        const context = canvas.getContext("2d");

        context.font = font;
        context.fillStyle = "#111827";
        context.textBaseline = "middle";
        context.fillText(text, pad, canvas.height / 2);

        const blob = await new Promise((resolve) => canvas.toBlob(resolve, "image/png"));

        return {
            bytes: await blob.arrayBuffer(),
            url: URL.createObjectURL(blob),
            ratio: canvas.width / canvas.height,
        };
    }

    /** An object URL is a document-lifetime reference until it is revoked. */
    _releaseDownload() {
        if (undefined !== this._downloadUrl && null !== this._downloadUrl) {
            URL.revokeObjectURL(this._downloadUrl);
            this._downloadUrl = null;
        }
    }
}

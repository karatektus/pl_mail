import { Controller } from "@hotwired/stimulus";

/**
 * Reads a PDF attachment in the browser.
 *
 * | Values  |                                                              |
 * |---------|--------------------------------------------------------------|
 * | src     | the attachment route the bytes are fetched from              |
 * | assets  | {lib, worker, cMaps, fonts, wasm} — see App\Twig\PdfJsExtension |
 * | failedText | what to say when the document will not open, translated  |
 * | lockedText | what to say when the reader declined to give a password   |
 *
 * | Targets        |                                                       |
 * |----------------|-------------------------------------------------------|
 * | stack          | where the page canvases go                            |
 * | pages          | the "3 / 12" position readout                         |
 * | scroller       | the scroll box, watched to know which page is showing |
 * | status         | the spinner, and where a failure is explained         |
 * | unlock         | the password form, for a document that needs one      |
 * | password       | its field                                             |
 * | wrong          | the line that says the last password did not open it  |
 *
 * | Events                  |                                                |
 * |-------------------------|------------------------------------------------|
 * | mail--pdf-viewer:opened | the pages are drawn; detail.locked: a password opened them, detail.encrypted: the file is encrypted at all |
 *
 * WHY THE LIBRARY IS IMPORTED FROM A VARIABLE
 *
 * `import(this.assetsValue.lib)` rather than a literal path, for two reasons.
 * AssetMapper's JavaScriptImportPathCompiler matches `import(` followed by a
 * quoted string and would try to resolve it — pdf.js is deliberately outside
 * the asset map (it needs directory prefixes, which digested filenames cannot
 * be), so a literal would warn at build time and resolve to nothing. And it is
 * 4.7 MB: parsing that on every page that merely CONTAINS a PDF chip would be
 * absurd, so it loads when a reader is actually opened. The emoji picker makes
 * the same trade and says so.
 *
 * WHY useWasm IS FALSE
 *
 * pdf.js 6 decodes JBIG2, JPEG 2000 and ICC colour with WebAssembly, and the
 * enforced Content-Security-Policy carries no 'wasm-unsafe-eval', so
 * instantiating it throws. The package ships pure-JS fallbacks and the loader
 * takes them when this is false. Setting it explicitly matters beyond speed:
 * *attempting* WASM logs a violation on every scanned document, which would
 * fail csp.spec.ts and teach everyone to ignore that test.
 *
 * The worker is same-origin, which is the other half of staying inside the
 * policy — pdf.js only reaches for a `blob:` worker wrapper on the cross-origin
 * branch, and a blob: worker is exactly what `default-src 'self'` refuses. This
 * controller constructs that worker itself and hands it over as
 * GlobalWorkerOptions.workerPort, so that closing the reader can terminate it
 * outright rather than asking it to stand down. See disconnect().
 *
 * A DOCUMENT THAT NEEDS A PASSWORD
 *
 * pdf.js asks for it through the loading task's onPassword and waits: the load
 * promise neither resolves nor rejects until it is answered. Without a handler
 * it rejects with a PasswordException instead, which is what this reader used
 * to show as "could not be opened" — true, and no help to somebody holding the
 * password their bank sent them in the same mail.
 *
 * The password never leaves this page. It is not posted and not stored, and
 * the field is emptied as soon as it has been handed over: the decrypting is
 * done in the worker, on bytes that are already here.
 *
 * It is KEPT, in this controller, for as long as the reader is open (#1195),
 * and handed to mail--pdf-sign through documentPassword(). pdf-lib cannot read
 * the document without it, and signing a protected document or saving it
 * without the password both have to open it a second time. The two other
 * places it could have come from are both worse: asking again in the signing
 * layer means typing it twice, and pdf.js gives no way back to a password it
 * accepted. disconnect() drops it, so closing the reader forgets it.
 */
export default class extends Controller {
    static targets = ["stack", "pages", "scroller", "status", "unlock", "password", "wrong"];
    static values = { src: String, assets: Object, failedText: String, lockedText: String };

    async connect() {
        this._doc = null;
        this._scale = 1.2;
        // Until the reader zooms in, a page wider than the reader is shrunk to
        // fit it. See #buildPages().
        this._fitted = true;
        this._pages = [];
        this._rendering = null;
        this._closed = false;
        this._port = null;
        this._task = null;
        this._answer = null;
        this._declined = false;
        this._password = null;
        this._current = 1;

        // Scrolling changes which page is showing, and so does a change of the
        // reader's size, which scrolls nothing.
        this._onScroll = () => this.#followPosition();
        this.scrollerTarget.addEventListener("scroll", this._onScroll, { passive: true });
        this._resized = new ResizeObserver(this._onScroll);
        this._resized.observe(this.scrollerTarget);

        try {
            await this.#load();
        } catch (error) {
            // Declining is answered by rejecting pdf.js's request, and the load
            // fails with that — which is the reader's choice, not a fault, and
            // gets its own wording rather than "could not be opened".
            if (true === this._declined) {
                this.#fail(null, this.lockedTextValue, "fa-lock");
            } else if (false === this._closed) {
                this.#fail(error);
            }
        }
    }

    disconnect() {
        this._observer?.disconnect();
        this._resized.disconnect();
        this.scrollerTarget.removeEventListener("scroll", this._onScroll);
        this._closed = true;

        // The modal empties its frame on close, so without this every open
        // leaves a worker process behind.
        //
        // Cancelling first is not tidiness: destroy() tears the pages down and
        // waits on any operator list still in flight. Note that destroy() is on
        // the LOADING TASK — PDFDocumentProxy has no such method, and calling it
        // there throws synchronously, which is a silent no-op inside a
        // disconnect() nobody awaits.
        for (const slot of this._pages) {
            slot.task?.cancel();
            slot.task = null;
        }

        this._task?.destroy().catch(() => {});
        this._task = null;
        this._doc = null;
        this._pages = [];
        this._password = null;

        // And then the port is terminated regardless. destroy() asks the worker
        // to stand down over the message channel and waits for the reply; that
        // handshake does not come back once the modal has emptied its frame, so
        // relying on it leaves the process alive for the rest of the session.
        // Owning the port is what makes the teardown ours to guarantee.
        if (null !== this._port) {
            if (this._pdfjs?.GlobalWorkerOptions.workerPort === this._port) {
                this._pdfjs.GlobalWorkerOptions.workerPort = null;
            }

            this._port.terminate();
            this._port = null;
        }
    }

    /** Hand the typed password to pdf.js, which answers by loading or asking again. */
    unlock(event) {
        event.preventDefault();

        if (null === this._answer) {
            return;
        }

        const answer = this._answer;
        const password = this.passwordTarget.value;

        // Remembered before pdf.js has said whether it is right. A wrong one
        // brings the form back and the next answer replaces it, so once the
        // document opens this is the password that opened it.
        this._answer = null;
        this._password = password;
        this.passwordTarget.value = "";
        this.unlockTarget.hidden = true;
        this.statusTarget.hidden = false;

        answer(password);
    }

    /** Give up on the password; the download link is still there. */
    decline(event) {
        event?.preventDefault();

        if (null === this._answer) {
            return;
        }

        const answer = this._answer;

        this._answer = null;
        this._declined = true;
        this.passwordTarget.value = "";
        this.unlockTarget.hidden = true;

        answer(new Error("password declined"));
    }

    zoomIn() {
        this.#zoomBy(0.25);
    }

    zoomOut() {
        this.#zoomBy(-0.25);
    }

    // ── What the signing layer needs ──────────────────────────────────────
    //
    // A small deliberate surface rather than mail--pdf-sign reading this
    // controller's fields. The two are separate controllers on one element so
    // that reading a PDF does not depend on the code for writing on one; that
    // is only true while the boundary between them is something either side
    // could be rewritten behind.

    /**
     * The document exactly as it arrived.
     *
     * pdf.js DETACHES the ArrayBuffer it is handed as `data`, which is why the
     * loader gives it a copy. This is the original, and it is what pdf-lib has
     * to be given: reading the bytes back out of pdf.js is not possible, and
     * re-fetching them would be a second download of a file already in memory.
     */
    documentBytes() {
        return this._original;
    }

    /**
     * The password that opened the document, or null when none was asked for.
     *
     * Null only once the document is open. Before that, or after the reader
     * declined, a protected document has no usable password and this says so
     * with null too — mail--pdf-sign tells those apart through isOpen().
     */
    documentPassword() {
        return null === this._doc ? null : this._password;
    }

    /** Whether the pages are on screen, which is what writing on them needs. */
    isOpen() {
        return null !== this._doc;
    }

    /** The page the reader is looking at, or null before anything is drawn. */
    currentPage() {
        // Asked of the layout, not remembered: a scroll event arrives a frame
        // after the scroll, and Enter puts a signature on this page.
        this.#followPosition();

        return this._pages[this._current - 1] ?? null;
    }

    /** One page by its number, which is 1-based as the reader counts them. */
    pageAt(number) {
        return this._pages[number - 1] ?? null;
    }

    /**
     * The viewport a page is currently DISPLAYED at.
     *
     * At the CSS scale, never the render scale: the render viewport carries the
     * device pixel ratio, and geometry taken from it would place every stamp at
     * half size on a Retina display.
     *
     * A page shrunk to fit is smaller on screen than this, in proportion. The
     * geometry scales by the canvas's own box, so that needs nothing here.
     */
    displayViewport(slot) {
        return slot.page.getViewport({ scale: this._scale });
    }

    // ── Private ───────────────────────────────────────────────────────────

    async #load() {
        const assets = this.assetsValue;
        const pdfjs = await import(assets.lib);
        this._pdfjs = pdfjs;

        // Constructed here rather than left to GlobalWorkerOptions so that
        // disconnect() has something it can terminate outright — see there.
        // A module worker from a same-origin URL is also the branch that keeps
        // pdf.js away from its `blob:` wrapper, which the policy refuses.
        this._port = new Worker(assets.worker, { type: "module" });

        pdfjs.GlobalWorkerOptions.workerSrc = assets.worker;
        pdfjs.GlobalWorkerOptions.workerPort = this._port;

        const response = await fetch(this.srcValue, { credentials: "same-origin" });

        if (false === response.ok) {
            throw new Error(`attachment responded ${response.status}`);
        }

        // Kept whole. pdf.js DETACHES the buffer it is given as `data`, and the
        // signing step needs the original bytes afterwards — so it gets a copy
        // and this keeps the original.
        this._original = await response.arrayBuffer();

        this._task = pdfjs.getDocument({
            data: this._original.slice(0),
            cMapUrl: assets.cMaps,
            cMapPacked: true,
            standardFontDataUrl: assets.fonts,
            wasmUrl: assets.wasm,
            useWasm: false,
            // Nothing in a mail attachment gets to run its own JavaScript.
            enableScripting: false,
        });

        this._task.onPassword = (answer, reason) => this.#askPassword(answer, reason);

        this._doc = await this._task.promise;

        this.statusTarget.hidden = true;
        this.pagesTarget.classList.remove("hidden");

        await this.#buildPages();

        // An event rather than mail--pdf-sign asking: that controller offers
        // "Download unlocked" for an encrypted document and the keep-password
        // choice for one a password opened, and nothing else tells it when
        // the answer is known. pdf.js's own metadata says whether the file is
        // encrypted, which keeps pdf-lib from loading just to find out: a
        // document that only restricts printing opens without a password and
        // is encrypted all the same.
        const { info } = await this._doc.getMetadata();

        this.dispatch("opened", {
            detail: {
                locked: null !== this._password,
                encrypted: null !== (info?.EncryptFilterName ?? null),
            },
        });

        // Also a state on the element, for the browser specs: an absence
        // ("no unlocked download for this one") can only be asserted once
        // the event that would have shown it has been and gone.
        this.element.toggleAttribute("data-pdf-opened", true);
    }

    /**
     * One placeholder per page, sized before anything is drawn.
     *
     * Sized up front so the scrollbar is honest from the first paint: a stack
     * that grows as pages render moves the document under the reader, and on a
     * long file it never settles.
     *
     * The height is never given in pixels. It follows from the width through
     * aspect-ratio, because `max-w-full` narrows a page the reader has no room
     * for and a fixed height would then squash it sideways. The ratio is
     * written out rather than left to the canvas, whose own is that of a
     * backing store #watch() empties.
     */
    async #buildPages() {
        this.stackTarget.replaceChildren();
        this._pages = [];

        for (let number = 1; number <= this._doc.numPages; number += 1) {
            const page = await this._doc.getPage(number);
            const viewport = page.getViewport({ scale: this._scale });

            const canvas = document.createElement("canvas");
            canvas.className = "block shadow-sm bg-white";
            canvas.classList.toggle("max-w-full", this._fitted);
            canvas.style.width = `${viewport.width}px`;
            canvas.style.aspectRatio = `${viewport.width} / ${viewport.height}`;
            canvas.dataset.page = String(number);

            this.stackTarget.appendChild(canvas);
            this._pages.push({ number, page, canvas, rendered: false, task: null });
        }

        this.#watch();
        this.#followPosition();
    }

    /**
     * Render only what is near the viewport, and release what is far from it.
     *
     * A 200-page document at two megapixels a page is a gigabyte of canvas if
     * every page is kept. Releasing is `canvas.width = 0`, which is the only
     * thing that actually frees the backing store.
     */
    #watch() {
        this._observer?.disconnect();

        this._observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    const number = Number(entry.target.dataset.page);
                    const slot = this._pages[number - 1];

                    if (undefined === slot) {
                        continue;
                    }

                    if (true === entry.isIntersecting) {
                        // A cancelled page is the normal outcome of closing
                        // the reader mid-draw, not a fault worth a console.
                        void this.#render(slot).catch((error) => {
                            if (false === this._closed) {
                                console.error("[pdf-viewer]", error);
                            }
                        });
                    } else if (true === slot.rendered) {
                        // Out of the margin is far enough. Counting pages from
                        // the current one kept every page of a zoomed document,
                        // where the margin is less than three pages deep.
                        slot.canvas.width = 0;
                        slot.rendered = false;
                    }
                }
            },
            { root: this.scrollerTarget, rootMargin: "200% 0px" },
        );

        for (const slot of this._pages) {
            this._observer.observe(slot.canvas);
        }
    }

    /**
     * One page onto its canvas.
     *
     * Serialised: pdf.js allows concurrent render tasks, but a burst of them
     * from a fast scroll competes for the same worker and finishes slower than
     * doing them in turn.
     */
    async #render(slot) {
        if (true === slot.rendered) {
            return;
        }

        slot.rendered = true;

        this._rendering = Promise.resolve(this._rendering).then(async () => {
            // Released again while it waited its turn, by a fast scroll.
            if (true === this._closed || false === slot.rendered) {
                return;
            }

            // The backing store is drawn at device resolution; the CSS size
            // #buildPages() set stays in layout pixels. Capped, because a 3×
            // phone would otherwise ask for nine times the pixels.
            const ratio = Math.min(window.devicePixelRatio || 1, 2);
            const rendered = slot.page.getViewport({ scale: this._scale * ratio });

            slot.canvas.width = Math.round(rendered.width);
            slot.canvas.height = Math.round(rendered.height);

            slot.task = slot.page.render({ canvas: slot.canvas, viewport: rendered });

            try {
                await slot.task.promise;
            } catch (error) {
                slot.rendered = false;
                throw error;
            } finally {
                slot.task = null;
            }
        });

        await this._rendering;
    }

    /**
     * One step larger or smaller than the pages are SHOWN, between 0.5 and 4.
     *
     * Zooming in stops fitting the pages to the reader: past its width they
     * scroll. Zooming out keeps the fit, or a landscape page, shrunk further
     * than the portrait ones beside it, would grow on the way down.
     */
    async #zoomBy(step) {
        if (null === this._doc) {
            return;
        }

        const shown = this.#shownScale();
        const scale = Math.min(Math.max(shown + step, 0.5), 4);

        // At a limit already, or shown below the smallest scale because the
        // window is that narrow, where clamping would turn the step around.
        if (Math.sign(scale - shown) !== Math.sign(step)) {
            return;
        }

        this._scale = scale;
        this._fitted = this._fitted && step < 0;

        for (const slot of this._pages) {
            slot.rendered = false;
            slot.canvas.width = 0;
        }

        await this.#buildPages();
    }

    /**
     * The scale the pages are on screen at, which fitting makes smaller than
     * the one they were asked for. The largest, where pages are fitted by
     * different amounts, so that zooming in makes every one of them larger.
     */
    #shownScale() {
        if (false === this._fitted || 0 === this._pages.length) {
            return this._scale;
        }

        return Math.max(...this._pages.map((slot) => (
            slot.canvas.getBoundingClientRect().width / slot.page.getViewport({ scale: 1 }).width
        )));
    }

    /**
     * Work out which page is showing, and say so in the readout.
     *
     * The one with the largest share of its height in view; the first of them
     * when several are wholly visible. The share and not the pixels, or a short
     * page after a long one would never be the current page.
     *
     * Not taken from #watch(): its margin reaches two screens past the reader,
     * so it reports pages nobody is looking at yet.
     */
    #followPosition() {
        if (null === this._doc || 0 === this._pages.length) {
            return;
        }

        const frame = this.scrollerTarget.getBoundingClientRect();
        let current = this._pages[0].number;
        let largest = 0;

        for (const slot of this._pages) {
            const box = slot.canvas.getBoundingClientRect();
            const shown = Math.min(box.bottom, frame.bottom) - Math.max(box.top, frame.top);
            const share = shown / box.height;

            // More than a rounding error larger, so that two whole pages tie.
            if (share > largest + 0.001) {
                largest = share;
                current = slot.number;
            }
        }

        this._current = current;
        this.pagesTarget.textContent = `${current} / ${this._doc.numPages}`;
    }

    /**
     * Show the password form, saying so when the last attempt was wrong.
     *
     * Called once with NEED_PASSWORD and then again with INCORRECT_PASSWORD
     * for every miss; pdf.js keeps the load waiting in between, so there is
     * nothing to retry here, only the next answer to give.
     */
    #askPassword(answer, reason) {
        this._answer = answer;

        this.statusTarget.hidden = true;
        this.wrongTarget.hidden = this._pdfjs.PasswordResponses.INCORRECT_PASSWORD !== reason;
        this.unlockTarget.hidden = false;
        this.passwordTarget.focus();
    }

    #fail(error, message = this.failedTextValue, icon = "fa-triangle-exclamation") {
        if (null !== error) {
            console.error("[pdf-viewer]", error);
        }

        this.statusTarget.hidden = false;
        this.statusTarget.replaceChildren();

        const glyph = document.createElement("i");
        glyph.className = `fa-solid ${icon} text-2xl`;
        glyph.setAttribute("aria-hidden", "true");

        const text = document.createElement("p");
        text.className = "text-sm";
        text.textContent = message;

        this.statusTarget.append(glyph, text);
    }
}

/* stimulusFetch: 'lazy' */
import { Controller } from "@hotwired/stimulus";
import { InlineImageEditor } from "../../compose/image_editor.js";
import { EDITABLE_TYPES, dataUrl, readEdits, renderWithin, writeEdits } from "../../compose/image_edit.js";
import { showToast } from "../../toast.js";

/**
 * Pictures in a signature (#1354): put one in, and resize, crop and turn it.
 *
 * A picture comes in three ways: the toolbar's picture button, dropped onto
 * the editor, or pasted. It goes in as a `data:` source, because that is how a
 * signature already holds its pictures. SignatureImporter brings a remote logo
 * in that way, and MessageSendService turns every `data:` picture into an
 * inline part with a Content-ID on the way out (DataImageEmbedder), so the
 * recipient gets an attached image and no request to anybody's server. An
 * upload route and a stored part per picture would be a second way of holding
 * the same thing, for a field that is one paragraph of HTML.
 *
 * THE TOOLS ARE THE COMPOSER'S
 * ────────────────────────────
 * The frame, the handles, the turn buttons and the crop dialog are
 * compose/image_editor.js, and the recipe on the <img> and the pixels it makes
 * are compose/image_edit.js: the same code as in the compose body, so a crop
 * here is a crop there. What is this controller's is where the bytes live and
 * how heavy they may be.
 *
 * The bytes follow the width the picture is shown at (renderWithin()), not
 * the composer's Small … Full size, which the bar leaves out here: a signature
 * goes out with every mail, so a logo dragged small should weigh little. And
 * they stay under SignatureImporter's limits, 256 KB a picture and 768 KB a
 * signature: a picture too heavy at any quality, or one that would take the
 * signature over, is refused with a toast instead of being stored.
 *
 * THE ORIGINAL STAYS IN THE PAGE
 * ──────────────────────────────
 * Every edit is made again from the picture as it came in, so a crop can be
 * widened again and a picture dragged small can be dragged big again without
 * going soft. The original is kept here, in a map from the `src` each edit
 * produced to the picture it was made from, and not on the element (the
 * composer's sealed drafts use data-plmail-original): an attribute would be
 * posted with every save, a photo's worth of base64 for a signature of a few
 * kilobytes. A map keyed by `src` also follows undo, which puts back an older
 * <img> whose `src` is still in it.
 *
 * Saving ends it. The server's sanitiser drops the recipe attributes
 * (`data-pl-crop` and the others are composer markers, not signature ones),
 * and the panel comes back re-rendered, so after a save the stored picture is
 * the original the next edit starts from.
 *
 * | Targets | |
 * |---------|----------------------------------------------------------------|
 * | editor  | the contenteditable (shared with compose--compose-toolbar)     |
 * | input   | the hidden file input behind the picture button                |
 *
 * Values:
 *   i18n — the bar's labels (the composer's own strings) and the refusals
 */
export default class extends Controller {
    static targets = ["editor", "input"];

    static values = {
        i18n: { type: Object, default: {} },
    };

    connect() {
        this.originals = new Map();
        this.rendered = new Map();
        this.queue = Promise.resolve();
        this.range = null;

        // What every stored picture already is: its own bytes, at its recipe.
        this.#images().forEach((image) => this.rendered.set(image.getAttribute("src"), recipe(image)));

        this.imageEditor = new InlineImageEditor({
            editor: this.editorTarget,
            // The form: positioned, and not the editor's box, whose
            // overflow-hidden would cut off a bar under a picture at the foot.
            host: this.element,
            t: (key, fallback) => this.i18nValue[key] ?? fallback,
            editable: (image) => EDITABLE_DATA_URI.test(image.getAttribute("src") ?? ""),
            original: (image) => this.#original(image),
            changed: (image) => this.#queue(() => this.#apply(image)),
            failed: (message) => showToast(message, { type: "error" }),
            sizes: false,
        });

        this.onPaste = (event) => this.paste(event);
        this.onDrop = (event) => this.drop(event);
        this.onDragOver = (event) => this.dragover(event);
        this.onHistory = (event) => this.#history(event);
        this.editorTarget.addEventListener("paste", this.onPaste);
        this.editorTarget.addEventListener("drop", this.onDrop);
        this.editorTarget.addEventListener("dragover", this.onDragOver);
        this.editorTarget.addEventListener("input", this.onHistory);
    }

    disconnect() {
        this.imageEditor?.destroy();
        this.editorTarget.removeEventListener("paste", this.onPaste);
        this.editorTarget.removeEventListener("drop", this.onDrop);
        this.editorTarget.removeEventListener("dragover", this.onDragOver);
        this.editorTarget.removeEventListener("input", this.onHistory);
    }

    /** The picture button: the caret is kept, since the file picker takes focus away. */
    pick(event) {
        event?.preventDefault();
        this.range = this.#caret();
        this.inputTarget.click();
    }

    /** The file input's change event. */
    picked() {
        const files = Array.from(this.inputTarget.files ?? []);

        // Cleared first: the input sits inside the form, and a file left on
        // it would be posted with the signature.
        this.inputTarget.value = "";
        this.#insertAll(files);
    }

    dragover(event) {
        if (true === Array.from(event.dataTransfer?.types ?? []).includes("Files")) {
            event.preventDefault();
        }
    }

    /** Dropped pictures go where they were let go. Anything else is the browser's. */
    drop(event) {
        const files = pictures(event.dataTransfer?.files);

        if (0 === files.length) {
            return;
        }

        event.preventDefault();
        this.range = caretAt(event.clientX, event.clientY, this.editorTarget) ?? this.#caret();
        this.#insertAll(files);
    }

    /**
     * A pasted picture: a screenshot, or an image copied out of another app.
     * Text is left to the browser and the toolbar, as before.
     */
    paste(event) {
        const files = pictures(event.clipboardData?.files);

        if (0 === files.length) {
            return;
        }

        event.preventDefault();
        this.range = this.#caret();
        this.#insertAll(files);
    }

    // ── Private ───────────────────────────────────────────────────────────

    #insertAll(files) {
        for (const file of files) {
            this.#queue(() => this.#insert(file));
        }
    }

    /** One write at a time, so two pictures dropped together land in order. */
    #queue(work) {
        this.queue = this.queue.then(work).catch(() => this.#say("failed", "The picture could not be added"));

        return this.queue;
    }

    async #insert(file) {
        const type = (file.type || "").toLowerCase();

        if (false === EDITABLE_TYPES.includes(type) && "image/gif" !== type) {
            this.#say("unsupported", "Only PNG, JPEG, GIF and WebP pictures can go in a signature");

            return;
        }

        const image = document.createElement("img");

        image.alt = "";

        if ("image/gif" === type) {
            // A GIF is kept as it is: a browser cannot write one back, which
            // is also why the tools are not offered on it.
            if (file.size > MAX_IMAGE_BYTES) {
                this.#say("tooLarge", "This picture is too large for a signature");

                return;
            }

            image.src = await dataUrl(file);
            image.setAttribute("style", "max-width:100%");
        } else {
            const bitmap = await createImageBitmap(file, { imageOrientation: "from-image" });
            const edits = { rotate: 0, crop: null, displayWidth: Math.min(DEFAULT_WIDTH, bitmap.width), size: "" };

            bitmap.close();

            const bytes = await renderWithin(file, edits, LIMITS);

            if (null === bytes) {
                this.#say("tooLarge", "This picture is too large for a signature");

                return;
            }

            image.src = await dataUrl(bytes);
            writeEdits(image, edits);
            this.originals.set(image.src, file);
            this.rendered.set(image.src, recipe(image));
        }

        if (this.#weight() + dataBytes(image.src) > MAX_TOTAL_BYTES) {
            this.#say("tooMuch", "A signature can carry 768 KB of pictures in all");

            return;
        }

        this.#place(image);
    }

    /** At the caret, as one step for undo, like everything else typed here. */
    #place(image) {
        const editor = this.editorTarget;
        const selection = window.getSelection();

        editor.focus({ preventScroll: true });

        // Where the button, the drop or the paste left it; else the caret
        // the editor has now; else the end.
        const range = this.range ?? this.#caret();

        if (null !== range && editor.contains(range.commonAncestorContainer)) {
            selection?.removeAllRanges();
            selection?.addRange(range);
        } else {
            const end = document.createRange();

            end.selectNodeContents(editor);
            end.collapse(false);
            selection?.removeAllRanges();
            selection?.addRange(end);
        }

        let placed = false;

        try {
            placed = document.execCommand("insertHTML", false, image.outerHTML);
        } catch (_) {
            placed = false;
        }

        if (false === placed) {
            editor.append(image);
        }

        this.range = null;
        this.#sync();
    }

    /**
     * Make a picture's bytes match the recipe the bar just wrote on it, from
     * its original. Too heavy at any quality: the edit is taken back, so what
     * is on screen is still what a save would keep.
     */
    async #apply(image) {
        if (false === this.editorTarget.contains(image)) {
            return;
        }

        const before = image.getAttribute("src");

        if (this.rendered.get(before) === recipe(image)) {
            this.#sync();

            return;
        }

        const original = await this.#original(image);
        const bytes = await renderWithin(original, readEdits(image), LIMITS);

        if (null === bytes) {
            this.#say("tooLarge", "This picture is too large for a signature");
            document.execCommand("undo");

            return;
        }

        const url = await dataUrl(bytes);

        this.originals.set(url, original);
        this.rendered.set(url, recipe(image));
        image.setAttribute("src", url);
        this.#sync();
        image.addEventListener("load", () => this.imageEditor?.place(), { once: true });
    }

    /** The picture an <img> was last made from; a stored one is its own. */
    async #original(image) {
        const source = image.getAttribute("src") ?? "";

        if (true === this.originals.has(source)) {
            return this.originals.get(source);
        }

        const blob = await (await fetch(source)).blob();

        this.originals.set(source, blob);

        return blob;
    }

    /**
     * Undo and redo put back an <img>, `src` and recipe together, so it
     * normally matches already. One whose bytes were still being written when
     * it was taken back does not: make it again.
     */
    #history(event) {
        if ("historyUndo" !== event.inputType && "historyRedo" !== event.inputType) {
            return;
        }

        for (const image of this.#images()) {
            const source = image.getAttribute("src");

            if (true === this.originals.has(source) && this.rendered.get(source) !== recipe(image)) {
                this.#queue(() => this.#apply(image));
            }
        }
    }

    #images() {
        return Array.from(this.editorTarget.querySelectorAll("img"));
    }

    /** What the signature's pictures weigh now, in bytes. */
    #weight() {
        return this.#images().reduce((sum, image) => sum + dataBytes(image.getAttribute("src") ?? ""), 0);
    }

    #caret() {
        const selection = window.getSelection();

        if (null === selection || 0 === selection.rangeCount) {
            return null;
        }

        const range = selection.getRangeAt(0);

        return this.editorTarget.contains(range.commonAncestorContainer) ? range.cloneRange() : null;
    }

    /**
     * The hidden field follows the editor on `input`, which a changed `src`
     * does not fire. The toolbar's own handler does the syncing, so the
     * editor's clean-up rules apply here as everywhere.
     */
    #sync() {
        this.editorTarget.dispatchEvent(new Event("input", { bubbles: true }));
    }

    #say(key, fallback) {
        showToast(this.i18nValue[key] ?? fallback, { type: "error" });
    }
}

/** SignatureImporter::MAX_IMAGE_BYTES and MAX_TOTAL_BYTES, kept in step by hand. */
const MAX_IMAGE_BYTES = 256 * 1024;
const MAX_TOTAL_BYTES = 768 * 1024;

/**
 * The width a new picture is shown at, unless it is narrower: about what a
 * logo takes beside a name. The handles make it any other.
 */
const DEFAULT_WIDTH = 240;

/** Twice the widest a signature editor is, for a screen with twice the pixels. */
const LIMITS = Object.freeze({ maxEdge: 1600, maxBytes: MAX_IMAGE_BYTES });

/** The pictures the tools can write back; a GIF is not one. */
const EDITABLE_DATA_URI = /^data:image\/(?:png|jpeg|webp);base64,/i;

/** A recipe, width included: here the width decides the bytes too. */
function recipe(image) {
    const edits = readEdits(image);

    return `${edits.rotate}|${null === edits.crop ? "" : edits.crop.join(",")}|${edits.displayWidth}`;
}

function pictures(files) {
    return Array.from(files ?? []).filter((file) => (file.type || "").startsWith("image/"));
}

/** The bytes a base64 `data:` URL holds; 0 for any other source. */
function dataBytes(source) {
    const comma = source.indexOf(",");

    if (false === source.startsWith("data:") || -1 === comma) {
        return 0;
    }

    return Math.floor((source.length - comma - 1) * 3 / 4);
}

/** The caret under a point, in either browser's spelling of it, if it is in the editor. */
function caretAt(x, y, editor) {
    let range = null;

    if ("function" === typeof document.caretPositionFromPoint) {
        const position = document.caretPositionFromPoint(x, y);

        if (null !== position) {
            range = document.createRange();
            range.setStart(position.offsetNode, position.offset);
            range.collapse(true);
        }
    } else if ("function" === typeof document.caretRangeFromPoint) {
        range = document.caretRangeFromPoint(x, y);
    }

    return null !== range && editor.contains(range.commonAncestorContainer) ? range : null;
}

// assets/controllers/compose-toolbar_controller.js
import { Controller } from '@hotwired/stimulus';
import { liftAbove, visible } from '../../place_above.js';
import { showToast } from '../../toast.js';
import { HISTORY_QUOTE, OWN_QUOTE, OWN_QUOTE_STYLE } from '../../quote_markup.js';

export default class extends Controller {
    static targets = [
        'editor',
        'hiddenInput',
        'fontFamily',
        'fontSize',
        'boldBtn',
        'italicBtn',
        'underlineBtn',
        'quoteBtn',
        'colorSwatch',
        // The link popover and its two faces. See #openLinkPopover.
        'linkBtn',
        'linkPopover',
        'linkEdit',
        'linkView',
        'linkHeading',
        'linkUrl',
        'linkText',
        'linkError',
        'linkUnlink',
        'linkHref',
    ];

    static values = {
        // Translated server-side and handed over as one object, exactly as
        // compose--compose and ui--select take theirs. Nothing in this file
        // spells an English string it expects a user to read.
        i18n: { type: Object, default: {} },
    };

    // Keyed by the <option>'s value, not its label. The labels used to be the
    // keys, which meant they could never be translated: "Small" was both what
    // the German user read and what this map had to be looked up by.
    //
    // `command` is what execCommand('fontSize') takes and `keyword` what it
    // writes. The keyword stays in the editor, where app.css draws it at `em`:
    // rewriting it there would cut the browser's undo stack off from its own
    // edit. _cleanHtml() puts the em in what is saved and sent.
    static FONT_SIZES = {
        small:  { command: '1', keyword: 'x-small',  em: '0.8em' },
        normal: { command: '3', keyword: 'medium',   em: null },
        large:  { command: '5', keyword: 'x-large',  em: '1.3em' },
        huge:   { command: '6', keyword: 'xx-large', em: '1.8em' },
    };

    static FONT_FAMILIES = {
        sans:      'Arial, sans-serif',
        serif:     'Georgia, serif',
        monospace: '"Courier New", monospace',
    };

    /**
     * The schemes a link may carry, and deliberately the same four as
     * MailBodySanitizer::allowLinkSchemes(). Kept identical so the editor never
     * accepts an href the save would silently drop — a `javascript:` URL that
     * looked fine while writing and vanished on reload is a worse bug than a
     * refusal, because nothing tells the writer it happened.
     */
    static LINK_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /**
     * Elements a caret can be reported inside and nothing can be inserted
     * into. See _insertAtCaret().
     */
    static VOID_ELEMENTS = ['BR', 'IMG', 'HR'];

    static BLOCK_ELEMENTS = 'div, p, ul, ol, table, blockquote, pre, hr, h1, h2, h3, h4, h5, h6';

    /** Not the writer's lines: the answered message and the signature. */
    static NOT_OURS = '[data-quote-wrapped], [data-quoted], [data-pl-signature]';

    // Saved selection range — populated on editor blur so colour picker
    // and other focus-stealing controls can restore it before acting.
    #savedRange = null;

    // While the link popover is open the saved range is FROZEN. Focusing a
    // text field inside the popover blurs the editor, which fires the blur
    // handler, which would otherwise overwrite the very range the popover was
    // opened to act on — with whatever the selection had collapsed to. This is
    // the whole selection-preservation story in one flag.
    #rangeLocked = false;

    // The <a> the popover is currently about, if any. Non-null means "edit this
    // one in place"; null means "wrap the selection in a new one". Nesting an
    // anchor inside an anchor is not something a mail client should ever
    // produce, and execCommand('createLink') happily would.
    #linkAnchor = null;

    connect() {
        this._boundUpdateState = this._updateButtonState.bind(this);
        this._boundSyncInput   = this._syncHiddenInput.bind(this);
        this._boundSaveRange   = this._saveRange.bind(this);
        this._boundEditorClick = this._handleEditorClick.bind(this);
        this._boundOutside     = this._handleOutside.bind(this);
        this._boundEscape      = this._handleEscape.bind(this);
        this._boundSelection   = this._handleSelectionChange.bind(this);
        this._boundQuoteKeys   = this._handleQuoteKeys.bind(this);

        // Enter starts a new line, not a new paragraph (#807). A <p> carries
        // 1em above and below in every mail client, so a line per Enter
        // arrived as a gap per Enter — #790 made the editor show that gap
        // honestly, and people read it as Enter inserting two lines. A <div>
        // has no margin anywhere: one Enter is one line, in the editor and in
        // the recipient's inbox, which is how Gmail and Outlook write too.
        // Chromium and Firefox already default to div, Safari to div as well;
        // said once here so no browser has to be relied on. It only decides
        // what Enter makes where the caret is not already in a <p> — which is
        // why the writing space every body opens with is a <div> as well
        // (ComposeWindow, ReplyDraftBuilder). Real paragraphs, pasted or
        // loaded, stay paragraphs and keep their spacing.
        document.execCommand('defaultParagraphSeparator', false, 'div');

        if (this.hasEditorTarget) {
            this.editorTarget.addEventListener('keyup',   this._boundUpdateState);
            this.editorTarget.addEventListener('mouseup', this._boundUpdateState);
            this.editorTarget.addEventListener('input',   this._boundSyncInput);
            this.editorTarget.addEventListener('blur',    this._boundSaveRange);
            this.editorTarget.addEventListener('click',   this._boundEditorClick);
            this.editorTarget.addEventListener('keydown', this._boundQuoteKeys);
        }

        this.element.querySelectorAll('[data-compose--compose-toolbar-action]').forEach(btn => {
            btn.addEventListener('mousedown', e => e.preventDefault());
        });
    }

    disconnect() {
        if (this.hasEditorTarget) {
            this.editorTarget.removeEventListener('keyup',   this._boundUpdateState);
            this.editorTarget.removeEventListener('mouseup', this._boundUpdateState);
            this.editorTarget.removeEventListener('input',   this._boundSyncInput);
            this.editorTarget.removeEventListener('blur',    this._boundSaveRange);
            this.editorTarget.removeEventListener('click',   this._boundEditorClick);
            this.editorTarget.removeEventListener('keydown', this._boundQuoteKeys);
        }

        this._detachLinkListeners();
    }

    // ── Selection save / restore ──────────────────────────────────────

    _saveRange() {
        if (true === this.#rangeLocked) {
            return;
        }

        const sel = window.getSelection();
        if (sel && sel.rangeCount > 0) {
            this.#savedRange = sel.getRangeAt(0).cloneRange();
        } else {
            this.#savedRange = null;
        }
    }

    /**
     * Capture the selection RIGHT NOW, past the lock.
     *
     * Used at the moment a popover opens: the toolbar buttons cancel their own
     * mousedown, so the editor still holds the user's selection when the click
     * handler runs, and this is the last instant at which that is true.
     *
     * It does not itself LEAVE the lock on — _openLinkEditor sets it, before
     * it focuses a field and therefore before anything can blur the editor.
     * Capturing without opening (a surface with no popover in it) must not
     * leave the range frozen for the rest of the session.
     */
    _captureRange() {
        const locked = this.#rangeLocked;

        this.#rangeLocked = false;
        this._saveRange();
        this.#rangeLocked = locked;
    }

    _restoreRange() {
        this._focusEditor();
        if (!this.#savedRange) { return; }
        const sel = window.getSelection();
        sel.removeAllRanges();
        sel.addRange(this.#savedRange);
    }

    // ── Focus helper ──────────────────────────────────────────────────

    _focusEditor() {
        if (this.hasEditorTarget) {
            this.editorTarget.focus();
        }
    }

    // ── execCommand wrapper ───────────────────────────────────────────

    _exec(command, value = null) {
        this._focusEditor();
        document.execCommand(command, false, value);
        this._updateButtonState();
        this._syncHiddenInput();
    }

    /**
     * A typeface, size or colour, on the selection or on what is typed next.
     *
     * Written as CSS: without styleWithCSS these three make <font> tags. It is
     * a document-wide switch, so it goes back off, or bold would stop being a
     * <b>.
     */
    _execStyle(command, value) {
        this._restoreRange();
        document.execCommand('styleWithCSS', false, 'true');
        document.execCommand(command, false, value);
        document.execCommand('styleWithCSS', false, 'false');
        this._saveRange();
        this._syncHiddenInput();
    }

    // Replace `node` in the DOM with its own children (unwrap).
    _unwrapNode(node) {
        const parent = node.parentNode;
        if (!parent) { return; }
        while (node.firstChild) {
            parent.insertBefore(node.firstChild, node);
        }
        parent.removeChild(node);
    }

    // ── Formatting actions ────────────────────────────────────────────

    bold()      { this._exec('bold'); }
    italic()    { this._exec('italic'); }
    underline() { this._exec('underline'); }
    undo()      { this._exec('undo'); }
    redo()      { this._exec('redo'); }
    outdent()   { this._execIndent('outdent'); }
    indent()    { this._execIndent('indent'); }

    /**
     * With styleWithCSS Firefox indents by a margin. Without it, it writes a
     * bare <blockquote>, which nothing can tell from the answered message.
     */
    _execIndent(command) {
        this._focusEditor();
        document.execCommand('styleWithCSS', false, 'true');
        document.execCommand(command, false, null);
        document.execCommand('styleWithCSS', false, 'false');
        this._updateButtonState();
        this._syncHiddenInput();
    }

    alignLeft()    { this._exec('justifyLeft'); }
    alignCenter()  { this._exec('justifyCenter'); }
    alignRight()   { this._exec('justifyRight'); }
    alignJustify() { this._exec('justifyFull'); }

    /**
     * Paste as plain text (#807): the clipboard's text, one line per line, in
     * whatever formatting the caret is already in.
     *
     * The keyboard has this already — Shift-paste, which the paste handler
     * leaves to the browser — but a phone has no Shift, and the formatted paste
     * was the only one an iPhone could make. Safari asks before handing a page
     * the clipboard, with a small "Paste" bubble at the button; that bubble is
     * the permission, and declining it lands in the catch below.
     *
     * insertText rather than markup built here: it is the browser's own plain
     * paste, so a line break becomes a new line exactly as Shift-paste makes
     * it, and the paste is one step for undo.
     */
    async pastePlain() {
        this._captureRange();

        let text;

        try {
            text = await navigator.clipboard.readText();
        } catch {
            showToast(this._t('pastePlainDenied', 'The browser did not let plMail read the clipboard. Paste with Shift held down instead.'), { type: 'error' });

            return;
        }

        if ('' === text) {
            return;
        }

        this._restoreRange();
        document.execCommand('insertText', false, text.replace(/\r\n?/g, '\n'));
        this._updateButtonState();
        this._syncHiddenInput();
    }

    // ── Caret insertion ───────────────────────────────────────────────
    //
    // Emoji and inline images are the same operation: put a node where the
    // cursor was, not where the DOM happens to end. Both arrive from a control
    // that stole focus first — a picker panel, a file dialog, an upload that
    // took a second — so the saved range is the only record of where the user
    // was writing, and appending to the editor instead is the bug this exists
    // to avoid.

    /**
     * One emoji, as text.
     *
     * Deliberately the only way an emoji can enter the body: nothing here
     * watches what is typed, so `:)` stays `:)` and `:smile:` stays
     * `:smile:`. Auto-substitution rewrites what someone wrote, and a mail
     * client is the wrong place to guess.
     */
    insertEmoji(emoji) {
        if ('string' !== typeof emoji || '' === emoji) { return; }

        this._restoreRange();

        const sel = window.getSelection();

        if (null === sel || 0 === sel.rangeCount || false === this.editorTarget.contains(sel.anchorNode)) {
            sel?.selectAllChildren(this.editorTarget);
            sel?.collapseToEnd();
        }

        document.execCommand('insertText', false, emoji);
        this._saveRange();
        this._syncHiddenInput();
    }

    /**
     * An uploaded image, referenced by the part it was stored as.
     *
     * `src` is the attachment route so the editor can render it; `data-cid` is
     * the identity InlineImageRewriter turns back into `cid:` on save, which is
     * what the recipient's client resolves against the embedded part.
     */
    async insertInlineImage({ url, contentId }, placeholder = null) {
        if ('string' !== typeof url || '' === url) { return; }

        const img = document.createElement('img');

        img.setAttribute('src', url);
        img.setAttribute('style', 'max-width:100%');

        if ('string' === typeof contentId && '' !== contentId) {
            img.setAttribute('data-cid', contentId);
        }

        if (null === placeholder) {
            this._insertAtCaret(img);

            return;
        }

        // Loaded and decoded before it goes in. Put in straight away, the
        // picture painted in pieces as its bytes came — a band at a time, or
        // nothing and then everything — where the placeholder had stood
        // whole. decode() fetches it too; a picture that cannot be decoded
        // goes in anyway, as it always did.
        try {
            await img.decode();
        } catch (_) {
            // Shown as the browser can.
        }

        // Gone while the picture was on its way: the writer deleted it, and
        // with it the place the picture was meant for.
        if (false === placeholder.isConnected) {
            this._releasePreview(placeholder);

            return;
        }

        // Where the placeholder stands, not where the caret is now: the
        // writer may have typed on while the picture was on its way, and the
        // picture belongs where it was asked for.
        //
        // A caret left right after the placeholder — where inserting it put
        // the caret, and where it stays unless the writer moved on — would
        // fall back to before the picture as the placeholder goes, and the
        // next picture would land above this one.
        const after = document.createRange();
        after.setStartAfter(placeholder);
        after.collapse(true);

        const sel = window.getSelection();
        const atPlaceholder = (range) => null !== range && undefined !== range && true === range.collapsed
            && 0 === range.compareBoundaryPoints(Range.START_TO_START, after);
        const savedThere = atPlaceholder(this.#savedRange);
        const liveThere = null !== sel && sel.rangeCount > 0 && atPlaceholder(sel.getRangeAt(0));
        const previewed = 'previewed' in placeholder.dataset;

        placeholder.replaceWith(img);
        this._releasePreview(placeholder);

        const caret = document.createRange();
        caret.setStartAfter(img);
        caret.collapse(true);

        if (true === savedThere) {
            this.#savedRange = caret.cloneRange();
        }

        if (true === liveThere) {
            sel.removeAllRanges();
            sel.addRange(caret);
        }

        // The placeholder showed the picture blurred; it comes into focus
        // rather than being swapped. The Web Animations API leaves the style
        // attribute alone, so nothing of this reaches the saved body.
        if (true === previewed && false === window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            img.animate(
                [{ filter: `blur(${this.constructor.PREVIEW_BLUR_PX}px)` }, { filter: 'blur(0)' }],
                { duration: 450, easing: 'ease-out' },
            );
        }

        this._bodyChanged();
    }

    /**
     * How blurred the placeholder shows a picture that is still uploading,
     * and so where the picture's own unblur starts.
     */
    static PREVIEW_BLUR_PX = 12;

    /**
     * Show the picture in its placeholder, blurred: the picker's thumbnail
     * (an address) from the moment the picture is asked for, then the file
     * itself (a File) once the browser holds it — at once for one from the
     * disk, after the download for one from a service. The file fades in
     * over the thumbnail, so the blur never pops in or jumps, and the upload
     * is then the only wait; insertInlineImage() brings it into focus.
     *
     * Not clickable, and not a picture of the body: the picture tools and
     * the Image size row look past it (compose--compose#_bodyImages).
     */
    previewInPlaceholder(placeholder, source) {
        const isFile = source instanceof Blob;

        if (null === placeholder || false === placeholder.isConnected
            || 'file' === placeholder.dataset.previewed
            || (false === isFile && undefined !== placeholder.dataset.previewed)) {
            return;
        }

        const url = true === isFile ? URL.createObjectURL(source) : String(source);
        const preview = document.createElement('img');
        const before = placeholder.querySelector('img[data-preview]');

        placeholder.dataset.previewed = true === isFile ? 'file' : 'thumbnail';

        if (true === isFile) {
            this._releasePreview(placeholder);
            this.#previews.set(placeholder, url);
        }

        preview.alt = '';
        preview.dataset.preview = '';
        preview.setAttribute('aria-hidden', 'true');
        preview.className = 'absolute inset-0 w-full h-full max-w-none object-cover scale-110 '
            + 'pointer-events-none opacity-0 transition-opacity duration-300';
        preview.style.filter = `blur(${this.constructor.PREVIEW_BLUR_PX}px)`;
        preview.addEventListener('load', () => {
            preview.classList.remove('opacity-0');

            // The thumbnail under it goes once the file has faded in over it.
            if (null !== before) {
                window.setTimeout(() => before.remove(), 300);
            }
        }, { once: true });
        preview.src = url;

        // Over the thumbnail, under the ring.
        if (null !== before) {
            before.after(preview);
        } else {
            placeholder.prepend(preview);
        }
    }

    /** Object URLs of the previews shown, by placeholder, to free them. */
    #previews = new WeakMap();

    _releasePreview(placeholder) {
        const url = this.#previews.get(placeholder);

        if (undefined !== url) {
            URL.revokeObjectURL(url);
            this.#previews.delete(placeholder);
        }
    }

    /**
     * A box at the caret that stands in for a picture still on its way.
     *
     * Shown the moment a picture is asked for, because one from a file
     * service can take many seconds to arrive — the server fetches it from
     * the service before the browser sees a byte — and a body with nothing in
     * it for that long reads as "nothing happened", which invites a second
     * try. compose--compose#_sizePlaceholder gives it the picture's size as
     * soon as that is known and #_setPlaceholderProgress moves its ring and
     * percentage; insertInlineImage() puts the picture in its place, and
     * removeImagePlaceholder() takes it away when the picture never comes.
     *
     * Never part of the mail: `contenteditable=false` keeps the caret out of
     * it, and _cleanHtml() leaves it out of what is saved and sent.
     */
    insertImagePlaceholder() {
        if (false === this.hasEditorTarget) { return null; }

        // A block, as the picture will be: Tailwind's preflight makes every
        // <img> `display: block`, so a picture in the body always stands on a
        // line of its own, at the left, however small. Until its size is known
        // the placeholder is the full width and a fixed height; then
        // compose--compose#_sizePlaceholder gives it the picture's.
        const box = document.createElement('span');

        box.dataset.imagePlaceholder = '';
        box.setAttribute('contenteditable', 'false');
        box.setAttribute('role', 'status');
        box.className = 'relative block w-full h-24 max-w-full overflow-hidden rounded-lg '
            + 'border border-line bg-sunken select-none';

        // Above the blurred picture the placeholder shows once the file is
        // here (previewInPlaceholder), on a backing of its own so it reads
        // over any picture.
        const inner = document.createElement('span');
        inner.className = 'absolute inset-0 z-10 flex items-center justify-center text-xs text-ink-muted';

        const badge = document.createElement('span');
        badge.className = 'flex items-center gap-2 rounded-full bg-surface/80 p-1 whitespace-nowrap';

        const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');

        svg.setAttribute('viewBox', '0 0 20 20');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'w-5 h-5 shrink-0 text-accent animate-spin');

        // A track, and an arc over it drawn as a share of pathLength 100, so
        // a percentage is the dash offset as it is.
        [['0.25', null], ['1', 'ring']].forEach(([opacity, role]) => {
            const circle = document.createElementNS('http://www.w3.org/2000/svg', 'circle');

            circle.setAttribute('cx', '10');
            circle.setAttribute('cy', '10');
            circle.setAttribute('r', '8');
            circle.setAttribute('fill', 'none');
            circle.setAttribute('stroke', 'currentColor');
            circle.setAttribute('stroke-width', '2.5');
            circle.setAttribute('stroke-opacity', opacity);

            if (null !== role) {
                circle.dataset.ring = '';
                circle.setAttribute('pathLength', '100');
                circle.setAttribute('stroke-linecap', 'round');
                circle.setAttribute('stroke-dasharray', '100');
                circle.setAttribute('stroke-dashoffset', '75');
                circle.setAttribute('transform', 'rotate(-90 10 10)');
            }

            svg.appendChild(circle);
        });

        // The words go where there is no room for them: a placeholder the
        // size of a small logo shows the ring alone (_sizePlaceholder).
        const words = document.createElement('span');
        words.dataset.words = '';
        words.className = 'flex items-center gap-2 pr-1.5';

        const label = document.createElement('span');
        label.dataset.label = '';

        const percent = document.createElement('span');
        percent.dataset.percent = '';
        percent.className = 'tabular-nums';

        words.append(label, percent);
        badge.append(svg, words);
        inner.append(badge);
        box.append(inner);

        this._insertAtCaret(box);

        return box;
    }

    removeImagePlaceholder(placeholder) {
        if (null === placeholder) { return; }

        this._releasePreview(placeholder);

        if (false === placeholder.isConnected) { return; }

        placeholder.remove();
        this._bodyChanged();
    }

    /** What _insertAtCaret() does after a change, for one made in place. */
    _bodyChanged() {
        this._syncHiddenInput();
        this.editorTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    _insertAtCaret(node) {
        if (false === this.hasEditorTarget) { return; }

        this._restoreRange();

        const sel = window.getSelection();
        let range = null;

        // Only a selection that is actually inside this editor may be written
        // to — a range left over in another window's body, or none at all,
        // becomes "the end of this one".
        if (sel && sel.rangeCount > 0 && this.editorTarget.contains(sel.getRangeAt(0).commonAncestorContainer)) {
            range = sel.getRangeAt(0);
        } else {
            range = document.createRange();
            range.selectNodeContents(this.editorTarget);
            range.collapse(false);
        }

        // A caret can be INSIDE an element that cannot have children, and one
        // routinely is: compose--compose#_focusCursorAtTop() parks it at
        // offset 0 of the first node of the first block, which in a fresh
        // reply is the <br> of `<div><br></div>`. insertNode() obliges and puts
        // the node inside the <br> — where the DOM holds it and nothing ever
        // renders or serialises it. Whatever was inserted into a reply nobody
        // had clicked into yet simply did not appear: that was "the template
        // does not load in a reply", and the same went for an emoji, an inline
        // image and the signature. Typing never showed it, because the
        // browser moves the caret out of the <br> before it inserts a
        // character; a script has to do that for itself.
        const container = range.startContainer;

        if (Node.ELEMENT_NODE === container.nodeType
            && true === this.constructor.VOID_ELEMENTS.includes(container.nodeName)) {
            range.setStartBefore(container);
            range.collapse(true);
        }

        range.deleteContents();
        range.insertNode(node);

        // Cursor after what was just inserted, so a second emoji lands beside
        // the first rather than before it.
        const after = document.createRange();
        after.setStartAfter(node);
        after.collapse(true);

        if (sel) {
            sel.removeAllRanges();
            sel.addRange(after);
        }

        this.#savedRange = after.cloneRange();

        this._syncHiddenInput();

        // The autosave is a listener on the form's `input` event, and nothing
        // the DOM is changed by script fires one. Without this the emoji is on
        // screen and in the hidden input, and gone again on reload.
        this.editorTarget.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // toggleDisabled() lived here: it greyed the settings signature editor out
    // while an "inherit" checkbox was ticked. It was the only thing that ever
    // applied the greying — the markup's `data-signature-disabled` hook matched
    // no rule in the stylesheet — so an inheriting alias rendered a live-looking
    // editor until you toggled the box, which is exactly what users reported.
    // The settings panel no longer renders an editor for an inheriting address
    // at all, so there is nothing left to disable.

    // ── Links ─────────────────────────────────────────────────────────
    //
    // Three jobs, one popover.
    //
    //   • the toolbar button — write a link, or edit the one the caret is in
    //   • a click on a link in the body — say where it goes and offer the three
    //     things you can do to it, because a click in a contenteditable only
    //     places a caret and a link you just wrote is otherwise unreachable
    //   • Change, which is the first of those reached from the second
    //
    // The URL is normalised and screened HERE rather than left to the server.
    // MailBodySanitizer is the backstop and refuses anything outside
    // http/https/mailto/tel on the way out — but a `javascript:` href that the
    // editor accepted and the save silently dropped is an editing experience
    // that lies, and a bare "example.com" that becomes a relative link to
    // /mail/example.com is worse: it survives the sanitiser intact and is
    // simply wrong. Both are decided before anything enters the document.

    /** The toolbar button. */
    insertLink() {
        this._captureRange();

        const anchor    = this._anchorInSelection();
        const selection = this.#savedRange ? this.#savedRange.toString() : '';

        // The caret is inside a link: edit that one, prefilled from it. The
        // alternative — wrapping it in a second anchor — produces markup no
        // mail client renders the way the writer meant.
        if (null !== anchor) {
            this._openLinkEditor(anchor, anchor.getAttribute('href') ?? '', anchor.textContent);

            return;
        }

        this._openLinkEditor(null, '', selection);
    }

    /** Enter submits, Escape closes and gives the selection back. */
    linkKeydown(event) {
        // Only the editing face has anything to submit. Enter on the viewing
        // face's Open button must stay the browser's own "activate this link".
        const editing = this.hasLinkEditTarget && false === this.linkEditTarget.hidden;

        if ('Enter' === event.key && true === editing) {
            // The popover lives inside the compose <form>: an un-cancelled
            // Enter in a text field submits it, which is to say it SENDS the
            // message the user was still writing a link into.
            event.preventDefault();
            this.applyLink();

            return;
        }

        if ('Escape' === event.key) {
            event.preventDefault();
            event.stopPropagation();
            this.closeLink();
        }
    }

    /**
     * Cancel.
     *
     * The selection is handed back only if this was the EDITING face. That
     * face froze the range and took focus away from the body, so giving it
     * back is the courtesy that makes Escape a true no-op. The viewing face
     * did neither — it appears beside a caret the user placed themselves — and
     * restoring anything there would drag the caret back to wherever the last
     * saved range happened to be, which is the popover fighting the caret.
     */
    closeLink() {
        if (false === this.hasLinkPopoverTarget || true === this.linkPopoverTarget.hidden) {
            return;
        }

        const wasEditing = this.hasLinkEditTarget && false === this.linkEditTarget.hidden;

        this._hideLinkPopover();
        this.#linkAnchor = null;
        this._detachLinkListeners();
        this._clearLinkError();

        if (this.hasLinkBtnTarget) {
            this.linkBtnTarget.setAttribute('aria-expanded', 'false');
        }

        // Unfreeze first, then restore — the restore itself moves the selection
        // and the next genuine blur must be free to record where it ended up.
        this.#rangeLocked = false;

        if (true === wasEditing) {
            this._restoreRange();
        }
    }

    /** Apply, from either the button or Enter. */
    applyLink() {
        if (false === this.hasLinkUrlTarget) {
            return;
        }

        const url = this._normaliseUrl(this.linkUrlTarget.value);

        if (null === url) {
            this._showLinkError(this._t(
                '' === this.linkUrlTarget.value.trim() ? 'linkInvalid' : 'linkUnsafe',
                '' === this.linkUrlTarget.value.trim()
                    ? 'Enter a web address.'
                    : 'Only http, https, mailto and tel addresses can be linked.',
            ));
            this.linkUrlTarget.focus();

            return;
        }

        const text = this.hasLinkTextTarget ? this.linkTextTarget.value.trim() : '';
        const anchor = this.#linkAnchor;

        if (null !== anchor) {
            this._writeAnchor(anchor, url, '' === text ? anchor.textContent : text);
            this.#linkAnchor = null;
            this._closeAndSync();

            return;
        }

        const created = document.createElement('a');
        this._writeAnchor(created, url, '' === text ? url : text);

        // _insertAtCaret restores the saved range and replaces whatever it
        // covers, which is right: the text field was prefilled FROM that
        // selection, so the selection is what the new link stands in for.
        this.#rangeLocked = false;
        this._hideLinkPopover();
        this._detachLinkListeners();
        this._insertAtCaret(created);
        this._closeAndSync();
    }

    /** Open, from the viewing face. */
    openLink() {
        const href = this.hasLinkHrefTarget ? this.linkHrefTarget.getAttribute('href') : null;

        if (null === href || '#' === href) {
            return;
        }

        // `noopener` as well as the attribute on the anchor: this is a scripted
        // open and the feature string is what governs it.
        window.open(href, '_blank', 'noopener,noreferrer');
    }

    /** Change, from the viewing face — the same popover, other side up. */
    changeLink() {
        const anchor = this.#linkAnchor;

        if (null === anchor) {
            return;
        }

        this._openLinkEditor(anchor, anchor.getAttribute('href') ?? '', anchor.textContent);
    }

    /** Remove — the text stays, the link goes. */
    removeLink() {
        const anchor = this.#linkAnchor;

        if (null === anchor) {
            this.closeLink();

            return;
        }

        // Where to put the caret afterwards, worked out before the node it
        // refers to stops existing.
        const parent = anchor.parentNode;
        const marker = document.createTextNode('');

        parent?.insertBefore(marker, anchor);
        this._unwrapNode(anchor);

        this.#linkAnchor = null;
        this.#rangeLocked = false;

        const range = document.createRange();
        range.setStartAfter(marker);
        range.collapse(true);
        this.#savedRange = range.cloneRange();
        marker.remove();

        this._hideLinkPopover();
        this._detachLinkListeners();
        this._closeAndSync();
    }

    // ── Link popover internals ────────────────────────────────────────

    /**
     * Show the editing face.
     *
     * `anchor` non-null makes this an edit in place and turns Remove on.
     *
     * The URL field takes focus, and doing so blurs the editor — which is
     * exactly why _captureRange() has already frozen the range. Nothing
     * between here and applyLink() can move the user's place.
     */
    _openLinkEditor(anchor, url, text) {
        if (false === this.hasLinkPopoverTarget
            || false === this.hasLinkEditTarget
            || false === this.hasLinkUrlTarget) {
            return;
        }

        this.#linkAnchor = anchor;
        this.#rangeLocked = true;

        this._clearLinkError();

        this.linkEditTarget.hidden = false;
        if (this.hasLinkViewTarget) { this.linkViewTarget.hidden = true; }

        if (this.hasLinkHeadingTarget) {
            this.linkHeadingTarget.textContent = null === anchor
                ? this._t('linkAdd', 'Insert link')
                : this._t('linkEdit', 'Edit link');
        }

        this.linkUrlTarget.value = url;

        if (this.hasLinkTextTarget) {
            this.linkTextTarget.value = text ?? '';
        }

        if (this.hasLinkUnlinkTarget) {
            this.linkUnlinkTarget.hidden = null === anchor;
        }

        this._showLinkPopover();

        // A new link starts in the URL field; an existing one usually wants its
        // address changed too, so it does the same.
        this.linkUrlTarget.focus();
        this.linkUrlTarget.select();
    }

    /** Show the viewing face for a link the caret has landed in. */
    _openLinkViewer(anchor) {
        if (false === this.hasLinkPopoverTarget
            || false === this.hasLinkViewTarget
            || false === this.hasLinkEditTarget) {
            return;
        }

        const href = anchor.getAttribute('href') ?? '';

        this.#linkAnchor = anchor;

        this.linkEditTarget.hidden = true;
        this.linkViewTarget.hidden = false;

        if (this.hasLinkHrefTarget) {
            this.linkHrefTarget.setAttribute('href', href);
            this.linkHrefTarget.textContent = href;
        }

        // A click on another link while this face is up: placed again, over
        // the new one.
        this._unliftLink?.();
        this._unliftLink = undefined;

        this._showLinkPopover();

        // Deliberately NOT focused and NOT range-locked: this face appears
        // while the user is still typing, and stealing the caret out of the
        // body to a popover they did not ask for is the behaviour the report
        // called "fighting the caret".
        document.addEventListener('selectionchange', this._boundSelection);
    }

    _showLinkPopover() {
        this.linkPopoverTarget.hidden = false;
        this._liftLinkPopover();

        if (this.hasLinkBtnTarget) {
            this.linkBtnTarget.setAttribute('aria-expanded', 'true');
        }

        // Capture phase, like ui--dropdown's: the menu has to close even when
        // whatever was clicked stops propagation on its way up.
        document.addEventListener('click', this._boundOutside, { capture: true });
        document.addEventListener('keydown', this._boundEscape);
    }

    /**
     * Over the control it is about, where the host asks for that
     * (`data-place="above"`, the compose window): the link in the body for the
     * viewing face, otherwise the link button — or ⋮ when the button has been
     * folded into that menu. See place_above.js. The signature editor pins it
     * under its own small bar and passes nothing.
     */
    _liftLinkPopover() {
        const popover = this.linkPopoverTarget;

        if ('above' !== popover.dataset.place) {
            return;
        }

        // Already up: Change turns the viewing face into the editing one, and
        // the popover stays over the link it is about rather than jumping to
        // the toolbar — placed again, because the editing face is taller.
        if (undefined !== this._unliftLink) {
            this._unliftLink.place?.();

            return;
        }

        const viewing = this.hasLinkViewTarget && false === this.linkViewTarget.hidden;

        this._unliftLink = liftAbove(popover, () => (viewing ? visible(this.#linkAnchor) : null)
            ?? (this.hasLinkBtnTarget ? visible(this.linkBtnTarget) : null)
            ?? visible(this.element.querySelector('[data-compose--action-overflow-target="more"] button'))
            ?? popover.parentElement);
    }

    _hideLinkPopover() {
        this.linkPopoverTarget.hidden = true;
        this._unliftLink?.();
        this._unliftLink = undefined;
    }

    _detachLinkListeners() {
        document.removeEventListener('click', this._boundOutside, { capture: true });
        document.removeEventListener('keydown', this._boundEscape);
        document.removeEventListener('selectionchange', this._boundSelection);
    }

    _closeAndSync() {
        this.#rangeLocked = false;
        this._detachLinkListeners();

        if (this.hasLinkPopoverTarget) {
            this._hideLinkPopover();
        }

        if (this.hasLinkBtnTarget) {
            this.linkBtnTarget.setAttribute('aria-expanded', 'false');
        }

        this._syncHiddenInput();

        // Nothing script changes in the DOM fires `input`, and the autosave is
        // a listener on it — without this the link is on screen and gone again
        // on reload. Same reason as _insertAtCaret's.
        if (this.hasEditorTarget) {
            this.editorTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }

        this._focusEditor();
        this._restoreRange();
    }

    /** href, and the two attributes that keep a new tab from reaching back. */
    _writeAnchor(anchor, url, text) {
        anchor.setAttribute('href', url);
        anchor.setAttribute('target', '_blank');
        anchor.setAttribute('rel', 'noopener noreferrer');

        if ('string' === typeof text && '' !== text && anchor.textContent !== text) {
            anchor.textContent = text;
        }
    }

    /**
     * A typed address, as an href — or null if it must not become one.
     *
     * Refusals and rewrites, in order:
     *
     *   • control characters are stripped first, so `java\nscript:alert(1)` —
     *     which browsers happily execute and a naive scheme test reads as
     *     scheme-less — is measured as the `javascript:` URL it is.
     *   • a URL that names a scheme keeps it only if it is one the sanitiser
     *     will also keep. That list is MailBodySanitizer's allowLinkSchemes()
     *     verbatim, so nothing this accepts is dropped on save.
     *   • "example.com" becomes "https://example.com" rather than a relative
     *     link. This is the case the old prompt got wrong every time.
     *   • "someone@example.com" becomes a mailto:, which is what anyone typing
     *     an address into a link field meant.
     */
    _normaliseUrl(raw) {
        if ('string' !== typeof raw) { return null; }

        // Control characters out first. Browsers strip the tab and newline
        // from a URL themselves, which is what makes "java\nscript:alert(1)"
        // execute while reading as scheme-less to a naive test.
        const value = raw.replace(/[\u0000-\u001F\u007F]/g, '').trim();

        if ('' === value) { return null; }

        const scheme = /^([a-zA-Z][a-zA-Z0-9+.-]*):/.exec(value);

        if (null !== scheme) {
            return this.constructor.LINK_SCHEMES.includes(scheme[1].toLowerCase())
                ? value
                : null;
        }

        // Protocol-relative, which is a scheme choice rather than a hostname.
        if (value.startsWith('//')) { return `https:${value}`; }

        // An address, not a host. A slash anywhere means it is a path.
        if (value.includes('@') && false === value.includes('/')) {
            return `mailto:${value}`;
        }

        return `https://${value}`;
    }

    /** The <a> the saved range sits in, or null. */
    _anchorInSelection() {
        if (null === this.#savedRange || false === this.hasEditorTarget) {
            return null;
        }

        const node = this.#savedRange.startContainer;
        const el   = (node.nodeType === Node.TEXT_NODE) ? node.parentElement : node;
        const link = el?.closest?.('a');

        return (link && this.editorTarget.contains(link)) ? link : null;
    }

    /**
     * A click on a link in the body.
     *
     * The caret is left exactly where the browser put it — the popover is an
     * addition to the click, not a replacement for it — except on a modified
     * click, which everywhere else in every application means "follow this",
     * and is honoured as such.
     */
    _handleEditorClick(event) {
        const anchor = event.target?.closest?.('a');

        if (!anchor || false === this.editorTarget.contains(anchor)) {
            return;
        }

        if (true === event.metaKey || true === event.ctrlKey) {
            event.preventDefault();

            const href = this._normaliseUrl(anchor.getAttribute('href') ?? '');

            if (null !== href) {
                window.open(href, '_blank', 'noopener,noreferrer');
            }

            return;
        }

        this._openLinkViewer(anchor);
    }

    /**
     * The caret has moved. If it is no longer in the link the viewing face is
     * about, that face has nothing left to describe.
     *
     * Only ever attached while the viewer is up — the editing face freezes the
     * selection on purpose and must not be dismissed by its own focus move.
     */
    _handleSelectionChange() {
        if (null === this.#linkAnchor || false === this.hasLinkViewTarget) {
            return;
        }

        if (true === this.linkViewTarget.hidden) {
            return;
        }

        const sel = window.getSelection();

        if (!sel || 0 === sel.rangeCount) {
            return;
        }

        const node = sel.getRangeAt(0).startContainer;
        const el   = (node.nodeType === Node.TEXT_NODE) ? node.parentElement : node;

        // Still inside the popover (the user is reaching for one of its
        // buttons) or still inside the link: leave it up.
        if (this.linkPopoverTarget.contains(el) || this.#linkAnchor.contains(el)) {
            return;
        }

        this._hideLinkPopover();
        this.#linkAnchor = null;
        this._detachLinkListeners();
    }

    _handleOutside(event) {
        if (false === this.linkPopoverTarget.contains(event.target)) {
            this.closeLink();
        }
    }

    _handleEscape(event) {
        if ('Escape' === event.key) {
            event.stopPropagation();
            this.closeLink();
        }
    }

    _showLinkError(message) {
        if (false === this.hasLinkErrorTarget) { return; }

        this.linkErrorTarget.textContent = message;
        this.linkErrorTarget.hidden = false;
    }

    _clearLinkError() {
        if (false === this.hasLinkErrorTarget) { return; }

        this.linkErrorTarget.textContent = '';
        this.linkErrorTarget.hidden = true;
    }

    /** A translated string, falling back to English if the value is absent. */
    _t(key, fallback) {
        return this.i18nValue?.[key] ?? fallback;
    }

    changeFontFamily(event) {
        const family = this.constructor.FONT_FAMILIES[event.target.value];
        if (family) {
            this._execStyle('fontName', family);
        }
    }

    changeFontSize(event) {
        const size = this.constructor.FONT_SIZES[event.target.value];
        if (!size) { return; }

        // Normal is the absence of a size. The browser writes none when the
        // text already has the one asked for, so the editor has it meanwhile.
        if (null === size.em) {
            this.editorTarget.style.fontSize = size.keyword;
        }

        this._execStyle('fontSize', size.command);
        this.editorTarget.style.removeProperty('font-size');
    }

    changeColor(event) {
        this.previewColor(event);
        this._execStyle('foreColor', event.target.value);
    }

    /** Every shade the picker is dragged over; only the last one is an edit. */
    previewColor(event) {
        if (this.hasColorSwatchTarget) {
            this.colorSwatchTarget.style.backgroundColor = event.target.value;
        }
    }

    // ── Lists ─────────────────────────────────────────────────────────

    // The browser's own command, not nodes moved by script: its undo stack only
    // knows its own edits, and Ctrl+Z after a scripted one corrupts the text.
    orderedList()   { this._exec('insertOrderedList'); }
    unorderedList() { this._exec('insertUnorderedList'); }

    // ── Quote ─────────────────────────────────────────────────────────

    /**
     * Set the chosen lines off as a quote, or take the quote they are in off.
     *
     * Whole lines, and lists whole. Every change goes through execCommand: a
     * node moved by script is out of the browser's undo.
     */
    quote() {
        this._focusEditor();

        const own = this._ownQuoteAtCaret();

        if (null !== own) {
            this._unquote(own);
        } else {
            this._quoteLines();
        }

        this._updateButtonState();
        this._syncHiddenInput();
    }

    _quoteLines() {
        const lines = this._chosenLines();

        // A picture still uploading is held by its node, which this replaces.
        if (0 === lines.length || lines.some((node) => true === node.matches?.('[data-image-placeholder]')
            || null !== (node.querySelector?.('[data-image-placeholder]') ?? null))) {
            return;
        }

        const quote = document.createElement('blockquote');
        quote.dataset.plQuote = '1';

        if (true === lines.some((node) => this._isBlock(node))) {
            quote.append(...lines.map((node) => node.cloneNode(true)));
        } else {
            const line = document.createElement('div');
            line.append(...lines.map((node) => node.cloneNode(true)));
            quote.append(line);
        }

        this._selectInside(lines[0], lines[lines.length - 1]);
        document.execCommand('insertHTML', false, quote.outerHTML);
    }

    /** Emptied, taken off and filled again: outdent alone breaks up a list. */
    _unquote(quote) {
        const html = quote.innerHTML;

        this._selectInside(quote.firstChild ?? quote, quote.lastChild ?? quote);
        document.execCommand('delete');

        if (null !== this._ownQuoteAtCaret()) {
            document.execCommand('outdent');
        }

        document.execCommand('formatBlock', false, 'div');
        document.execCommand('insertHTML', false, html);
    }

    _ownQuoteAtCaret() {
        const node = window.getSelection()?.anchorNode ?? null;

        if (null === node || false === this.hasEditorTarget || false === this.editorTarget.contains(node)) {
            return null;
        }

        const quote = (node instanceof Element ? node : node.parentElement).closest(OWN_QUOTE);

        return null !== quote && true === this.editorTarget.contains(quote) ? quote : null;
    }

    /** The neighbouring nodes that hold the lines the selection touches. */
    _chosenLines() {
        const selection = window.getSelection();

        if (null === selection || 0 === selection.rangeCount) {
            return [];
        }

        const range = selection.getRangeAt(0);
        let box = range.commonAncestorContainer;

        if (false === this.editorTarget.contains(box)) {
            return [];
        }

        while (box !== this.editorTarget
            && ('DIV' !== box.nodeName || false === Array.from(box.childNodes).some((node) => this._isBlock(node)))) {
            box = box.parentNode;
        }

        if (null !== box.closest(this.constructor.NOT_OURS)) {
            return [];
        }

        const nodes = Array.from(box.childNodes);
        const indexOf = (container, offset) => container === box
            ? Math.min(offset, nodes.length - 1)
            : nodes.findIndex((node) => node.contains(container));

        let first = indexOf(range.startContainer, range.startOffset);
        let last = indexOf(range.endContainer, range.endContainer === box && false === range.collapsed
            ? range.endOffset - 1
            : range.endOffset);

        // A triple click ends at the very start of the line after.
        if (last > first && range.endContainer !== box && 0 === range.endOffset) {
            const before = document.createRange();
            before.setStart(nodes[last], 0);
            before.setEnd(range.endContainer, 0);

            if ('' === before.toString()) {
                last -= 1;
            }
        }

        // Text straight in the box: its line reaches to the next break.
        const ends = (node) => undefined === node || true === this._isBlock(node) || 'BR' === node.nodeName;

        while (first > 0 && false === this._isBlock(nodes[first]) && false === ends(nodes[first - 1])) {
            first -= 1;
        }

        while (last >= 0 && false === ends(nodes[last]) && false === ends(nodes[last + 1])) {
            last += 1;
        }

        const lines = nodes.slice(Math.max(first, 0), last + 1);
        const foreign = lines.findIndex((node) => true === node.matches?.(this.constructor.NOT_OURS));

        return -1 === foreign ? lines : lines.slice(0, foreign);
    }

    _isBlock(node) {
        return node instanceof Element && node.matches(this.constructor.BLOCK_ELEMENTS);
    }

    /** From inside the first node to inside the last: around them, Chromium joins the next line on. */
    _selectInside(first, last) {
        const isVoid = (node) => this.constructor.VOID_ELEMENTS.includes(node.nodeName);
        const range = document.createRange();
        let start = first;
        let end = last;

        while (null !== start.firstChild && false === isVoid(start.firstChild)) { start = start.firstChild; }
        while (null !== end.lastChild && false === isVoid(end.lastChild)) { end = end.lastChild; }

        if (true === isVoid(start)) { range.setStartBefore(start); } else { range.setStart(start, 0); }

        if (true === isVoid(end)) {
            range.setEndAfter(end);
        } else {
            range.setEnd(end, Node.TEXT_NODE === end.nodeType ? end.length : end.childNodes.length);
        }

        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);
    }

    /** Gmail's key for a quote, and Enter on its empty last line to leave it. */
    _handleQuoteKeys(event) {
        if (true === event.isComposing || true === event.defaultPrevented) {
            return;
        }

        if ('Digit9' === event.code && true === event.shiftKey && false === event.altKey
            && (true === event.ctrlKey || true === event.metaKey)) {
            event.preventDefault();
            this.quote();

            return;
        }

        if ('Enter' !== event.key || true === event.shiftKey || true === event.ctrlKey || true === event.metaKey) {
            return;
        }

        const quote = this._ownQuoteAtCaret();

        if (null === quote || false === window.getSelection().isCollapsed) {
            return;
        }

        let line = window.getSelection().anchorNode;

        while (line !== quote && line.parentNode !== quote) { line = line.parentNode; }

        if ('' !== line.textContent.trim() || (line !== quote && line !== quote.lastElementChild)
            || true === line.matches?.('ul, ol') || null !== (line.querySelector?.('img, li') ?? null)) {
            return;
        }

        event.preventDefault();
        this._exec('outdent');
    }

    // ── Active-state reflection ───────────────────────────────────────

    _updateButtonState() {
        this._setActive('boldBtn',      this._isFormatActive('bold'));
        this._setActive('italicBtn',    this._isFormatActive('italic'));
        this._setActive('underlineBtn', this._isFormatActive('underline'));
        this._setActive('quoteBtn',     null !== this._ownQuoteAtCaret());
    }

    _isFormatActive(format) {
        const sel = window.getSelection();
        if (!sel || sel.rangeCount === 0) { return false; }

        let node = sel.anchorNode;
        if (node.nodeType === Node.TEXT_NODE) { node = node.parentElement; }

        while (node && node !== this.editorTarget) {
            const tag = node.tagName;
            const cs  = window.getComputedStyle(node);

            if (format === 'bold'      && (tag === 'B' || tag === 'STRONG' || parseInt(cs.fontWeight) >= 700)) { return true; }
            if (format === 'italic'    && (tag === 'I' || tag === 'EM'     || cs.fontStyle === 'italic'))       { return true; }
            if (format === 'underline' && (tag === 'U'                     || cs.textDecorationLine.includes('underline'))) { return true; }

            node = node.parentElement;
        }

        return false;
    }

    _setActive(targetName, active) {
        const capitalized = targetName.charAt(0).toUpperCase() + targetName.slice(1);
        if (!this[`has${capitalized}Target`]) { return; }
        const target = this[`${targetName}Target`];
        target.classList.toggle('bg-raised', active);
        target.classList.toggle('text-ink', active);
    }

    // ── Sync contenteditable → hidden input ───────────────────────────

    _syncHiddenInput() {
        if (!this.hasEditorTarget || !this.hasHiddenInputTarget) {
            return;
        }

        this.hiddenInputTarget.value = this._cleanHtml();
    }

    /**
     * Never let dev-tooling markup or editor chrome ride along into a saved
     * draft: the debug toolbar used to end up quoted inside the body, and the
     * "show quoted text" toggle is a UI affordance, not part of the mail;
     * neither is the placeholder of a picture still on its way.
     * Scripts go too — nothing executable belongs in a mail we're sending.
     *
     * The fold around the quote goes with its toggle. Removing only the button
     * left the quote's `display: none` behind, and every reply sent with the
     * quote still folded — which is how the composer opens — reached its
     * recipient with the history invisible, in every client (#257). The quote
     * is unhidden and its wrapper unwrapped; a draft reopened from this is
     * folded again by compose_controller, as it always was.
     * MailBodySanitizer::unfoldQuotes() does the same on the server.
     */
    _cleanHtml() {
        const html = this.editorTarget.innerHTML;

        if (!/sf-toolbar|<script|sfwdt|data-quote-toggle|data-quote-wrapped|data-image-placeholder|data-pl-quote|<font|font-size: (x|medium)/i.test(html)) {
            return html;
        }

        const clone = this.editorTarget.cloneNode(true);

        clone.querySelectorAll(
            'script, .sf-toolbar, [id^="sfwdt"], [data-frankenphp-hot-reload-preserve], [data-quote-chip], [data-quote-toggle], [data-quote-remove], '
            + '[data-image-placeholder]',
        ).forEach((node) => node.remove());

        clone.querySelectorAll('[data-quote-wrapped]').forEach((wrapper) => {
            Array.from(wrapper.children).forEach((child) => {
                // An unfolded quote is editable in the composer (#1210);
                // that is editor state too.
                child.removeAttribute('contenteditable');
                child.style.removeProperty('display');
                if ('' === child.getAttribute('style')) {
                    child.removeAttribute('style');
                }
            });
            wrapper.replaceWith(...wrapper.childNodes);
        });

        clone.querySelectorAll(OWN_QUOTE).forEach((quote) => quote.setAttribute('style', OWN_QUOTE_STYLE));

        this._sentStyles(clone);

        return clone.innerHTML;
    }

    /**
     * What the toolbar's commands wrote, as it is sent: <font>, which typing
     * after a choice makes, as a <span>, and the size keywords as em. The
     * quoted mail is somebody else's and stays as it came.
     */
    _sentStyles(root) {
        const quoted = `[data-quoted], ${HISTORY_QUOTE}`;
        const sizes = Object.values(this.constructor.FONT_SIZES);

        for (const font of root.querySelectorAll('font')) {
            if (null !== font.closest(quoted)) { continue; }

            const span = document.createElement('span');

            span.style.cssText = font.style.cssText;
            span.style.color ||= font.getAttribute('color') ?? '';
            span.style.fontFamily ||= font.getAttribute('face') ?? '';
            span.style.fontSize ||= sizes.find((size) => size.command === font.getAttribute('size'))?.keyword ?? '';
            span.append(...font.childNodes);
            font.replaceWith(span);
        }

        for (const span of root.querySelectorAll('span[style*="font-size"]')) {
            const size = sizes.find((candidate) => candidate.keyword === span.style.fontSize);

            // Inside another size an em would multiply with it.
            if (undefined === size
                || null !== span.closest(quoted)
                || null !== span.parentElement?.closest('[style*="font-size"]')) {
                continue;
            }

            span.style.fontSize = size.em ?? '';

            if ('' === span.style.cssText) {
                span.removeAttribute('style');
            }
        }
    }
}

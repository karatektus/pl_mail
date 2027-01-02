// assets/controllers/compose_controller.js
import { Controller } from '@hotwired/stimulus'
import { cleanPastedMarkup } from '../../compose/paste_markup.js';
import { liftAbove, visible } from '../../place_above.js';
import { forgetPendingCancel, markPendingCancel } from "../../compose/pending_cancel.js";
import { requestFailed } from "../../request_errors.js";
import { showToast } from "../../toast.js";
import { csrfToken } from "../../csrf.js";
import { buttonKeyLabel, chordAction, chordOf } from "../../chords.js";
import { askConfirm } from "../../confirm.js";
import {
    fillMarkers,
    fillTokens,
    hasOpenTokens,
    markersAsTokens,
    recipientValues,
} from "../../compose/template_variables.js";
import { InlineImageEditor } from "../../compose/image_editor.js";
import { IMAGE_HEAD_BYTES, imageDimensions } from "../../compose/image_dimensions.js";
import { ORIGINAL_CHOICE, dataUrl, editSignature, hasEdits, noEdits, readEdits, renderImage } from "../../compose/image_edit.js";
import { HISTORY_QUOTE } from '../../quote_markup.js';

/**
 * The compose window is the only place a send is announced, and the only place
 * one is called off.
 *
 * There used to be a module-scope watcher here that clicked whatever cancel
 * control the server's answer happened to render — a countdown bar in the
 * thread, or an Undo link in a toast — because the send response REPLACED the
 * window, so the thing that had been clicked no longer existed to finish the
 * job. That is the shape this round removes. The window now stays on screen
 * for the whole cancel window with its own pill as the cancel surface, the
 * server's answer only hands it the two URLs it needs (see
 * compose--send-hold), and nothing has to hunt the DOM for a button to press.
 */

export default class extends Controller {
    static targets = ['toField', 'ccField', 'bccField', 'subject', 'body', 'saveStatus', 'toCollection', 'collapsible', 'minimizeIcon', 'expandIcon', 'ccBtn', 'bccBtn', 'replyToField', 'replyToBtn', 'title', 'accountSelect', 'fromBtn', 'fromLabel', 'fromChevron', 'fromDropdown', 'fromRow', 'fields', 'fieldsChevron', 'fileInput', 'imageInput', 'attachments', 'scroller', 'formatBar', 'formatToggle', 'sendBtn', 'sendLabel', 'sendKey', 'sendProgress', 'sendDots', 'sendCancelHint', 'errors', 'plainBody', 'plainToggle', 'plainCheck', 'plainWarning', 'plainWarningConfirm', 'sendWarning', 'sendWarningBody', 'sendWarningConfirm', 'richOnly', 'imageSize', 'sendSize', 'dropHint'];

    /** Below this the dock window is the whole screen — matches Tailwind's md. */
    static MOBILE_QUERY = '(max-width: 767px)';
    /**
     * Below this many pixels, a visual viewport shorter than the layout one is
     * a rounding artefact or a browser toolbar mid-animation rather than a
     * keyboard. Deliberately far below the shortest thing that IS one: iOS's
     * bare accessory bar, the ~55px strip an external keyboard on an iPad
     * leaves behind, covers the dock's send row as thoroughly as a full
     * keyboard does and has to count.
     */
    static KEYBOARD_INSET_MIN = 24;
    /**
     * An address the window will accept as a chip.
     *
     * Deliberately the same shape as the `createFilter` ContactAutocompleteField
     * hands Tom Select, because they are two enforcements of one rule and a
     * window that chipped what the field would refuse — or the other way round
     * — is worse than either rule alone.
     */
    static ADDRESS = /^[^@\s]+@[^@\s]+\.[^@\s]+$/;

    static values = {
        // Every user-facing string the controller writes, translated
        // server-side. Defaults are English so a window rendered without the
        // attribute still says something, but the template always supplies it.
        i18n: { type: Object, default: {} },
        draftUrl: String,
        sendUrl: String,
        // The send pill's "send later" target. Kept here beside the other two
        // because the three go stale together — see _adoptSavedUrls().
        scheduleUrl: String,
        autosaveDelay: { type: Number, default: 2000 },
        // 'new', 'reply' or 'forward'. A forward opens with the caret in To
        // (the quote is the content; the recipient is the missing piece),
        // skips the empty-body question for a body that holds the quote, and
        // is the case collapseForwardQuote is about.
        mode:         { type: String, default: 'new' },
        // Settings -> Compose: fold a forward's quoted original behind the
        // "show quoted text" pill, or show it open from the start.
        collapseForwardQuote: { type: Boolean, default: true },
        // Settings -> Compose: what a send looks like. True for "hold", where
        // the window stays open and the pill is the cancel; false for the
        // default "optimistic", where the window closes and the toast carries
        // the Undo — so the pill must not offer a second one (#302).
        holdSend:     { type: Boolean, default: false },
        minimized:    { type: Boolean, default: false },
        expanded:     { type: Boolean, default: false },
        // Rendered inline at the bottom of a thread rather than in the
        // floating dock: no fullscreen, no mobile auto-expand, pop-out button,
        // and the address/subject rows start folded away.
        inline:       { type: Boolean, default: false },
        // Body characters needed before an autosave may create a draft —
        // every stray keystroke used to mint one.
        minChars:     { type: Number, default: 5 },
        // The conversation this window belongs to, for the draft row.
        thread:       Number,
        // Mirrors ComposeController::MAX_ATTACHMENT_BYTES so an oversized file
        // is refused here rather than after the whole upload.
        maxAttachmentBytes: { type: Number, default: 25 * 1024 * 1024 },
        // Every From option's signature block, keyed by the same
        // "accountId|address" token the hidden account <select> carries — so
        // switching From swaps the signature without asking the server.
        signatures: { type: Object, default: {} },
        // Every From option's default Bcc list (#692), on the same tokens.
        defaultBcc: { type: Object, default: {} },
        // Every From option's default Reply-To list (#1237), on the same tokens.
        defaultReplyTo: { type: Object, default: {} },
        // The request that opened this window saved its draft, to hold the
        // files or pictures a reply or forward copies (#1206). Closed with
        // nothing done to it, that draft is deleted again — see close().
        openedSaved: { type: Boolean, default: false },
    }

    #autosaveTimer = null

    /** Collects a burst of mail changes into one question; see _checkDraftSoon(). */
    #draftCheckTimer = null

    /** The draft save in flight, which the next one waits for — see saveDraft(). */
    #draftSave = Promise.resolve()

    /**
     * The id of the turbo-frame this window was rendered into.
     *
     * Read once, here, because it has to survive the window being taken off
     * the page: `closest('turbo-frame')` answers null the moment the frame is
     * emptied, and the one place that needs the id — _cancelSend() answering a
     * request that outlived its window — is by definition past that point.
     */
    #frameId = null

    connect() {
        // The size line follows the strip, which is replaced whole whenever a
        // file comes or goes (#1205).
        // Untouched until anything at all is done in the window: a key, a
        // changed field, a file added or taken off. Wider than _contentLength()
        // on purpose — a recipient picked or a copied file removed is work
        // somebody would expect to find in Drafts.
        this._openedSavedUntouched = true === this.openedSavedValue;

        if (true === this.hasAttachmentsTarget) {
            this._sendSizeObserver = new MutationObserver(() => {
                this._openedSavedUntouched = false;
                this.syncSendSize();
            });
            this._sendSizeObserver.observe(this.attachmentsTarget, { childList: true, subtree: true });
        }

        this.syncSendSize();

        const input = this.element.querySelector('.compose-to[data-prototype]');
        this._ensureEntry(input);
        this.#frameId = this.element.closest('turbo-frame')?.id ?? null;
        this._submitting = false;
        this._boundHandleSubmit = this._handleSubmit.bind(this);
        this._boundAutosave = this._scheduleAutosave.bind(this);
        this._boundHandleTab = this._handleTab.bind(this);

        this._boundHandleEnter = this._handleEnter.bind(this);

        // Bubbles up from the Tom Select textboxes, so it runs after Tom
        // Select's own key handler has had its say — see _handleTab().
        this.element.addEventListener('keydown', this._boundHandleTab);
        this.element.addEventListener('keydown', this._boundHandleEnter);

        // The integration picker lives in the modal frame, which is outside
        // this element entirely, so it reports back on window rather than
        // through the DOM tree.
        this._boundIntegrationAttached = this._handleIntegrationAttached.bind(this);
        window.addEventListener('plmail:integration-attached', this._boundIntegrationAttached);
        this._boundIntegrationInline = this._handleIntegrationInline.bind(this);
        window.addEventListener('plmail:integration-inline', this._boundIntegrationInline);

        // Guarded like every other lookup of it in this file. The form is
        // unconditional in _window.html.twig, so this is belt and braces —
        // but the two lifecycle methods were the only places that assumed it,
        // and they are the two where the element is most likely to be
        // mid-teardown.
        const form = this.element.querySelector('form');

        if (null !== form) {
            form.action = this.sendUrlValue;
            form.addEventListener('submit', this._boundHandleSubmit);
            form.addEventListener('input', this._boundAutosave);

            if (true === this._openedSavedUntouched) {
                const touched = () => { this._openedSavedUntouched = false; };

                form.addEventListener('input', touched, { once: true });
                form.addEventListener('change', touched, { once: true });
            }
        }

        // What "untouched" is measured against — see _contentLength(). Taken
        // before anything can type into it: a template fills the subject
        // later, and that is the user's doing.
        this._openedSubject = this.hasSubjectTarget ? this.subjectTarget.value.trim() : '';

        // Mirror subject into header title
        const subjectInput = this.element.querySelector('[name$="[subject]"]');
        if (null !== subjectInput) {
            this._updateTitle(subjectInput.value);
            subjectInput.addEventListener('input', () => this._updateTitle(subjectInput.value));
        }

        // Close from-dropdown when clicking outside
        this._boundCloseDropdown = this._onDocumentClickForFrom.bind(this);

        // Fullscreen on a phone — both the dock and an inline reply.
        this._mq = window.matchMedia(this.constructor.MOBILE_QUERY);
        this._boundBreakpoint = this._applyMobile.bind(this);
        this._boundViewport   = this._trackViewport.bind(this);
        this._mq.addEventListener('change', this._boundBreakpoint);
        this._applyMobile();

        if (this.hasBodyTarget) {
            // A forward can opt out of the fold (Settings -> Compose); the
            // pill is otherwise the default for anything carrying a quote.
            if ('forward' !== this.modeValue || true === this.collapseForwardQuoteValue) {
                this._collapseQuotedContent();
            }

            // A draft can come back with its quote first: the line its
            // writer deleted is not in what was saved (#1210).
            this._keepLineAboveQuote();

            // A window with nobody to send to starts in To: the recipient is
            // the one thing the mail cannot leave without, and it is the
            // first field of the form. That is a new message from Compose as
            // much as a forward, whose body is already written (the quote).
            // Only forwards did this until #688; a new message put the caret
            // in the body, under an empty To, unlike every other mail client.
            //
            // Whether it is addressed is the test, not the mode. A reply comes
            // with its recipients and goes straight to the writing. A window
            // re-rendered after a cancelled send or a refusal usually has its
            // recipient by then, the part that IS done, so putting the caret
            // back in To would be taking it away from the writing.
            if (false === this._alreadyAddressed()) {
                this._focusRecipients();
            } else {
                this._focusCursorAtTop();
            }

            // Pasted images become real parts instead of data:
            // URIs — see _handleBodyPaste(). A listener rather than
            // data-action because it has to be able to preventDefault before
            // the browser inserts its own version.
            this._boundBodyPaste = this._handleBodyPaste.bind(this);
            this.bodyTarget.addEventListener('paste', this._boundBodyPaste);

            // After every edit: an emptied quote goes, and a line stays above
            // the one that is left (#1210).
            this._boundKeepLineAboveQuote = (event) => {
                this._dropEmptiedQuote(event);
                this._keepLineAboveQuote();
            };
            this.bodyTarget.addEventListener('input', this._boundKeepLineAboveQuote);

            this._boundGuardQuoteDelete = this._guardQuoteDelete.bind(this);
            this.bodyTarget.addEventListener('beforeinput', this._boundGuardQuoteDelete);

            this._connectImageEditor();
        }

        // Tom Select is built by the autocomplete bundle, which may connect
        // after this controller does — hence both the immediate pass and the
        // event.
        this._boundNameAddressFields = this._nameAddressFields.bind(this);
        this.element.addEventListener('autocomplete:connect', this._boundNameAddressFields);
        // Before the widget is built, so its first chips are drawn this way
        // too. This controller is an ancestor of the fields, so Stimulus has
        // connected it before the bundle's controller dispatches this.
        this._boundRenderAddressFields = this._renderAddressFields.bind(this);
        this.element.addEventListener('autocomplete:pre-connect', this._boundRenderAddressFields);
        requestAnimationFrame(this._boundNameAddressFields);

        // A draft that arrives with text and no HTML is already a plain-text
        // message (the template works that out), so the format controls have to
        // start hidden — otherwise a bar of buttons that do nothing sits over a
        // textarea.
        //
        // The same three consequences the switch applies, applied to a window
        // that was rendered already in the mode: the bar folded, the "Aa"
        // toggle gone, the HTML input off the wire — plus the rich-only
        // affordances greyed, which is what makes coming back out of the mode
        // symmetric rather than approximate.
        if (true === this._isPlainText()) {
            this._setFormatBar(false);

            if (this.hasFormatToggleTarget) {
                this.formatToggleTarget.classList.add('hidden');
            }

            this._setRichAffordances(false);

            const hidden = this.element.querySelector('[data-compose--compose-toolbar-target="hiddenInput"]');

            if (hidden) {
                hidden.disabled = true;
            }
        }

        // Leaving with writing that has not reached the server yet.
        //
        // The threshold above closes the common case; this closes the rest of
        // it. Between the last keystroke and the debounced save there is always
        // a window in which the draft on the server is older than the one on
        // screen, and a reload inside that window used to take the difference
        // with it in silence — no prompt, nothing in Drafts.
        //
        // Deliberately the NATIVE dialog, which is the opposite of the choice
        // made for the send confirmations: `beforeunload` is the only hook a
        // page gets before a reload, and the browser will not show anything of
        // ours in its place. The text is the browser's too; a custom string has
        // been ignored by every engine for years.
        this._boundBeforeUnload = (event) => {
            if (false === this._hasUnsavedWriting()) {
                return;
            }

            event.preventDefault();
            event.returnValue = '';
        };

        window.addEventListener('beforeunload', this._boundBeforeUnload);

        this._listenForDrops();

        this._boundCheckDraft = this._checkDraftSoon.bind(this);
        document.addEventListener('core--mercure:mail-changed', this._boundCheckDraft);

        // A draft saved with a template variable still open comes back with
        // the marker in its body and, usually, the recipient it was waiting
        // for already in To. Nothing fires an event for either, so ask once.
        this._fillTemplateVariables();

        // Inline: the thread's reply buttons step aside while we're open.
        // Cached — by the time disconnect() runs the card is already detached
        // and closest() would find nothing.
        this._zone = this._replyZone();
        this._zone?.classList.add('composing');
    }

    /**
     * Give each recipient combobox the name its label already carries.
     *
     * Tom Select replaces the <select> with a text input of its own making,
     * and an accessible name does not follow across that swap on its own — so
     * the To field reported as a bare "combobox" with nothing to say what it
     * was for. The <label for> in the template is the source of truth; this
     * copies it onto whatever Tom Select actually built.
     */
    _nameAddressFields() {
        for (const row of this._addressFieldRows()) {
            const label = row.querySelector('label');
            const input = row.querySelector('.ts-control input');

            if (null === label || null === input) {
                continue;
            }

            // A label that is abbreviated on screen carries its full name in
            // `title` (Reply-To, #1237); that is the one to say out loud.
            const name = (label.title || label.textContent).trim();

            input.setAttribute('aria-label', name);

            // The original <select> too. Tom Select leaves it in the DOM under
            // `ts-hidden-accessible` — visually hidden, still in the
            // accessibility tree — and the <label for> in the template stops
            // reaching it once the widget is built, so it reported as an unnamed
            // combobox. The audit found it as the second of two.
            const original = row.querySelector('select.ts-hidden-accessible, select');

            if (null !== original) {
                original.setAttribute('aria-label', name);
            }

            // The error is about the FIELD, so it has to point at the field.
            // Announced-but-unassociated is how this shipped: the alert was
            // read out and the combobox itself still reported aria-invalid
            // null, so anyone arriving at the input afterwards got no hint that
            // it was the thing being complained about. The calendar form does
            // this properly; this is the compose window catching up.
            input.setAttribute('aria-describedby', this._errorsId());

            this._tameAddressField(this._tomSelectFor(row.querySelector('.ts-wrapper')), input);

            // Chips move between recipient rows only: a recipient dragged
            // into Reply-To would silently stop being sent the mail.
            if (this._addressRows().includes(row)) {
                this._acceptDraggedChips(this._tomSelectFor(row.querySelector('.ts-wrapper')));
            }
        }

        this._hintReplyTo();

        this._markInvalid(this.hasErrorsTarget && false === this.errorsTarget.classList.contains('hidden'));
    }

    /**
     * Put the selected chips on the clipboard as `Name <address>; address`.
     *
     * Tom Select lets chips be selected and does nothing with Ctrl+C, so the
     * browser copied the empty text box: there was no way to take a list of
     * recipients from one message to another. Semicolons because Outlook
     * reads nothing else, and a name holding a separator is quoted so it does
     * not come back as two recipients. Cut removes them too, which is how a
     * list moves from To to Bcc from the keyboard.
     *
     * Text typed in the box is the browser's to copy, as everywhere else.
     */
    _copyChips(event, select, cut) {
        if ('' !== select.control_input.value || 0 === (select.activeItems ?? []).length) {
            return;
        }

        const chosen = select.activeItems.map((chip) => chip.dataset.value);
        const values = select.items.filter((value) => chosen.includes(value));

        const text = values.map((value) => {
            const label = String(select.options[value]?.text ?? value).trim();
            const match = label.match(/^(.*?)\s*<([^<>]+)>$/);

            if (null === match || '' === match[1].trim()) {
                return null !== match ? match[2] : label;
            }

            const name = match[1].trim().replace(/^"(.*)"$/, '$1');

            return /[,;"<>@]/.test(name)
                ? `"${name.replace(/"/g, '')}" <${match[2]}>`
                : `${name} <${match[2]}>`;
        }).join('; ');

        event.clipboardData.setData('text/plain', text);
        event.preventDefault();

        if (true === cut) {
            values.forEach((value) => select.removeItem(value));
        }
    }

    /**
     * How a recipient is drawn: a suggestion as avatar, name and address, a
     * chip as the name alone, with the address on hover.
     *
     * These were tom_select_options in ContactAutocompleteField, as strings of
     * JavaScript. The bundle hands options to Tom Select as they are, so the
     * strings were never run, and the bundle's own renderers drew every chip
     * as "Name <address>". Once address-book contacts were suggested, nearly
     * every chip had a name, and at the chip's maximum width its × was clipped.
     */
    _renderAddressFields(event) {
        const options = event.detail?.options;

        if (undefined === options || false === this._addressRows().some((row) => row.contains(event.target))) {
            return;
        }

        const parts = (data) => {
            // Plain text, escaped when drawn — never tag-stripped, which would
            // take the <address> with it.
            const raw   = String(data.text ?? data.value ?? '');
            const match = raw.match(/^(.*?)\s*<([^<>]+)>$/);

            return null !== match && '' !== match[1].trim()
                ? { name: match[1].trim(), email: match[2], full: raw }
                : { name: '', email: raw, full: raw };
        };

        options.render = {
            ...options.render,
            option: (data, escape) => {
                const { name, email } = parts(data);
                const initials = '' !== name
                    ? name.split(/\s+/).map((word) => word[0] ?? '').slice(0, 2).join('')
                    : (email[0] ?? '?');

                // A child of the option, not the option: Tom Select puts its
                // `.option` class on whatever root it is given, and that
                // rule's display: block would undo the row's flex.
                return '<div><div class="ts-option-row">'
                    + `<span class="ts-option-avatar">${escape(initials.toUpperCase())}</span>`
                    + '<span class="ts-option-text">'
                    + ('' !== name ? `<span class="ts-option-name">${escape(name)}</span>` : '')
                    + `<span class="ts-option-email">${escape(email)}</span>`
                    + '</span></div></div>';
            },
            item: (data, escape) => {
                const { name, email, full } = parts(data);

                return `<div title="${escape(full)}"><span class="ts-item-label">${escape('' !== name ? name : email)}</span></div>`;
            },
        };
    }

    /** The id of the shared refusal line, minted once so it can be pointed at. */
    _errorsId() {
        if (false === this.hasErrorsTarget) {
            return '';
        }

        this.errorsTarget.id ||= `${this.element.id || 'compose'}_address_errors`;

        return this.errorsTarget.id;
    }

    /** Flag or unflag every address combobox as the one being complained about. */
    _markInvalid(invalid) {
        for (const row of this._addressRows()) {
            const input = row.querySelector('.ts-control input');

            if (null === input) {
                continue;
            }

            if (true === invalid) {
                input.setAttribute('aria-invalid', 'true');
            } else {
                input.removeAttribute('aria-invalid');
            }
        }
    }

    /**
     * Stop the suggestion panel from taking the window over.
     *
     * Two faults, one cause. Tom Select reopens the dropdown whenever the field
     * takes focus, and after Enter it refreshes it against the query that has
     * just been turned into a chip. So committing an address made the panel
     * spring back — covering the Subject row and the top of the body, and
     * offering the contradictory pair "Add test@…" and "No results found" about
     * an address that was by then already a chip sitting inches away. Escape
     * dismissed it and the next focus brought it back, which left Subject
     * unreachable by mouse.
     *
     * Typing still opens it; that is a different code path (`refreshOptions` on
     * input) and it is the one the feature is actually for. What is switched off
     * is opening a panel nobody asked for.
     */
    _tameAddressField(select, input) {
        if (null === select || true === select.plmailTamed) {
            return;
        }

        select.plmailTamed = true;
        select.settings.openOnFocus = false;

        // NOT reparented to <body>, and that is a decision rather than an
        // omission.
        //
        // Reported: the suggestion panel shifts the compose window instead of
        // overlaying it — which is true, because Tom Select renders the panel
        // as a sibling of the field, in flow, so the window grows to make room.
        // `dropdownParent: 'body'` fixes that in one line, and it was tried.
        //
        // It reintroduces a worse bug. Subject sits directly under To, so an
        // overlaid panel covers it — and a click aimed at Subject then lands on
        // whichever suggestion is under the pointer and enrols it. That is a
        // real report, not a hypothetical: it silently added a third party to a
        // message addressed to somebody else, and three specs in
        // compose-recipients.spec.ts exist to keep it fixed.
        //
        // So the panel stays in flow, and the window growing is the price. The
        // way out is not a parent change: it is for the panel to open where it
        // cannot cover the next field, which is a layout question this line
        // cannot answer.
        // And the same rule enforced where it cannot be raced. `openOnFocus`
        // is a setting read at focus time, so it only holds if this ran before
        // the field was focused — and on a new message or a forward it does not: connect()
        // moves the caret into To immediately (see _focusRecipients), while
        // this arrives with the `autocomplete:connect` event that Tom Select
        // fires when the bundle has finished building the widget. Whichever
        // wins, an empty panel is not something anyone asked for, so it is
        // refused at the moment it opens rather than at the moment it is
        // asked to. Typing still opens it — the query is non-empty by then,
        // which is the whole distinction the user is after.
        select.on('dropdown_open', () => {
            if ('' === (select.control_input?.value ?? '').trim()) {
                select.close();
            }
        });

        // Remember what is being typed, because by the time Send is handled it
        // is already gone. Clicking the button blurs the field, and Tom Select
        // empties its textbox on blur when the contents cannot become an item —
        // which is precisely the case worth reporting. Reading `input.value` in
        // the submit handler therefore always found an empty box, so a typed
        // address was thrown away and then reported as "no recipient".
        //
        // Listened for on the INPUT rather than through Tom Select's own `type`
        // event: that event comes out of its key handlers, so a value set any
        // other way never reaches it, and "any other way" includes both a paste
        // and how the tests drive the field.
        input?.addEventListener('input', () => {
            select.plmailTyped = input.value;
        });

        // Tom Select does not refresh the panel on each keystroke: it waits
        // `refreshThrottle` (300ms) after the last one, then opens the panel —
        // and opening it focuses the field. Nothing cancels that wait when the
        // field is left. Type an address, press Enter and start writing the
        // message within 300ms, and the caret jumped back into To mid-word:
        // the rest of the sentence became a refused "address", commas and all
        // eaten as delimiters (seen as compose-signature-sent.spec.ts and
        // compose-recipients.spec.ts failing on the v0.4.0 tag's run, where the
        // tests type faster than anybody, and reproduced at 40ms a key). A
        // refresh for a field nobody is in any more has nobody to show it to.
        input?.addEventListener('blur', () => this._cancelPanelRefresh(select));

        // A chip with a typo in it used to mean deleting it and typing the
        // whole address again. A double click puts it back in the box, in its
        // place in the list, to be corrected and committed with Enter.
        select.control.addEventListener('dblclick', (event) => this._editChip(event, select));

        input?.addEventListener('paste', (event) => this._pasteAddresses(event, select));

        select.on('item_add', () => {
            // The query that produced this chip is spent. Left in place it is
            // what the reopened panel searches for — and its refresh still
            // pending is what reopened it (see the blur listener above).
            this._cancelPanelRefresh(select);
            select.setTextboxValue('');
            select.plmailTyped = '';
            select.close();

            // The complaint is over the moment the thing complained about is
            // fixed. It used to sit there indefinitely, pushing the Subject row
            // down, until the next Send happened to clear it.
            this._clearError();

            // A recipient now exists, which is what an inserted template's
            // open variables were waiting for. Asked on every row rather than
            // only To: the function reads To itself, and a row that is not To
            // simply finds nothing new to fill.
            this._fillTemplateVariables();
        });

        // Chips selected with a click, Shift+click or Ctrl+A copy as the list
        // another mail client — or this one's paste — reads back.
        input?.addEventListener('copy', (event) => this._copyChips(event, select, false));
        input?.addEventListener('cut', (event) => this._copyChips(event, select, true));

        this._reserveRoomForPanel(select, input);
    }

    /**
     * Drop the panel refresh Tom Select has queued for the last keystroke.
     *
     * `refreshTimeout` is Tom Select's own field, not an API: there is no
     * public way to cancel the throttle. If a later version renames it, this
     * clears nothing and the focus test in compose-recipients.spec.ts fails.
     */
    _cancelPanelRefresh(select) {
        if (null === select.refreshTimeout || undefined === select.refreshTimeout) {
            return;
        }

        window.clearTimeout(select.refreshTimeout);
        select.refreshTimeout = null;
    }

    /**
     * The address a chip stands for.
     *
     * A typed or pasted chip's value IS its address, but a suggested contact's
     * value is the contact's id, with `Name <address>` as its text — so the
     * address is read from the text, and falls back to the value.
     */
    _chipAddress(select, value) {
        const text  = String(select.options[value]?.text ?? value);
        const match = text.match(/<([^<>]+)>\s*$/);

        return (null !== match ? match[1] : text).trim();
    }

    /**
     * Turn a double-clicked chip back into text in the box.
     *
     * The bare address, not `Name <address>`: Enter commits what createFilter
     * accepts, and a name in front of the address is not that. A known
     * contact typed back in is suggested again as soon as the box is edited.
     *
     * The corrected address goes back where the chip was, not at the end: the
     * first To recipient is who a template's greeting is addressed to, and
     * fixing a typo in it must not hand the greeting to somebody else.
     * Tom Select's own setCaret() cannot do this — without its caret_position
     * plugin it always answers "the end" — so the list is re-ordered once the
     * next chip arrives, and only that one.
     *
     * Leaving the box without pressing Enter puts the chip back, corrected or
     * not. Tom Select empties the box on blur, so a double click and a click
     * elsewhere used to make the recipient vanish.
     */
    _editChip(event, select) {
        const chip = event.target.closest('.item');

        if (null === chip || false === select.control.contains(chip)) {
            return;
        }

        const value = chip.dataset.value;
        const index = select.items.indexOf(value);

        if (undefined === value || -1 === index) {
            return;
        }

        event.preventDefault();

        const address = this._chipAddress(select, value);

        select.removeItem(value);

        const forget  = () => {
            select.off('item_add', restore);
            select.control_input.removeEventListener('blur', later);
        };
        const later   = () => {
            const pending = (select.plmailTyped ?? '').trim();

            if (pending === address && undefined !== select.options[value]) {
                select.addItem(value);
            } else if (true === this.constructor.ADDRESS.test(pending)) {
                select.createItem(pending, false);
            }

            window.setTimeout(forget, 0);
        };
        // Moved in place rather than through setValue(): that clears and
        // re-adds, and with `persist: false` clearing deletes every option
        // that was typed rather than suggested — the whole list but the known
        // contacts went with it.
        const restore = (added) => {
            forget();

            const from = select.items.indexOf(added);
            const to   = Math.min(index, select.items.length - 1);

            if (-1 === from || from === to) {
                return;
            }

            select.items.splice(from, 1);
            select.items.splice(to, 0, added);
            select.getItem(select.items[to + 1])?.before(select.getItem(added));
            select.updateOriginalInput();
        };

        select.on('item_add', restore);
        select.control_input.addEventListener('blur', later);

        select.setTextboxValue(address);
        select.plmailTyped = address;
        select.focus();
        select.control_input.select();
    }

    /**
     * Let a chip be dragged out of this field and dropped into another one.
     *
     * Moving somebody from To to Bcc meant removing the chip and typing the
     * address again in the other row. Dragging takes the chip itself: a
     * suggested contact keeps its contact (and so its name), because the
     * option travels with it rather than being re-made from the address.
     * Dropped on a field that already has the address, the chip only leaves
     * the one it came from.
     *
     * Pointer events, not HTML drag and drop. Tom Select cancels `mousedown`
     * on a chip (to keep focus in the field), and a cancelled mousedown never
     * starts a native drag: `draggable` chips simply did not move. Mouse and
     * pen only — on a touch screen a finger landing on a chip has to scroll
     * the window, and Ctrl+X / Ctrl+V is the way across there.
     */
    _acceptDraggedChips(select) {
        if (null === select || true === select.plmailDraggable) {
            return;
        }

        select.plmailDraggable = true;

        select.wrapper.addEventListener('pointerdown', (event) => {
            const chip = event.target.closest?.('.item');

            if ('touch' === event.pointerType || 0 !== event.button || null === chip || undefined === chip
                || false === select.control.contains(chip) || null !== event.target.closest('.remove')) {
                return;
            }

            this._startChipDrag(select, chip, event);
        });
    }

    /** Follow the pointer from a chip until it is released over a field. */
    _startChipDrag(from, chip, down) {
        const value  = chip.dataset.value;
        let ghost    = null;
        let target   = null;

        const wrapperAt = (x, y) => {
            const wrapper = document.elementFromPoint(x, y)?.closest('.ts-wrapper') ?? null;

            if (null === wrapper || wrapper === from.wrapper) {
                return null;
            }

            const row = this._addressRows().find((candidate) => candidate.contains(wrapper));

            return undefined === row ? null : wrapper;
        };

        const move = (event) => {
            if (null === ghost) {
                // A click is not a drag: it has to go somewhere first.
                if (Math.hypot(event.clientX - down.clientX, event.clientY - down.clientY) < 6) {
                    return;
                }

                // Inside a .ts-control of its own, so the chip's styles —
                // all scoped under that class — still apply on <body>.
                ghost = document.createElement('div');
                ghost.className = 'ts-control ts-drag-ghost';
                ghost.append(chip.cloneNode(true));
                document.body.append(ghost);
                chip.classList.add('ts-dragging');
            }

            ghost.style.left = `${event.clientX + 8}px`;
            ghost.style.top  = `${event.clientY + 8}px`;

            const over = wrapperAt(event.clientX, event.clientY);

            if (over !== target) {
                target?.classList.remove('ts-drop-target');
                over?.classList.add('ts-drop-target');
                target = over;
            }
        };

        const end = (event) => {
            document.removeEventListener('pointermove', move);
            document.removeEventListener('pointerup', end);
            document.removeEventListener('pointercancel', end);

            ghost?.remove();
            chip.classList.remove('ts-dragging');
            target?.classList.remove('ts-drop-target');

            if (null !== ghost && null !== target && 'pointerup' === event.type) {
                this._moveChip(from, this._tomSelectFor(target), value);
            }
        };

        document.addEventListener('pointermove', move);
        document.addEventListener('pointerup', end);
        document.addEventListener('pointercancel', end);
    }

    /** Take the chip `value` out of `from` and put it in `to`, once. */
    _moveChip(from, to, value) {
        if (null === to || to === from) {
            return;
        }

        const address = this._chipAddress(from, value).toLowerCase();
        const option  = from.options[value];
        const present = to.items.some((item) => this._chipAddress(to, item).toLowerCase() === address);

        if (false === present) {
            // Tom Select's own bookkeeping stays behind: $order and $id
            // number the options of the field they were made in.
            if (undefined !== option && undefined === to.options[value]) {
                const { $order, $id, ...copy } = option;

                to.addOption(copy);
            }

            if (undefined !== to.options[value]) {
                to.addItem(value);
            } else {
                to.createItem(this._chipAddress(from, value), false);
            }
        }

        from.removeItem(value);
    }

    /**
     * Keep the suggestion panel from being painted over the Subject row.
     *
     * This is the mis-addressing bug, and it is a layout bug rather than
     * anything to do with blur. `.ts-dropdown` is `position: absolute`, so it
     * takes up no room and hangs over whatever follows — and what follows the
     * To row is Subject, then the body. Measured on this window: the Subject
     * input occupies y=346..366 and the open panel y=331..412. It covers it
     * completely, label and all, so `elementFromPoint` at the middle of the
     * Subject field answers `.option` or `.create`, not the input.
     *
     * Everything the tester saw follows from that one fact. A click aimed at
     * Subject lands on the panel instead:
     *
     *  • on the "Add <typed>" row it commits what was typed and, because
     *    Tom Select keeps focus in the control after a selection, leaves the
     *    caret in the To field — so the subject someone then types goes into
     *    the recipient box, and a second click is needed to escape. That is
     *    the "click-out is swallowed" report.
     *  • on a highlighted suggestion it commits THAT CONTACT — an address
     *    nobody chose, on a message the user believes they are addressing
     *    elsewhere. That is the "adds a recipient nobody chose" report, and
     *    it is the reason this is the priority in the batch.
     *
     * So the panel is given real room instead of being allowed to overhang:
     * while it is open the row grows by its height, Subject and the body move
     * down, and the click always reaches whatever the user can actually see.
     * Nothing here second-guesses which suggestion was "really" meant, because
     * with nothing hidden there is no longer a wrong guess to make.
     *
     * Measured rather than assumed: the panel's height changes as results load
     * and as the create row appears and disappears, so a ResizeObserver keeps
     * the reservation in step. The floating variant (`ui--select`, anchored to
     * <body> for the clipping reasons in tom-select.css) is left alone — it is
     * not in this flow and reserving space for it would move the wrong box.
     */
    _reserveRoomForPanel(select, input) {
        const row = this._addressRows().find((candidate) => candidate.contains(input));

        if (undefined === row) {
            return;
        }

        // The inline window's To row is its HEADER, and everything above is
        // about a panel covering the field that comes next. In the header
        // nothing comes next — the row is followed by the message body, not by
        // Subject — so there is no click to protect, and reserving the room
        // anyway grew the header by the panel's height and pushed the whole
        // editor down every time a result arrived or left. It overlays there,
        // the way a combobox popover normally does. See
        // compose/_to_row.html.twig.
        if (true === row.hasAttribute('data-compose-overlay-panel')) {
            return;
        }

        const panel = select.dropdown;

        if (null === panel || undefined === panel) {
            return;
        }

        const clear = () => {
            this._panelObserver?.disconnect();
            row.style.paddingBottom = '';
        };

        // Collapsing the reservation is itself a layout change, and doing it
        // the instant the panel closes moves the form out from under a click
        // that is still happening: mousedown on Subject closes the panel, the
        // row shrinks by its height, and mouseup lands on whatever slid up into
        // that space — so the gesture completes somewhere the user never
        // pressed. Holding the space until the button is released keeps the
        // page still for the whole of the click, which is the point.
        const release = () => {
            if (false === this._pointerDown) {
                clear();

                return;
            }

            document.addEventListener('pointerup', clear, { once: true });
        };

        const reserve = () => {
            if (true === panel.classList.contains('ts-dropdown-floating')) {
                return;
            }

            // The empty-query guard in _tameAddressField closes the panel from
            // inside the same `dropdown_open` it opened on, and handlers run in
            // registration order — so this one can be reached with the panel
            // already shut. Reserving room for a panel nobody will see would
            // leave a gap under the row until the next pointerup.
            if (false === select.isOpen) {
                return;
            }

            // offsetHeight, not getBoundingClientRect: the window animates in,
            // and a transformed rect would reserve a scaled-down height.
            const height = panel.offsetHeight;

            row.style.paddingBottom = 0 === height ? '' : `${height + 8}px`;
        };

        select.on('dropdown_open', () => {
            reserve();

            this._panelObserver ??= new ResizeObserver(reserve);
            this._panelObserver.observe(panel);
        });

        select.on('dropdown_close', release);

        // The window can be torn down with the panel still open — sending from
        // a half-typed address does exactly that — and a stale observer on a
        // detached node would keep the callback alive.
        this._panelReleases ??= [];
        this._panelReleases.push(clear);

        // One pair of listeners for the window, however many address rows it
        // has. Capture, so a handler that stops the event lower down cannot
        // leave `_pointerDown` stuck true and the reservation held open.
        if (undefined === this._boundPointerDown) {
            this._pointerDown      = false;
            this._boundPointerDown = () => { this._pointerDown = true; };
            this._boundPointerUp   = () => { this._pointerDown = false; };

            document.addEventListener('pointerdown', this._boundPointerDown, { capture: true });
            document.addEventListener('pointerup',   this._boundPointerUp,   { capture: true });
        }
    }

    disconnect() {
        this._sendSizeObserver?.disconnect();
        clearTimeout(this.#autosaveTimer);
        clearInterval(this._sendingTicker);
        clearTimeout(this._sendHoldTimer);
        clearTimeout(this._sendFallback);

        for (const release of this._panelReleases ?? []) {
            release();
        }

        if (undefined !== this._boundPointerDown) {
            document.removeEventListener('pointerdown', this._boundPointerDown, { capture: true });
            document.removeEventListener('pointerup',   this._boundPointerUp,   { capture: true });
        }
        this.element.removeEventListener('keydown', this._boundHandleTab);
        this.element.removeEventListener('keydown', this._boundHandleEnter);
        this.element.removeEventListener('autocomplete:connect', this._boundNameAddressFields);
        this.element.removeEventListener('autocomplete:pre-connect', this._boundRenderAddressFields);

        if (this.hasBodyTarget && undefined !== this._boundBodyPaste) {
            this.bodyTarget.removeEventListener('paste', this._boundBodyPaste);
            this.bodyTarget.removeEventListener('input', this._boundKeepLineAboveQuote);
            this.bodyTarget.removeEventListener('beforeinput', this._boundGuardQuoteDelete);
            this.bodyTarget.removeEventListener('input', this._boundBodyHistory);
        }

        this._imageEditor?.destroy();
        this._imageEditor = undefined;

        window.removeEventListener('beforeunload', this._boundBeforeUnload);
        this._stopListeningForDrops();
        document.removeEventListener('core--mercure:mail-changed', this._boundCheckDraft);
        clearTimeout(this.#draftCheckTimer);
        window.removeEventListener('plmail:integration-attached', this._boundIntegrationAttached);
        window.removeEventListener('plmail:integration-inline', this._boundIntegrationInline);
        const form = this.element.querySelector('form');

        // Guarded, and the indentation above is what gave it away: an `if` had
        // been lost here, leaving the one unguarded lookup in a method full of
        // guarded ones. Nothing could reach it — the form is unconditional in
        // the template — but everything below runs AFTER it, so a TypeError
        // here would have skipped the listener removals, the overflow reset
        // and the zone class, leaving a phone with a body stuck at
        // `overflow: hidden` and no way to scroll.
        if (null !== form) {
            form.removeEventListener('input', this._boundAutosave);
            form.removeEventListener('submit', this._boundHandleSubmit);
        }

        document.removeEventListener('click', this._boundCloseDropdown, { capture: true });
        this._closePlainWarning();

        // Both warnings, not just one. This popover binds its own Escape
        // handler to `document` and only ever unbound it from its two answer
        // buttons — so navigating away with "send without a subject?" still on
        // screen left a keydown listener holding this controller alive, and an
        // Escape afterwards called cancelSendAnyway() on a detached instance.
        // Its sibling above was already handled here, which is the whole
        // reason this was easy to miss.
        this._closeSendWarning();

        this._mq?.removeEventListener('change', this._boundBreakpoint);
        this._unwatchViewport();
        document.body.style.overflow = '';
        this._zone?.classList.remove('composing');
    }

    // ── Fullscreen on a phone ─────────────────────────────────────────

    /**
     * True while this window owns the whole screen.
     *
     * Inline replies included: on a phone there is no room to wedge a compose
     * card into a thread, so replying gets the same fullscreen window as
     * composing. Above md an inline card stays an inline card.
     */
    _isMobile() {
        return true === (this._mq?.matches ?? false);
    }

    /**
     * Enter or leave fullscreen. Called on connect and again whenever the
     * breakpoint flips, so a rotation lands in the right mode rather than
     * keeping the layout it was opened in.
     *
     * The layout itself is CSS (see the root element's `md:` classes); what
     * has to happen here is everything CSS cannot express — dropping the dock
     * chrome's state, locking the page behind, and tracking the virtual
     * keyboard.
     *
     * Folding the formatting bar away used to be on that list too: below md it
     * was closed on arrival and had to be asked for with "Aa". It is open at
     * every width now — it wraps onto a second row instead of scrolling, which
     * is what made it affordable, and a bar you have to know about is a bar
     * most people never find. "Aa" still folds it for whoever wants the room
     * back; crossing the breakpoint restores the default, which is the same
     * thing this function has always done to the rest of the window's state.
     */
    _applyMobile() {
        const mobile = this._isMobile();

        if (mobile === this._mobileApplied) {
            return;
        }

        this._mobileApplied = mobile;

        // Not in plain-text mode, where the bar has nothing to act on. The
        // guard rather than an ordering assumption: connect() calls this
        // BEFORE it reads the rendered mode.
        if (false === this._isPlainText()) {
            this._setFormatBar(true);
        }

        if (true === mobile) {
            // Minimize and expand are dock concepts, and expand leaves inline
            // styles behind that would fight the fullscreen rules.
            this.minimizedValue = false;
            this.expandedValue  = false;
            this.element.style.cssText = '';
            this._resetExpandedBody();

            document.body.style.overflow = 'hidden';
            this._watchViewport();

            return;
        }

        // Every property the phone branch of _trackViewport sets, or the
        // desktop window keeps a phone's width the next time the viewport
        // crosses the breakpoint.
        this.element.style.width         = '';
        this.element.style.height        = '';
        this.element.style.transform     = '';
        this.element.style.paddingBottom = '';
        document.body.style.overflow     = '';

        // Still watching, though. The dock window is covered by the keyboard
        // on a tablet exactly as the fullscreen one was on a phone — it just
        // needs moving rather than resizing, which is what the desktop half of
        // _trackViewport does. Re-adding a listener that is already on with the
        // same bound function is a no-op, so crossing the breakpoint twice does
        // not stack them.
        this._watchViewport();
    }

    _watchViewport() {
        // Both events fire: `resize` when the keyboard opens or closes,
        // `scroll` when the page is panned while it is open.
        window.visualViewport?.addEventListener('resize', this._boundViewport);
        window.visualViewport?.addEventListener('scroll', this._boundViewport);
        this._trackViewport();
    }

    _unwatchViewport() {
        window.visualViewport?.removeEventListener('resize', this._boundViewport);
        window.visualViewport?.removeEventListener('scroll', this._boundViewport);

        // --keyboard-inset is read by markup outside this element — the dock
        // wrapper in app.html.twig — so it has to go when the window does, or
        // the dock stays hitched up over a keyboard that closed with it.
        //
        // Only when it is the LAST one, though. Above md a dock window and an
        // inline reply are open at once by design (ComposeContext namespaces
        // the inline form's ids for exactly that), and both publish. Clearing
        // the property on behalf of the survivor drops the dock back under the
        // keyboard with nothing to put it back: _trackViewport runs on
        // visualViewport events only, and the keyboard is still up, so no
        // resize and no scroll is coming.
        //
        // That is not a hypothetical. _settleSend() empties the inline frame
        // from a timer 8 seconds after a send — no gesture, no blur, keyboard
        // untouched — so a dock window opened during the cancel window would
        // have lost its lift mid-sentence.
        //
        // Read from the DOM rather than counted in a variable: querySelectorAll
        // returns only connected elements, a controller can be connected twice
        // for one element across a re-render, and a count that drifts is a dock
        // that never comes down again.
        const survivors = Array.from(
            document.querySelectorAll('[data-controller~="compose--compose"]'),
        ).filter((el) => el !== this.element);

        if (0 === survivors.length) {
            document.documentElement.style.removeProperty('--keyboard-inset');
        }
    }

    /**
     * How much of the layout viewport the virtual keyboard has taken.
     *
     * `window.innerHeight` is the LAYOUT viewport — the box a fixed element is
     * placed against — and iOS leaves it at full height when the keyboard comes
     * up. Whatever it has over the visual viewport, once that viewport's own
     * offset is taken off, is keyboard.
     *
     * Android answers ~0 here and that is correct rather than a failure to
     * detect: `interactive-widget=resizes-content` (see app.html.twig) shrinks
     * the layout viewport too, so the two agree, fixed elements already end up
     * above the keyboard, and there is nothing left to correct. It is why the
     * phone layout has always looked right there and wrong on iOS.
     */
    _keyboardInset(viewport) {
        // Pinch zoom first, because at any scale but 1 the subtraction below
        // measures something else entirely. `innerHeight` is zoom-invariant
        // while `visualViewport.height` is not, so zooming to 2x on a tablet
        // reports about half the screen as keyboard with no keyboard anywhere —
        // and `scroll` is subscribed as well as `resize`, so panning would
        // resize the card continuously under the user's finger. There is no
        // arithmetic that separates keyboard from zoom here; not correcting is
        // the honest answer, and the viewport is the user's to place while they
        // are holding it. Zoom is deliberately available (see the viewport meta
        // in app.html.twig — WCAG 1.4.4), so this is a reachable state, not a
        // corner.
        if (Math.abs((viewport.scale ?? 1) - 1) > 0.01) {
            return 0;
        }

        const inset = window.innerHeight - viewport.height - viewport.offsetTop;

        // Under the threshold it is a fractional-pixel artefact or a browser
        // toolbar mid-animation, not a keyboard, and acting on it would twitch
        // the dock every time the URL bar moved.
        return inset < this.constructor.KEYBOARD_INSET_MIN ? 0 : Math.round(inset);
    }

    /**
     * Answer the keyboard. Two shapes, because the window has two.
     *
     * The virtual keyboard shrinks the visual viewport but not the layout
     * viewport a fixed element is measured against, so anything anchored to the
     * bottom of the screen keeps its bottom rows — the action bar, the send
     * button — underneath the keyboard. That is one fault with two faces:
     *
     *   • On a phone the window IS the screen. It FILLS THE LAYOUT VIEWPORT and
     *     pads its own bottom by however much of that is covered.
     *
     *     Filling the layout viewport is what makes it impossible to leave the
     *     page showing: a `position: fixed` element is placed against the
     *     layout viewport, and the mail list behind this one is laid out to the
     *     same box, so a window that fills it covers the list by construction.
     *     Sizing to `visualViewport.height` instead — which is what this did —
     *     is right only while the layout viewport still includes the keyboard,
     *     and it does not always: `interactive-widget=resizes-content` asks the
     *     browser to shrink the layout viewport too, and which browsers honour
     *     it has moved since that meta was written. Where it is honoured, the
     *     visual viewport stops higher than the layout viewport does and the
     *     mail list showed through the difference — a strip of somebody else's
     *     inbox between the action bar and the keys, in a screenshot from an
     *     iPhone.
     *
     *     The padding is then the same subtraction, and it does not care what
     *     is doing the covering. There is no threshold here and nothing that
     *     asks which platform this is, which is the point: the previous
     *     version had to classify a shortfall as "keyboard" or "accessory bar"
     *     by its size, and got it wrong on a phone nobody here owns.
     *
     *     Width and offsetLeft matter as much as height: with the keyboard up
     *     the browser can pan and scale the visual viewport, and a window that
     *     only tracked the vertical axis left a strip of the page showing down
     *     the right edge too. Rounded up, because these are fractional CSS
     *     pixels — flooring, or leaving them fractional, is what turns a
     *     rounding error into a visible hairline.
     *
     *   • On a tablet the window is the 520px dock card, and sizing it to the
     *     viewport would be wrong — it has to *move*, and cap its height so the
     *     move does not push its title bar off the top. That is published as
     *     `--keyboard-inset` and read by the dock wrapper and the .compose-dock
     *     rules in app.css, rather than written here as inline styles, because
     *     the element that has to move is the wrapper this window sits in and
     *     because expandedValueChanged() wipes this element's inline styles
     *     wholesale every time the window is expanded or restored.
     */
    _trackViewport() {
        const viewport = window.visualViewport;

        if (null === viewport || undefined === viewport) {
            return;
        }

        const keyboard = this._keyboardInset(viewport);

        document.documentElement.style.setProperty('--keyboard-inset', `${keyboard}px`);

        if (true === this._isMobile()) {
            // How much of the window is not visible: the keyboard, the browser
            // chrome above it, whatever else the platform has put there. One
            // subtraction, and it never has to be told WHICH of those it is.
            const covered = Math.max(
                0,
                Math.round(window.innerHeight - viewport.offsetTop - viewport.height),
            );

            this.element.style.width     = `${Math.ceil(viewport.width)}px`;
            this.element.style.height    = `${Math.ceil(window.innerHeight - viewport.offsetTop)}px`;
            this.element.style.transform = `translate(${viewport.offsetLeft}px, ${viewport.offsetTop}px)`;

            // The padding is the whole of the keyboard answer, and it replaces
            // the safe-area inset while it is non-zero: the home indicator is
            // behind the keyboard, so reserving room for it as well would be
            // reserving the same room twice.
            this.element.style.paddingBottom = 0 === covered ? '' : `${covered}px`;
        }

        // Half the screen just became keyboard: put the caret back on screen.
        // True of the shortened dock card as much as of the phone window.
        requestAnimationFrame(() => this._revealCaret());
    }

    /** Scroll the caret back into the visible part of the body scroller. */
    _revealCaret() {
        if (false === this.hasScrollerTarget) {
            return;
        }

        const selection = window.getSelection();

        if (null === selection || 0 === selection.rangeCount) {
            return;
        }

        if (false === this.scrollerTarget.contains(selection.anchorNode)) {
            return;
        }

        const caret = selection.getRangeAt(0).getBoundingClientRect();
        const box   = this.scrollerTarget.getBoundingClientRect();

        // A range with no box at all (some browsers, empty editor) tells us
        // nothing — leave the scroll where it is.
        if (0 === caret.top && 0 === caret.bottom) {
            return;
        }

        if (caret.bottom > box.bottom) {
            this.scrollerTarget.scrollTop += caret.bottom - box.bottom + 24;
        } else if (caret.top < box.top) {
            this.scrollerTarget.scrollTop -= box.top - caret.top + 24;
        }
    }

    // ── Formatting bar ────────────────────────────────────────────────

    /**
     * "Aa" — fold the rich-text bar away, or bring it back.
     *
     * It starts open at every width. The bar wraps onto a second row rather
     * than scrolling, so showing it costs a predictable ~32px rather than
     * hiding half of itself off the side; what "Aa" buys now is room, for
     * whoever wants it, rather than access to controls that were unreachable
     * without it.
     */
    toggleFormatBar() {
        this._setFormatBar(false === this._isFormatBarOpen());
    }

    /**
     * Is the bar showing? Read from the inline style _setFormatBar writes, not
     * from a class or from offsetHeight — a window that has never been touched
     * has no inline display at all, and that is the open state.
     */
    _isFormatBarOpen() {
        return this.hasFormatBarTarget
            && 'none' !== this.formatBarTarget.style.display;
    }

    _setFormatBar(open) {
        if (false === this.hasFormatBarTarget) {
            return;
        }

        // '' rather than a display value: the element's own responsive
        // classes decide whether it is a wrapping row or a scroller.
        this.formatBarTarget.style.display = true === open ? '' : 'none';

        if (true === this.hasFormatToggleTarget) {
            this.formatToggleTarget.classList.toggle('bg-hover', open);
            this.formatToggleTarget.classList.toggle('text-ink', open);
            this.formatToggleTarget.setAttribute('aria-pressed', true === open ? 'true' : 'false');
        }

        if (true === open) {
            this._revealCaret();
        }
    }

    /** The thread reply zone this card lives in, when rendered inline. */
    _replyZone() {
        return true === this.inlineValue
            ? this.element.closest('[data-reply-zone]')
            : null;
    }

    /** The message id this window is editing, once the draft exists. */
    _messageId() {
        return this.sendUrlValue.match(/\/send\/(\d+)/)?.[1] ?? null;
    }

    // ── Address / subject fields ──────────────────────────────────────

    /**
     * Inline replies keep From/Cc/Bcc/Subject folded away behind the chevron
     * in the header — you rarely retarget a reply.
     *
     * To is NOT in there any more. It sits in the header itself, typable, and
     * that is the point of the reduced header: a forward opens needing exactly
     * one thing, and it used to open with a label where that thing goes. See
     * compose/_to_row.html.twig.
     */
    toggleFields() {
        if (false === this.hasFieldsTarget) {
            return;
        }

        const hidden = this.fieldsTarget.classList.toggle('hidden');

        if (this.hasFieldsChevronTarget) {
            this.fieldsChevronTarget.classList.toggle('rotate-180', false === hidden);
        }
    }

    /**
     * Unfold the address block, if it is folded.
     *
     * Cc and Bcc are asked for from the To row, and in an inline window that
     * row is in the HEADER while the fields they reveal are in the block below
     * it — so without this, pressing "Cc" un-hid a row inside something still
     * hidden and looked like a button that did nothing.
     */
    _revealFields() {
        if (false === this.hasFieldsTarget || false === this.fieldsTarget.classList.contains('hidden')) {
            return;
        }

        this.fieldsTarget.classList.remove('hidden');

        if (this.hasFieldsChevronTarget) {
            this.fieldsChevronTarget.classList.add('rotate-180');
        }
    }

    // ── Keyboard ──────────────────────────────────────────────────────

    /**
     * Tab out of an address field.
     *
     * With its dropdown open Tom Select consumes the keystroke itself
     * (selectOnTab: commit the highlighted suggestion, or the typed address)
     * and calls preventDefault — nothing left to do here. Closed, the browser
     * would move focus to the little Cc/Bcc buttons that follow the To row in
     * the DOM, which is never where you want to go next: send it to the next
     * visible address row, or to the subject.
     */
    _handleTab(event) {
        if ('Tab' !== event.key || true === event.shiftKey || true === event.defaultPrevented) {
            return;
        }

        const wrapper = event.target.closest?.('.ts-wrapper');

        if (null === wrapper || undefined === wrapper) {
            return;
        }

        if (true === this._focusAfterAddressRow(wrapper)) {
            event.preventDefault();
        }
    }

    /**
     * Enter must never be a send.
     *
     * This is the accidental-send bug, and the mechanism is plain implicit form
     * submission. A single-line <input> inside a <form> submits that form on
     * Enter unless something calls preventDefault, and this form's action is
     * the send URL — so any Enter the address field did not consume sent the
     * message, with whatever was (or was not) typed.
     *
     * Tom Select consumes the key only when it has a use for it: an active
     * suggestion to commit, or a createItem() that succeeds. Type something
     * with no `@` — it matches no contact, and createFilter refuses to make a
     * chip of it — and neither applies, so the keystroke fell through to the
     * browser and the mail went out to nobody with no subject and no body.
     * That is why every existing test missed it: they all type real addresses,
     * which Tom Select always swallows.
     *
     * So: Enter is claimed here unconditionally (bar the explicit Ctrl/Cmd
     * shortcut), and *then* asked what it should have meant. In an address
     * field that is "commit a chip", and a value that cannot become one is
     * reported rather than silently dropped.
     *
     * Runs on the container so Tom Select's own handler goes first;
     * defaultPrevented is how we know it already dealt with the key.
     */
    _handleEnter(event) {
        if (true === event.isComposing) {
            return;
        }

        // The one deliberate keyboard send, Gmail's shortcut: ⌘/Ctrl+Enter
        // unless the reader put it on another key (#1147, assets/chords.js).
        // Explicit, so it is not the footgun the bare key was.
        // send_other is the chevron's other way to send (#1012).
        const action = chordAction(event);

        if ('send' === action || 'send_other' === action) {
            event.preventDefault();
            this._requestSend('send_other' === action ? this._otherSendButton() : null);

            return;
        }

        if ('Enter' !== event.key) {
            return;
        }

        // Tom Select committed a chip, or opened its menu — either way it has
        // already stopped this reaching the form.
        if (true === event.defaultPrevented) {
            return;
        }

        const target = event.target;

        // The body is a contenteditable, where Enter is a newline and there is
        // no implicit submission to guard against.
        if (true === target?.isContentEditable) {
            return;
        }

        if (false === (target instanceof HTMLInputElement)) {
            return;
        }

        // Nothing below this line may fall through to the browser.
        event.preventDefault();

        // An address row, specifically — not merely a Tom Select. The typeface
        // and size pickers are Tom Selects too now, and a filter string typed
        // into one of those is not an address anybody failed to enter.
        const row = this._addressRows().find((candidate) => candidate.contains(target));

        if (undefined === row) {
            // Subject, and anything else single-line: Enter moves on rather
            // than sending. Gmail does the same.
            this._focusBody();

            return;
        }

        this._commitTypedAddress(target.closest('.ts-wrapper'), target);
    }

    /**
     * Turn what is typed in an address field into a chip, or say why not.
     *
     * Tom Select is asked to do it rather than being worked around: createItem
     * applies the same createFilter the field is configured with, so the answer
     * here and the answer to a blur or a Tab are the same answer.
     */
    _commitTypedAddress(wrapper, input) {
        const typed = input.value.trim();

        if ('' === typed || null === wrapper) {
            return;
        }

        const select = this._tomSelectFor(wrapper);

        if (false === this.constructor.ADDRESS.test(typed)) {
            this._reportError(this._t('invalidAddress', '"%s" is not a valid email address').replace('%s', typed));

            return;
        }

        this._clearError();

        if (null === select) {
            return;
        }

        select.createItem(typed, false);
        select.setTextboxValue('');
        select.focus();
    }

    /**
     * A pasted list of addresses becomes one chip per address.
     *
     * What other clients put on the clipboard is a list — `a@x.fr; b@y.fr`
     * from Outlook, `Ann <a@x.fr>, Bob <b@y.fr>` from Gmail, one per line from
     * a spreadsheet, or simply `a@x.fr b@y.fr` — and Tom Select took it as a
     * single search string, which matched nothing and could not become a chip
     * either. Its own `splitOn` does not help: it splits on commas inside a
     * quoted name, and its pieces still go through createFilter whole, so
     * every `Name <address>` failed.
     *
     * Anything that is not an address stays in the box and is reported, the
     * way Send treats it: the rest of the list is still added.
     */
    _pasteAddresses(event, select) {
        const text = event.clipboardData?.getData('text/plain') ?? '';

        // `;`, `,`, a new line or a space separates two addresses, but a space
        // inside a name does not: `Jean Dupont <jd@x.fr>` is one recipient,
        // and so is `"Doe, Jane" <j@d.fr>`. A name runs up to its `<…>` and
        // has no `@` outside quotes, so the address in front of it in
        // `a@x.fr Jean <jd@x.fr>` is not swallowed into the name.
        const pieces = (text.match(/(?:"[^"]*"|[^<>"@;,\r\n])*<[^<>]*>|[^\s<>;,"]+/g) ?? [])
            .map((piece) => piece.trim())
            .filter((piece) => '' !== piece)
            .map((piece) => {
                const bracketed = piece.match(/<([^<>]*)>$/);

                return {
                    piece,
                    address: (null !== bracketed ? bracketed[1] : piece).trim().replace(/^mailto:/i, ''),
                };
            });

        const valid = pieces.filter(({ address }) => true === this.constructor.ADDRESS.test(address));

        // Left to Tom Select, so its suggestions still open on what was
        // pasted: one plain address, and anything with no address in it at all
        // — `Jean Dupont` is a contact to look up, not two bad addresses.
        if (0 === valid.length || (1 === pieces.length && pieces[0].piece === pieces[0].address)) {
            return;
        }

        event.preventDefault();

        const refused = [];

        // A chip for a known contact has the contact's id as its value, so
        // createItem() would not see the address as taken and add it twice.
        const present = select.items.map((value) => String(select.options[value]?.text ?? value).toLowerCase());

        for (const { piece, address } of pieces) {
            if (false === this.constructor.ADDRESS.test(address)) {
                refused.push(piece);

                continue;
            }

            const lower = address.toLowerCase();

            if (present.some((text) => text === lower || text.endsWith(`<${lower}>`))) {
                continue;
            }

            present.push(lower);
            select.createItem(address, false);
        }

        select.setTextboxValue(refused.join('; '));
        select.plmailTyped = refused.join('; ');

        // After the chips: adding one clears the error line.
        if (refused.length > 0) {
            this._reportError(this._t('invalidAddress', '"%s" is not a valid email address').replace('%s', refused[0]));
        }
    }

    /** The key printed on Send and on the other way to send; nothing for one without a key. */
    sendKeyTargetConnected(key) {
        const binding = chordOf(key.dataset.shortcut);

        key.textContent = null === binding ? '' : buttonKeyLabel(binding);
    }

    /** The Tom Select instance behind a rendered `.ts-wrapper`. */
    _tomSelectFor(wrapper) {
        // The bundle hangs the instance off the original <select>, which Tom
        // Select leaves in the DOM (hidden) next to the wrapper it built.
        // No wrapper yet while Tom Select is still building the row.
        const select = wrapper?.parentElement?.querySelector('select');

        return select?.tomselect ?? null;
    }

    /** The To/Cc/Bcc rows, in tab order. */
    _addressRows() {
        return [
            this.hasToFieldTarget ? this.toFieldTarget : null,
            this.hasCcFieldTarget ? this.ccFieldTarget : null,
            this.hasBccFieldTarget ? this.bccFieldTarget : null,
        ].filter((row) => null !== row);
    }

    /**
     * Every row that takes addresses: the recipients and Reply-To (#1237).
     * For what any address field needs — a name, the paste and typo
     * handling, committing what was typed before a send. What is about who
     * receives the mail stays on _addressRows(), which Reply-To is not in.
     */
    _addressFieldRows() {
        return [
            this.hasReplyToFieldTarget ? this.replyToFieldTarget : null,
            ...this._addressRows(),
        ].filter((row) => null !== row);
    }

    /** Focus the first visible address row after `wrapper`, else the subject. */
    _focusAfterAddressRow(wrapper) {
        const rows  = this._addressRows();
        const index = rows.findIndex((row) => row.contains(wrapper));

        if (-1 === index) {
            return false;
        }

        for (const row of rows.slice(index + 1)) {
            if (true === row.classList.contains('hidden')) {
                continue;
            }

            const input = row.querySelector('.ts-control input');

            if (null !== input) {
                input.focus();

                return true;
            }
        }

        if (false === this.hasSubjectTarget) {
            return false;
        }

        this.subjectTarget.focus();

        return true;
    }

    // ── Quoted content ────────────────────────────────────────────────

    /**
     * Wraps every top-level blockquote and forwarded-message div in a
     * collapsible toggle so the compose window doesn't grow unbounded.
     *
     * The box is sealed (`contenteditable="false"`), not just its button
     * (#1210). Only the button used to be, so the box itself was ordinary
     * text: the caret could stand in it in front of the button, and whatever
     * was typed or pasted there went into the box. Send's emptiness check
     * takes the box out before counting, so it asked "This message has no
     * text" about lines the writer could read. Deleting the quote was the
     * usual way in — the line above went, the box stayed because its button
     * cannot be deleted, and everything typed after that went in with it.
     * Sealed, the caret cannot enter it and a delete takes it whole.
     *
     * Unfolded, the quote itself is editable, so it can still be trimmed; the
     * box around it stays sealed, so the button's side of it never becomes
     * somewhere to write. In front of the box is outside it, and
     * _keepLineAboveQuote() keeps a line there to write in.
     */
    _collapseQuotedContent() {
        const editor = this.bodyTarget;

        // [data-quoted] is what buildQuotedHtml emits today; the other two
        // match drafts saved before that marker existed.
        const quoted = Array.from(editor.querySelectorAll(
            `:scope > [data-quoted], :scope > ${HISTORY_QUOTE}, :scope > div[style*="border-top"]`,
        ));

        if (quoted.length === 0) {
            return;
        }

        quoted.forEach((node) => {
            if (node.dataset.quoteWrapped) {
                return;
            }

            const wrapper = document.createElement('div');
            wrapper.dataset.quoteWrapped = '1';
            wrapper.contentEditable = 'false';
            wrapper.style.cssText = 'margin-top: 0.5em;';

            // One chip, drawn by the rule that draws the recipient chips
            // (.quote-chip beside .ts-control .item in tom-select.css), with
            // its × inside it. It was two outlined pills of its own, styled
            // inline, which looked like nothing else in the window.
            const chip = document.createElement('span');
            chip.contentEditable = 'false';
            chip.dataset.quoteChip = '1';
            chip.className = 'quote-chip';

            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.dataset.quoteToggle = '1';
            toggle.className = 'quote-chip-label';
            toggle.textContent = `··· ${this._t('quoteShow', 'show quoted text')}`;

            toggle.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                const isHidden = node.style.display === 'none';
                node.style.display = isHidden ? '' : 'none';

                if (isHidden) {
                    node.contentEditable = 'true';
                } else {
                    node.removeAttribute('contenteditable');
                }

                toggle.textContent = isHidden
                    ? `··· ${this._t('quoteHide', 'hide quoted text')}`
                    : `··· ${this._t('quoteShow', 'show quoted text')}`;
            });

            // The way to delete the quote on purpose. Sealed, it cannot be
            // selected with the writer's text any more — select-all stops at
            // the box — and a caret's Backspace or Delete beside it is
            // refused (_guardQuoteDelete), so it needs a control of its own.
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.dataset.quoteRemove = '1';
            remove.className = 'remove';
            remove.textContent = '×';
            remove.title = this._t('quoteRemove', 'remove quoted text');
            remove.setAttribute('aria-label', remove.title);

            remove.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                this._removeQuote(wrapper);
            });

            // Clicks on the chip must not move the editor's caret.
            chip.addEventListener('mousedown', (e) => {
                e.preventDefault();
                e.stopPropagation();
            });

            chip.append(toggle, remove);
            node.parentNode.insertBefore(wrapper, node);
            wrapper.appendChild(chip);
            wrapper.appendChild(node);

            // Start collapsed.
            node.style.display = 'none';
        });
    }

    /**
     * Places the cursor at the very start of the editor (before any
     * quoted content) and scrolls the editor to the top.
     */
    _focusCursorAtTop() {
        const editor = this.bodyTarget;

        // preventScroll: inside the thread pane, a plain focus() yanks the
        // conversation to the top the moment the card mounts.
        //
        // _quietFocus: this is the window putting the caret in the text as it
        // opens, not somebody clicking into it, so the attachment strip stays
        // open (see collapseAttachments). A reply that arrives with a file on
        // it, the signed copy of a PDF for one, has to show that file.
        this._quietFocus = true;
        try {
            editor.focus({ preventScroll: true });
        } finally {
            this._quietFocus = false;
        }

        // Fullscreen is fixed to the viewport — there is nothing to scroll to.
        if (true === this.inlineValue && false === this._isMobile()) {
            this.element.scrollIntoView({ block: 'nearest' });
        }

        const firstNode = this._firstEditableNode(editor);
        if (firstNode === null) {
            return;
        }

        try {
            const range = document.createRange();
            const sel   = window.getSelection();
            range.setStart(firstNode, 0);
            range.collapse(true);
            sel.removeAllRanges();
            sel.addRange(range);
        } catch (_) {
            // Silently ignore — editor is still focused.
        }

        // The address rows and the editor share one scroll region, so the
        // thing to rewind is that region, not the editor.
        if (this.hasScrollerTarget) {
            this.scrollerTarget.scrollTop = 0;
        }

        editor.scrollTop = 0;
    }

    /** Returns the first child node of `editor` that is not a quote wrapper. */
    _firstEditableNode(editor) {
        for (const child of editor.childNodes) {
            if (child.dataset && child.dataset.quoteWrapped) {
                continue;
            }

            if (child.nodeType === Node.TEXT_NODE) {
                return child;
            }

            if (child.nodeType === Node.ELEMENT_NODE) {
                const inner = child.firstChild;
                if (inner !== null) {
                    return inner;
                }

                return child;
            }
        }

        // Nothing but the folded quote. This used to return the box itself,
        // which put the caret inside it, in front of its button (#1210); the
        // line connect() keeps above it is where the caret goes instead.
        this._keepLineAboveQuote();

        const box = editor.querySelector(':scope > [data-quote-wrapped]');
        const line = box?.previousElementSibling ?? null;

        return null === line ? editor.firstChild : line;
    }

    /** A new empty line in front of `node`, in the editor's own line shape (a <div>, #807). */
    _lineBefore(node) {
        const line = document.createElement('div');

        line.appendChild(document.createElement('br'));
        node.before(line);

        return line;
    }

    /**
     * A caret's Backspace or Delete never takes the folded quote (#1210).
     *
     * Sealing the quote made it something a delete takes whole, and Chrome
     * takes it from places it should not: Backspace in an empty first line
     * removed the line and the quote with it, while the range Chrome
     * announced for that delete was the empty line alone — so the announced
     * range cannot be what this goes by, and the caret's position is.
     * Cancelled: a delete at the very start of the body (there is nothing
     * before it to delete), backwards from the line just below the quote,
     * and forwards from the line just above it. A selection is the writer
     * saying what goes, and is left to the browser: selecting the quote and
     * deleting it still deletes it.
     */
    _guardQuoteDelete(event) {
        if (false === event.inputType.startsWith('delete')) {
            return;
        }

        const selection = window.getSelection();

        if (null === selection || 0 === selection.rangeCount || false === selection.isCollapsed) {
            return;
        }

        const backward = event.inputType.endsWith('Backward');
        const forward = event.inputType.endsWith('Forward');

        if (false === backward && false === forward) {
            return;
        }

        const line = this._topLevelBlock(selection.anchorNode);

        if (null === line || this.bodyTarget.querySelector(':scope > [data-quote-wrapped]') === null) {
            return;
        }

        const edge = document.createRange();

        if (backward) {
            edge.setStart(line, 0);
            edge.setEnd(selection.anchorNode, selection.anchorOffset);
        } else {
            edge.setStart(selection.anchorNode, selection.anchorOffset);
            edge.setEnd(line, line.childNodes.length);
        }

        // Not at the line's edge: the delete stays inside the line.
        if ('' !== edge.toString() || null !== edge.cloneContents().querySelector('img')) {
            return;
        }

        const neighbour = this._blockBeside(line, backward ? 'previousSibling' : 'nextSibling');
        const sealed = neighbour instanceof Element && neighbour.matches('[data-quote-wrapped]');

        if (true === sealed || (true === backward && null === neighbour)) {
            event.preventDefault();
        }
    }

    /**
     * Delete a folded quote, box and all, as one undoable step.
     *
     * Through the editor's own delete rather than node.remove(): that keeps
     * it on the undo stack, so Ctrl+Z brings the quote back — with its
     * buttons, which are the same nodes and keep their listeners.
     *
     * The selection runs from the end of the line above to the start of an
     * empty line put in after the box, not around the box alone. A selection
     * that ends after a sealed block has no caret position to end at when the
     * block is last in the editor, so Chrome collapsed it to the end of the
     * line above and the "delete" was a Backspace: the last character the
     * writer typed went, and the quote stayed. The empty line rather than
     * whatever follows, because the delete joins the two ends: joined to the
     * signature, its first line would have run on from the writer's last.
     */
    _removeQuote(box) {
        this._keepLineAboveQuote();

        const above = this._blockBeside(box, 'previousSibling');

        if (null === above) {
            return;
        }

        const below = document.createElement('div');

        below.appendChild(document.createElement('br'));
        box.after(below);

        const selection = window.getSelection();
        const range = document.createRange();

        range.selectNodeContents(above);
        range.collapse(false);
        range.setEnd(below, 0);

        this.bodyTarget.focus({ preventScroll: true });
        selection.removeAllRanges();
        selection.addRange(range);
        document.execCommand('delete');

        this._afterBodyEdit();
    }

    /**
     * An unfolded quote edited down to nothing takes its box with it.
     *
     * The other way to delete the quote on purpose: unfold it, select what is
     * in it, delete. Without this, the box stayed behind with nothing in it,
     * a "hide quoted text" pill over an empty space. Only the quote the edit
     * was in, so a quote that arrived empty is not swept away by a keystroke
     * elsewhere, and never one still waiting for its decrypted original
     * (data-quote-sealed, filled in by the encryption controller).
     */
    _dropEmptiedQuote(event) {
        const box = event.target instanceof Element ? event.target.closest('[data-quote-wrapped]') : null;
        const quote = box?.querySelector(`:scope > [data-quoted], :scope > ${HISTORY_QUOTE}, :scope > div[style*="border-top"]`) ?? null;

        if (null === quote || null !== quote.querySelector('img, [data-quote-sealed]') || '' !== quote.textContent.trim()) {
            return;
        }

        this._removeQuote(box);
    }

    /** The child of the editor that holds `node`, or null outside it. */
    _topLevelBlock(node) {
        let current = node;

        while (null !== current && current.parentNode !== this.bodyTarget) {
            current = current.parentNode;
        }

        return current;
    }

    /** The next block in `direction`, past the whitespace between blocks. */
    _blockBeside(node, direction) {
        let current = node[direction];

        while (current?.nodeType === Node.TEXT_NODE && '' === current.textContent.trim()) {
            current = current[direction];
        }

        return current;
    }

    /**
     * Keep a line above the folded quote when nothing else is (#1210).
     *
     * The writer asked for the caret to be able to stand in front of the
     * quote and still be outside it. Next to a sealed block at the top of an
     * editor there is no such place without a line: Chrome has no caret
     * position in front of a non-editable first block, so a click there lands
     * nowhere and typed keys do nothing at all — not even a beforeinput to
     * catch. Making the line on the first key was tried for that reason, and
     * there is no first key to catch. So the line is kept instead: on open,
     * and after every edit, which is how it goes — deleting the quote's
     * neighbour, selecting from the top and cutting.
     *
     * Only above the first block. Below the quote is where the signature and
     * a bottom-posted answer go, and both make their own line.
     */
    _keepLineAboveQuote() {
        if (false === this.hasBodyTarget) {
            return;
        }

        // The reply arrives as indented server HTML: whitespace-only text
        // between blocks is layout, not a line.
        let first = this.bodyTarget.firstChild;

        while (first?.nodeType === Node.TEXT_NODE && '' === first.textContent.trim()) {
            first = first.nextSibling;
        }

        if (false === (first instanceof Element && first.matches('[data-quote-wrapped]'))) {
            return;
        }

        const line = this._lineBefore(first);

        // Backspace on the last line above the quote removes it and leaves
        // the caret at the top level of the editor, where it is drawn nowhere
        // and the next Delete takes the quote with it. The caret goes into
        // the new line — but only from there: a caret anywhere else is the
        // writer's, and stays.
        const selection = window.getSelection();
        const anchor = selection?.anchorNode ?? null;
        const stranded = anchor === this.bodyTarget
            || (anchor?.parentNode === this.bodyTarget && anchor.nodeType === Node.TEXT_NODE && '' === anchor.textContent.trim());

        if (true === stranded && true === selection.isCollapsed) {
            const range = document.createRange();

            range.setStart(line, 0);
            range.collapse(true);
            selection.removeAllRanges();
            selection.addRange(range);
        }
    }

    // ── Minimize ──────────────────────────────────────────────────────

    toggleMinimize() {
        // Fullscreen has nothing to minimize into — the dock is not on screen.
        if (true === this._isMobile()) {
            return;
        }

        // Can't minimize while expanded — collapse first
        if (this.expandedValue) {
            this.expandedValue = false;
            return;
        }
        this.minimizedValue = !this.minimizedValue;
    }

    minimizedValueChanged() {
        const minimized = this.minimizedValue;

        if (this.hasCollapsibleTarget) {
            this.collapsibleTarget.style.display = minimized ? 'none' : '';
        }

        if (this.hasMinimizeIconTarget) {
            this.minimizeIconTarget.className = minimized
                ? 'sym sym-chevron-up text-xs'
                : 'sym sym-minus text-xs';
        }

        // Must track the header's rounded-t-pane: both follow the theme radius,
        // so a fixed value here disagrees at every setting but the default.
        this.element.classList.toggle('rounded-b-pane', minimized);
    }

    // ── Expand / fullscreen ───────────────────────────────────────────

    toggleExpand() {
        if (true === this._isMobile()) {
            return;
        }

        this.expandedValue = !this.expandedValue;
    }

    expandedValueChanged() {
        // Mobile is already fullscreen and sizes itself from the visual
        // viewport; the inline styles below would fight that.
        if (true === this.inlineValue || true === this._isMobile()) {
            return;
        }

        const expanded = this.expandedValue;
        const el = this.element;

        if (expanded) {
            this.minimizedValue = false;

            // `bottom` after `inset`, and `max-height: none` after the
            // .compose-dock cap in app.css would otherwise apply: expanded, the
            // window is anchored top and bottom, so clearing the keyboard is a
            // matter of lifting its bottom edge and letting `height: auto` take
            // the difference — no cap needed, and a cap would only leave a
            // second gap under it.
            //
            // `--keyboard-lift` rather than `--keyboard-inset`, and a
            // `min-height` under it, for the reason app.css gives where the two
            // are defined: on a screen short enough that the lift leaves less
            // room than the window's own header and action bar, a box anchored
            // top and bottom spills those out of its bottom edge instead of
            // shrinking them. `min-height` over-constrains the box on purpose —
            // `bottom` is the declaration that loses, which is the right one to
            // lose, since the alternative is a title bar off the top.
            el.style.cssText = `
                position: fixed;
                inset: 1rem;
                bottom: calc(1rem + var(--keyboard-lift, 0px));
                width: auto;
                max-width: none;
                height: auto;
                max-height: none;
                min-height: 20rem;
                margin: 0;
                z-index: 50;
                display: flex;
                flex-direction: column;
            `;

            // The body fills the window, and grows past it with a long
            // message so the scroller around it scrolls. The wrapper becomes
            // the flex column that `flex-grow` needs.
            //
            // This used to be `closest('div').style.flex = '1'` plus
            // `height: 0` on the editor. closest() starts at the element
            // itself, and the editor is a <div>, so the wrapper never became a
            // flex container; `height: 0` lost to `min-h-[170px]`, and the
            // editor's [contain:paint] clipped everything past 170px instead
            // of letting it scroll (#262). `1 0 auto`, not `1`: the editor may
            // grow to fill but never shrink below its content.
            //
            // The plain-text field gets the same fill. A textarea scrolls
            // itself, so it is sized by the window and not by its text.
            if (this.hasBodyTarget) {
                const wrap = this.bodyTarget.parentElement;
                wrap.style.display       = 'flex';
                wrap.style.flexDirection = 'column';
                this.bodyTarget.style.flex = '1 0 auto';
            }

            if (this.hasPlainBodyTarget) {
                this.plainBodyTarget.style.flex = '1 1 auto';
            }

            document.body.style.overflow = 'hidden';

        } else {
            el.style.cssText = '';
            this._resetExpandedBody();

            document.body.style.overflow = '';
        }

        this._syncExpandIcon(expanded);
    }

    /** Undo the inline sizing the expanded dock puts on the editor. */
    _resetExpandedBody() {
        if (false === this.hasBodyTarget) {
            return;
        }

        const wrap = this.bodyTarget.parentElement;
        wrap.style.display       = '';
        wrap.style.flexDirection = '';
        this.bodyTarget.style.flex = '';

        if (this.hasPlainBodyTarget) {
            this.plainBodyTarget.style.flex = '';
        }
    }

    _syncExpandIcon(expanded) {
        if (this.hasExpandIconTarget) {
            this.expandIconTarget.className = expanded
                ? 'sym sym-exit-full-view text-[10px]'
                : 'sym sym-full-view text-[10px]';
        }
    }

    // ── From dropdown ─────────────────────────────────────────────────

    toggleFromDropdown() {
        const open = !this.fromDropdownTarget.classList.contains('hidden');
        if (open) {
            this._closeFromDropdown();
        } else {
            this.fromDropdownTarget.classList.remove('hidden');
            this.fromChevronTarget.style.transform = 'rotate(180deg)';
            document.addEventListener('click', this._boundCloseDropdown, { capture: true, once: true });
        }
    }

    selectAccount(event) {
        const btn = event.currentTarget;

        this._chooseFrom(btn.dataset.value, btn.dataset.label);
    }

    /**
     * Send as an address typed at one of an account's catch-all domains (#93).
     *
     * The token is the ordinary "accountId|address" one, added to the hidden
     * select as an option of its own, because the form posts the select and a
     * value it has no option for is not posted at all. The server decides
     * whether the address may be sent as — ComposeType::catchAllOption(), the
     * same check a reply from such an address passes — so all this checks is
     * that what was typed is a local part at all. A `|` is refused here
     * because the token is split on it.
     */
    useTypedFrom(event) {
        const row    = event.currentTarget.closest('[data-from-typed]');
        const input  = row?.querySelector('[data-from-local]');
        const domain = row?.querySelector('[data-from-domain]')?.value ?? '';
        const local  = String(input?.value ?? '').trim().toLowerCase();

        if (null === row || '' === domain || false === /^[a-z0-9.!#$%&'*+/=?^_`{}~-]+$/.test(local)
            || local.startsWith('.') || local.endsWith('.') || local.includes('..')) {
            input?.setAttribute('aria-invalid', 'true');
            input?.focus();

            return;
        }

        input.removeAttribute('aria-invalid');

        const address = `${local}@${domain}`;
        const value   = `${row.dataset.account}|${address}`;
        const name    = row.dataset.name ?? '';
        const label   = '' !== name ? `${name} <${address}>` : address;

        if (false === [...this.accountSelectTarget.options].some((option) => option.value === value)) {
            this.accountSelectTarget.add(new Option(label, value));
        }

        input.value = '';
        this._chooseFrom(value, label);
    }

    /**
     * A click anywhere closes the From menu, except in the row where an
     * address is being typed: that row is inside the menu, and closing it on
     * the first click into its field would make it impossible to type in.
     */
    _onDocumentClickForFrom(event) {
        if (this.hasFromDropdownTarget && this.fromDropdownTarget.contains(event?.target ?? null)
            && null !== event.target.closest('[data-from-typed]')) {
            document.addEventListener('click', this._boundCloseDropdown, { capture: true, once: true });

            return;
        }

        this._closeFromDropdown();
    }

    _chooseFrom(value, label) {
        const previous = this.accountSelectTarget.value;

        this.accountSelectTarget.value = value;
        this.fromLabelTarget.textContent = label;

        this.fromDropdownTarget.querySelectorAll('button[data-value]').forEach(b => {
            const selected = b.dataset.value === value;
            b.classList.toggle('bg-accent-soft', selected);
            b.classList.toggle('text-accent', selected);
        });

        // The signature follows the address, and ONLY the signature: the swap
        // is scoped to the [data-pl-signature] block, so a paragraph already
        // typed above it is untouched. Changing From must never cost someone
        // what they have written.
        this._swapSignature(value);
        this._swapDefaultBcc(previous, value);
        this._swapDefaultReplyTo(previous, value);
        this._hintReplyTo();
        this.syncSendSize();

        this._closeFromDropdown();
    }

    // ── What the From can send (#1205) ────────────────────────────────

    /**
     * The size line under the body: nothing while the draft is under half of
     * what its From can send, "About 12 of 35 MB" above that, and the refusal
     * Send would give once it is over. Nothing at all for a From whose limit
     * is not known yet.
     */
    syncSendSize() {
        if (false === this.hasSendSizeTarget) {
            return;
        }

        const state = this._sendSizeState();

        if (null === state || state.bytes * 2 < state.limit) {
            this.sendSizeTarget.hidden = true;
            this.sendSizeTarget.textContent = '';

            return;
        }

        this.sendSizeTarget.hidden = false;
        this.sendSizeTarget.textContent = true === state.over ? state.refusal : this._t('sendSizeMeter', 'About %size% of %limit% MB')
            .replace('%size%', state.size)
            .replace('%limit%', state.limitText);
        this.sendSizeTarget.classList.toggle('text-danger', true === state.over);
        this.sendSizeTarget.classList.toggle('text-ink-muted', false === state.over);
    }

    /** The draft against the chosen From's limit, or null when it has none. */
    _sendSizeState() {
        const from  = this.hasFromDropdownTarget && this.hasAccountSelectTarget
            ? [...this.fromDropdownTarget.querySelectorAll('button[data-value]')]
                .find((button) => button.dataset.value === this.accountSelectTarget.value)
            : undefined;
        const limit = Number(from?.dataset.sendLimit ?? 0);

        if (undefined === from || false === limit > 0) {
            return null;
        }

        const bytes     = this._estimatedMimeBytes();
        const over      = bytes > limit;
        const size      = this._megabytes(bytes);
        const limitText = this._megabytes(limit);
        const key       = undefined !== from.dataset.sendViaGraph ? 'sendSizeOverGraph' : 'sendSizeOver';
        const refusal   = this._t(key, 'This message is about %size% MB, and %account% accepts up to %limit% MB.')
            .replace('%size%', size)
            .replace('%limit%', limitText)
            .replace('%account%', from.dataset.label ?? '');

        return { bytes, limit, over, size, limitText, refusal };
    }

    /**
     * The message as the server will count it, from what the window holds.
     * Roughly App\Domain\Helper\MimeSize::estimate(), kept in step by hand:
     * the files exactly (base64 in 76-character lines), headers and body
     * roughly. The server's own estimate decides at Send.
     */
    _estimatedMimeBytes() {
        const base64 = (bytes) => {
            if (false === bytes > 0) {
                return 0;
            }

            const encoded = 4 * Math.ceil(bytes / 3);

            return encoded + 2 * Math.ceil(encoded / 76);
        };

        let bytes = 4 * 1024;

        if (true === this.hasAttachmentsTarget) {
            for (const part of this.attachmentsTarget.querySelectorAll('[data-compose-part]')) {
                bytes += 512 + (part.dataset.partName ?? '').length + base64(Number(part.dataset.partSize ?? 0));
            }
        }

        if (true === this.hasBodyTarget) {
            const html = this.bodyTarget.innerHTML;

            bytes += new TextEncoder().encode(html).length * 1.1;
        }

        return Math.round(bytes);
    }

    /** Whole megabytes above ten, one decimal below — SendSizeCheck::megabytes(). */
    _megabytes(bytes) {
        const mb = bytes / (1024 * 1024);

        return mb >= 10 ? String(Math.round(mb)) : Math.max(0.1, Math.round(mb * 10) / 10).toFixed(1);
    }

    // ── Default Bcc ───────────────────────────────────────────────────

    /**
     * The keys a From token is looked up under, most particular first: the
     * token itself; the account and address alone, since an option for one of
     * an address's other names (#764) carries the name as a third part and
     * signs and copies exactly as the address does; and the account's
     * catch-all wildcard, for an address no row names.
     */
    _fromKeys(token) {
        const parts = String(token).split('|');

        return [String(token), parts.slice(0, 2).join('|'), `${parts[0]}|*`];
    }

    /** The default Bcc list of one From token. See DefaultBccProvider::tokenMap(). */
    _defaultBccFor(token) {
        const map = this.hasDefaultBccValue ? this.defaultBccValue : {};
        const key = this._fromKeys(token).find((candidate) => undefined !== map?.[candidate]);

        return undefined !== key ? map[key] : [];
    }

    /**
     * Trade the copies the old From asked for for the ones the new From asks
     * for, the way the signature is traded.
     *
     * Only the old address's own defaults are taken out: an address the
     * sender typed into Bcc themselves is theirs, and stays. One that is
     * both — typed by hand and also a default — cannot be told apart and goes
     * with the default, which is the same answer the new From would have
     * given had it been chosen first. Nothing new is added that the message
     * already goes to in To or Cc.
     */
    _swapDefaultBcc(previous, next) {
        if (previous === next || false === this.hasBccFieldTarget) {
            return;
        }

        const select = this._tomSelectFor(this.bccFieldTarget.querySelector('.ts-wrapper'));

        if (null === select) {
            return;
        }

        const lower    = (list) => list.map((address) => String(address).toLowerCase());
        const outgoing = lower(this._defaultBccFor(previous));
        const incoming = lower(this._defaultBccFor(next));

        [...select.items].forEach((value) => {
            const address = this._chipAddress(select, value).toLowerCase();

            if (outgoing.includes(address) && false === incoming.includes(address)) {
                select.removeItem(value);
            }
        });

        const present = new Set();

        this._addressRows().forEach((row) => {
            const field = this._tomSelectFor(row.querySelector('.ts-wrapper'));

            field?.items.forEach((value) => present.add(this._chipAddress(field, value).toLowerCase()));
        });

        const added = incoming.filter((address) => false === present.has(address));

        added.forEach((address) => select.createItem(address, false));

        // Shown, without unfolding an inline window's header: a reply that
        // keeps From/Cc/Bcc folded away still keeps them folded, and opening
        // the chevron shows the row.
        if (added.length > 0) {
            this.bccFieldTarget.classList.remove('hidden');

            if (this.hasBccBtnTarget) {
                this.bccBtnTarget.classList.add('hidden');
            }
        }
    }

    /** The default Reply-To list of one From token. See DefaultReplyToProvider::tokenMap(). */
    _defaultReplyToFor(token) {
        const map = this.hasDefaultReplyToValue ? this.defaultReplyToValue : {};
        const key = this._fromKeys(token).find((candidate) => undefined !== map?.[candidate]);

        return undefined !== key ? map[key] : [];
    }

    /**
     * Trade the old From's default Reply-To for the new one's (#1237), as
     * _swapDefaultBcc() trades the copies: only the old address's defaults
     * are taken out, so a Reply-To typed for this message stays. Unlike Bcc,
     * nothing is held back for being in To or Cc — a Reply-To sends nobody
     * anything, so naming a recipient there is no second copy.
     */
    _swapDefaultReplyTo(previous, next) {
        if (previous === next || false === this.hasReplyToFieldTarget) {
            return;
        }

        const select = this._tomSelectFor(this.replyToFieldTarget.querySelector('.ts-wrapper'));

        if (null === select) {
            return;
        }

        const lower    = (list) => list.map((address) => String(address).toLowerCase());
        const outgoing = lower(this._defaultReplyToFor(previous));
        const incoming = lower(this._defaultReplyToFor(next));
        const present  = new Set();

        [...select.items].forEach((value) => {
            const address = this._chipAddress(select, value).toLowerCase();

            if (outgoing.includes(address) && false === incoming.includes(address)) {
                select.removeItem(value);
            } else {
                present.add(address);
            }
        });

        const added = incoming.filter((address) => false === present.has(address));

        added.forEach((address) => select.createItem(address, false));

        // Shown when the new From brings one, without unfolding an inline
        // window's header, as the Bcc row is.
        if (added.length > 0) {
            this._setReplyToOpen(true);
        }
    }

    /**
     * The From address, greyed, in a Reply-To row with nothing in it: that is
     * where replies go then. Only a hint, never sent, and gone while there is
     * an address, which is why the row's own changes come through here too.
     */
    _hintReplyTo() {
        const select = this.hasReplyToFieldTarget
            ? this._tomSelectFor(this.replyToFieldTarget.querySelector('.ts-wrapper'))
            : null;

        if (null === select) {
            return;
        }

        if (true !== select.plmailHinted) {
            select.plmailHinted = true;
            select.on('item_add', () => this._hintReplyTo());
            select.on('item_remove', () => this._hintReplyTo());
        }

        const from = this.hasAccountSelectTarget ? this.accountSelectTarget.value : '';

        select.settings.placeholder = 0 === select.items.length ? (String(from).split('|')[1] ?? '') : '';
        select.control_input.setAttribute('placeholder', select.settings.placeholder);
    }

    /** The Reply-To row shown and the word on the From line hidden, or back. */
    _setReplyToOpen(open) {
        this.replyToFieldTarget.classList.toggle('hidden', false === open);

        if (this.hasReplyToBtnTarget) {
            this.replyToBtnTarget.classList.toggle('hidden', open);
            this.fromBtnTarget.classList.toggle('col-span-2', open);
        }
    }

    // ── Signature ─────────────────────────────────────────────────────
    //
    // One block, marked with `data-pl-signature`, living in the body above the
    // quote. Everything here is the same operation seen from three angles:
    // there is at most one signature block, and writing a signature means
    // replacing that block's contents or creating it where the caret is.

    /**
     * The signature the current From selection signs with, as HTML, or '' when
     * that address signs with nothing.
     */
    _signatureFor(token) {
        const map = this.hasSignaturesValue ? this.signaturesValue : {};

        // An address at a catch-all domain has no entry of its own — the
        // server cannot list every local part — so it signs with the account's
        // wildcard entry, `<accountId>|*`. See SignatureProvider::tokenMap()
        // and _fromKeys().
        const key = this._fromKeys(token).find((candidate) => undefined !== map?.[candidate]);

        return undefined !== key ? map[key] : '';
    }

    _currentSignature() {
        return this._signatureFor(
            this.hasAccountSelectTarget ? this.accountSelectTarget.value : '',
        );
    }

    /**
     * A click in the empty space below the content lands in writeable text,
     * never in the signature.
     *
     * The bug this fixes: a new message opens as `<div><br></div>` + the signature
     * block, so the signature is the LAST thing in the editor and everything
     * below it is the editor's own padding. A contenteditable resolves a click
     * on its padding to the nearest position in the nearest child — the end of
     * the signature line — so the first sentence a person wrote came out as
     * "-- SIG-OUTLOOK Paul" with their text welded onto it, no separator, and
     * no way to get above it with the mouse at all.
     *
     * `event.target === bodyTarget` is what makes this precise rather than
     * clever. A click that lands ON any content — the signature text included,
     * which people legitimately edit — has that element as its target and is
     * left completely alone. Only a click on the editor's own box, which is by
     * definition a click on empty space, is redirected.
     *
     * It goes UP, to the writing space above the signature, rather than opening
     * a paragraph below it. Below the sign-off is not where the message goes,
     * and the seeded `<div><br></div>` is already sitting there for exactly this.
     */
    claimWritingSpace(event) {
        if (false === this.hasBodyTarget || event.target !== this.bodyTarget) {
            return;
        }

        const signature = this._signatureBlock();

        if (null === signature) {
            return;
        }

        this._focusWritingSpace(signature);
    }

    /**
     * Put the caret at the end of the last writeable block above `signature`,
     * making one if the body has none left.
     */
    _focusWritingSpace(signature) {
        let space = null;

        for (const child of this.bodyTarget.children) {
            if (child === signature) {
                break;
            }

            // A quote is no more writeable than the signature is: landing at
            // the end of a quoted reply is the same bug wearing a hat.
            if (null === child.closest(`[data-quote-wrapped], [data-quoted], ${HISTORY_QUOTE}`)) {
                space = child;
            }
        }

        if (null === space) {
            space = document.createElement('div');
            space.appendChild(document.createElement('br'));
            this.bodyTarget.insertBefore(space, signature);
        }

        const range = document.createRange();
        range.selectNodeContents(space);
        range.collapse(false);

        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);

        this.bodyTarget.focus();
    }

    /** The signature block currently in the body, if there is one. */
    _signatureBlock() {
        return this.hasBodyTarget
            ? this.bodyTarget.querySelector('[data-pl-signature]')
            : null;
    }

    /**
     * Toolbar button: put the signature in the body.
     *
     * Replaces the block in place when one is already there rather than
     * appending a second — clicking twice is a thing people do, and two
     * sign-offs is not what either click asked for.
     */
    insertSignature() {
        if (false === this.hasBodyTarget) { return; }

        const html = this._currentSignature();

        if ('' === html) {
            this._setStatus(this._t('noSignature', 'No signature set for this address'), 'text-ink-faint');

            return;
        }

        const existing = this._signatureBlock();

        if (existing) {
            existing.outerHTML = html;
            this._afterBodyEdit();

            return;
        }

        // No block yet: build one and hand it to the toolbar, which knows
        // where the caret was before this button stole the focus.
        const wrapper = document.createElement('div');
        wrapper.innerHTML = html;

        const node = wrapper.firstElementChild;

        if (!node) { return; }

        const toolbar = this._toolbar();

        if (toolbar) {
            toolbar._insertAtCaret(node);

            return;
        }

        this.bodyTarget.appendChild(node);
        this._afterBodyEdit();
    }

    /**
     * Swap the signature block for the newly selected identity's, and change
     * nothing else.
     *
     * The fiddly case is a body that has no block at all — a draft written
     * before the sender had a signature, or one the user deleted the block out
     * of. Nothing is inserted then: an absent signature is a decision, and
     * changing From is not the moment to overrule it.
     */
    _swapSignature(token) {
        const existing = this._signatureBlock();

        if (!existing) { return; }

        // A signature a template chose by name stays the one it chose. The
        // server marks it (SignatureProvider::block()), and following From
        // here would replace exactly the thing the template's author pinned.
        // The toolbar button still replaces it: that is somebody asking.
        if (existing.hasAttribute('data-pl-signature-pinned')) { return; }

        const html = this._signatureFor(token);

        if ('' === html) {
            existing.remove();
        } else {
            existing.outerHTML = html;
        }

        this._afterBodyEdit();
    }

    /** The toolbar controller sharing this window's element, if it is up. */
    _toolbar() {
        return this.application?.getControllerForElementAndIdentifier(
            this.element,
            'compose--compose-toolbar',
        ) ?? null;
    }

    /**
     * Mirror a scripted body change into the hidden input and wake the
     * autosave. Nothing the DOM is changed by script fires `input` on its own,
     * so without this the change is on screen and gone again on reload.
     */
    _afterBodyEdit() {
        this._toolbar()?._syncHiddenInput();

        if (this.hasBodyTarget) {
            this.bodyTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    // ── Templates ─────────────────────────────────────────────────────
    //
    // compose--template-picker fetches a template the server has already
    // filled in as far as it can (TemplateRenderer) and hands it to
    // insertTemplate(). What is left open is the recipient, and closing that
    // is this window's job because this window is the only thing that sees
    // the To field change. assets/compose/template_variables.js holds the
    // rules; these methods only decide WHEN.

    /**
     * Put a rendered template into the message.
     *
     * The subject only ever fills an empty subject line. A template dropped
     * into a reply must not rename the conversation, and a subject somebody
     * has already typed is theirs.
     *
     * @param {{subject: string, html: string}} template
     */
    insertTemplate({ subject, html }) {
        if (false === this.hasBodyTarget) { return; }

        if ('' !== (subject ?? '') && this.hasSubjectTarget && '' === this.subjectTarget.value.trim()) {
            this.subjectTarget.value = subject;
            this.subjectTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }

        const holder = document.createElement('div');
        holder.innerHTML = html;

        if (true === this._isPlainText()) {
            this._insertPlainText(this._bodyAsText(holder));
        } else {
            this._insertTemplateNodes(holder);
        }

        this._fillTemplateVariables();
    }

    /**
     * The rich half of insertTemplate().
     *
     * ONE SIGNATURE. A template that brings a signature replaces the one the
     * window opened with, for the reason insertSignature() replaces rather
     * than appends: two sign-offs is not what anyone asked for. A template
     * without one leaves the window's alone.
     *
     * WHERE IT GOES. At the caret — but a template is paragraphs, and the
     * caret is nearly always inside one. Paragraphs inserted into a paragraph
     * are something the DOM tolerates and HTML does not: the body is
     * serialised on every save and re-parsed on every reopen, and the parser
     * would split them apart again with an empty paragraph left over each
     * time. So an empty paragraph is replaced by the template, and a
     * paragraph with writing in it gets the template after it.
     */
    _insertTemplateNodes(holder) {
        if (null !== holder.querySelector('[data-pl-signature]')) {
            this._signatureBlock()?.remove();
        }

        const nodes = [...holder.childNodes];

        if (0 === nodes.length) { return; }

        const anchor = document.createElement('span');
        const toolbar = this._toolbar();

        if (toolbar) {
            toolbar._insertAtCaret(anchor);
        } else {
            this.bodyTarget.appendChild(anchor);
        }

        const block = anchor.parentElement;

        // A line is a <div> since #807, a paragraph a <p>; either is the
        // block the caret is in. A <div> that is the quote or the signature
        // is not a line of the writer's and is never replaced.
        const line = 'P' === block?.tagName
            || ('DIV' === block?.tagName && false === block.matches('[data-quoted], [data-quote-wrapped], [data-quote-sealed], [data-pl-signature]'));

        if (block !== this.bodyTarget && block?.parentElement === this.bodyTarget && true === line) {
            anchor.remove();

            if ('' === block.textContent.trim() && null === block.querySelector('img')) {
                block.replaceWith(...nodes);
            } else {
                block.after(...nodes);
            }
        } else {
            anchor.replaceWith(...nodes);
        }

        // The caret after what was inserted, where the next sentence goes —
        // but never after the signature, which is the bug claimWritingSpace()
        // documents.
        const last = nodes.findLast((node) => false === (node instanceof Element && node.hasAttribute('data-pl-signature')))
            ?? nodes[nodes.length - 1];
        const range = document.createRange();

        range.selectNodeContents(last);
        range.collapse(false);

        const selection = window.getSelection();
        selection.removeAllRanges();
        selection.addRange(range);

        this._afterBodyEdit();
    }

    /** The plain half: text at the textarea's caret. */
    _insertPlainText(text) {
        const textarea = this.plainBodyTarget;
        const start = textarea.selectionStart ?? textarea.value.length;
        const end = textarea.selectionEnd ?? start;

        textarea.setRangeText(text, start, end, 'end');
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        textarea.focus();
    }

    /**
     * What the first To recipient's chip says, or '' with nobody in To.
     *
     * The first, and only To: a template speaks to one person, and with three
     * recipients "Hi Dana," is at least true of the one the sender thought of
     * first. Whoever disagrees edits the text — once inserted it is only text.
     */
    _firstRecipientLabel() {
        if (false === this.hasToFieldTarget) {
            return '';
        }

        const wrapper = this.toFieldTarget.querySelector('.ts-wrapper');
        const select  = null === wrapper ? null : this._tomSelectFor(wrapper);
        const value   = select?.items?.[0];

        if (undefined !== value && null !== value) {
            return String(select.options?.[value]?.text ?? value);
        }

        // Tom Select not built yet — a draft reopened with its recipient
        // already selected. The server's markup has the same text.
        return this.toFieldTarget.querySelector('select option:checked')?.textContent?.trim() ?? '';
    }

    /**
     * Close every open template variable the current recipient can answer.
     *
     * Safe to call at any time and from anywhere: with no template in the
     * message, or no recipient, it finds nothing and changes nothing. Markers
     * are also made non-editable here rather than by the server, because the
     * attribute is the editor's business and the sanitiser drops it from the
     * stored draft — so a reopened draft gets it back on the first pass.
     */
    _fillTemplateVariables() {
        const values = recipientValues(this._firstRecipientLabel());

        if (this.hasSubjectTarget) {
            const filled = fillTokens(this.subjectTarget.value, values);

            if (filled !== this.subjectTarget.value) {
                this.subjectTarget.value = filled;
                this.subjectTarget.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }

        if (true === this._isPlainText()) {
            const filled = fillTokens(this.plainBodyTarget.value, values);

            if (filled !== this.plainBodyTarget.value) {
                this.plainBodyTarget.value = filled;
                this.plainBodyTarget.dispatchEvent(new Event('input', { bubbles: true }));
            }

            return;
        }

        if (false === this.hasBodyTarget) {
            return;
        }

        this.bodyTarget.querySelectorAll('[data-pl-var]').forEach((marker) => {
            marker.contentEditable = 'false';
        });

        if (true === fillMarkers(this.bodyTarget, values)) {
            this._afterBodyEdit();
        }
    }

    /** Is a template variable still waiting for a recipient? */
    _hasOpenTemplateVariables() {
        if (this.hasSubjectTarget && true === hasOpenTokens(this.subjectTarget.value)) {
            return true;
        }

        if (true === this._isPlainText()) {
            return hasOpenTokens(this.plainBodyTarget.value);
        }

        return this.hasBodyTarget && null !== this.bodyTarget.querySelector('[data-pl-var]');
    }

    // ── Plain text mode ───────────────────────────────────────────────

    _isPlainText() {
        return this.hasPlainBodyTarget && false === this.plainBodyTarget.disabled;
    }

    /**
     * Switch the body between the rich editor and a plain textarea.
     *
     * WHAT HAPPENS TO FORMATTING. Going to plain text flattens the HTML, and
     * that is not reversible by re-parsing text — so it is warned about first
     * (a confirm the user can decline) and it is undone by REMEMBERING: the
     * HTML is kept, untouched, in the hidden bodyHtml input and in the editor
     * that is merely hidden, so switching back restores exactly what was there.
     * The cost of that choice is that the round trip is only free until the
     * draft is saved in plain mode — the save stores an empty bodyHtml, and
     * reopening the draft later genuinely has no HTML left to come back to.
     * Which is honest: at that point the message really is a plain-text
     * message, and pretending otherwise would be the lie.
     *
     * The mode itself is not stored anywhere. A message with text and no HTML
     * IS a plain-text message — that is the same pair MessageSendService reads
     * — so the window re-derives the mode on render and needs no column.
     */
    togglePlainText() {
        if (false === this.hasPlainBodyTarget || false === this.hasBodyTarget) {
            return;
        }

        const plain = false === this._isPlainText();

        // Going plain, with formatting that flattening would destroy: ask
        // first. The question is a popover over the editor rather than
        // `window.confirm()` — same rule, same reversibility, but a dialog the
        // app drew rather than one the browser did, which on a phone is a
        // system sheet dropped over a half-written message.
        if (true === plain && true === this._plainTextLosesFormatting()) {
            this._openPlainWarning();

            return;
        }

        this._setPlainText(plain);
    }

    /**
     * Is there formatting here that going plain would throw away?
     *
     * Unchanged from when this guarded the `confirm()`: an empty body, or one
     * that is already nothing but text, converts silently. Lifted out only so
     * that the question and the answer are no longer inside the function that
     * performs the switch.
     */
    _plainTextLosesFormatting() {
        const text = this._bodyAsText(this.bodyTarget);

        return this.bodyTarget.innerHTML.trim() !== text.replace(/\n/g, '')
            && text.trim().length > 0;
    }

    _openPlainWarning() {
        if (false === this.hasPlainWarningTarget) {
            // No popover in this window (the settings signature editor renders
            // the toolbar without one): fall back to switching, which is what
            // declining could only ever postpone.
            this._setPlainText(true);

            return;
        }

        this.plainWarningTarget.hidden = false;

        // Over ⋮, whose menu holds the Plain text switch that asked — not at
        // the far right of the toolbar. See place_above.js.
        this._unliftPlainWarning?.();
        this._unliftPlainWarning = liftAbove(this.plainWarningTarget, () =>
            visible(this.element.querySelector('[data-compose--action-overflow-target="more"] button'))
            ?? this.plainWarningTarget.parentElement);

        this._boundPlainWarningOutside ??= (event) => {
            if (false === this.plainWarningTarget.contains(event.target)) {
                this.cancelPlainText();
            }
        };
        this._boundPlainWarningEscape ??= (event) => {
            if ('Escape' === event.key) {
                event.stopPropagation();
                this.cancelPlainText();
            }
        };

        document.addEventListener('click', this._boundPlainWarningOutside, { capture: true });
        document.addEventListener('keydown', this._boundPlainWarningEscape);

        // Focus lands on Continue so the dialog is operable from the keyboard
        // at all; Escape and Cancel are both a decline, which is the safe
        // default this guard exists to protect.
        if (this.hasPlainWarningConfirmTarget) {
            this.plainWarningConfirmTarget.focus();
        }
    }

    _closePlainWarning() {
        if (false === this.hasPlainWarningTarget) {
            return;
        }

        this.plainWarningTarget.hidden = true;
        this._unliftPlainWarning?.();
        this._unliftPlainWarning = undefined;

        document.removeEventListener('click', this._boundPlainWarningOutside, { capture: true });
        document.removeEventListener('keydown', this._boundPlainWarningEscape);
    }

    /** "Continue" — the switch the warning was standing in front of. */
    confirmPlainText() {
        this._closePlainWarning();
        this._setPlainText(true);
    }

    /** "Cancel", Escape, or a click outside. The body is left exactly as it was. */
    cancelPlainText() {
        this._closePlainWarning();
    }

    _setPlainText(plain) {
        const textarea = this.plainBodyTarget;
        const editor   = this.bodyTarget;

        if (true === plain) {
            textarea.value = this._bodyAsText(editor);
        } else {
            // Coming back: the editor still holds the HTML it always did, so
            // there is nothing to restore unless the user typed into the
            // textarea in the meantime — in which case that text wins, because
            // it is the newer writing.
            if (textarea.value !== this._bodyAsText(editor)) {
                editor.innerHTML = this._textAsHtml(textarea.value);
            }
        }

        textarea.disabled = false === plain;
        textarea.hidden   = false === plain;
        textarea.classList.toggle('hidden', false === plain);
        editor.classList.toggle('hidden', true === plain);

        // The HTML body has to go on the wire empty for the send path to emit
        // text only — that branch is `if ($message->bodyHtml)` in
        // MessageSendService::buildEmail(). The editor keeps its content; only
        // what is submitted changes.
        const hidden = this.element.querySelector('[data-compose--compose-toolbar-target="hiddenInput"]');

        if (hidden) {
            hidden.disabled = true === plain;
        }

        // Formatting controls have nothing to act on in plain text — so going
        // plain folds the bar, and coming back UNFOLDS it. That second half is
        // what was missing: the switch wrote `display: none` on the way in and
        // nothing on the way out, leaving a window in rich mode with no
        // formatting bar and no obvious way to work out why. ("Aa" would have
        // brought it back, but only for someone who already knew that.)
        //
        // Restored to what it was rather than simply opened: whether the bar is
        // open in rich mode is the user's own choice, and a round trip through
        // plain text must not quietly overrule it. `?? true` covers the window
        // that went plain before anyone touched "Aa" — open is the default.
        if (true === plain) {
            this._formatBarWasOpen = this._isFormatBarOpen();
            this._setFormatBar(false);
        } else {
            this._setFormatBar(this._formatBarWasOpen ?? true);
        }

        if (this.hasFormatToggleTarget) {
            this.formatToggleTarget.classList.toggle('hidden', true === plain);
        }

        // Link, emoji, inline image and signature all write into the rich
        // editor, which in plain text is hidden — they were live buttons that
        // silently did nothing. Greyed while plain, and back exactly as they
        // were on the way out. The encrypt button is NOT in this set: it is
        // permanently disabled for reasons of its own and re-enabling it here
        // would be the one lie a mail client must not tell.
        this._setRichAffordances(false === plain);

        if (this.hasPlainToggleTarget) {
            this.plainToggleTarget.setAttribute('aria-pressed', true === plain ? 'true' : 'false');
        }

        if (this.hasPlainCheckTarget) {
            this.plainCheckTarget.classList.toggle('invisible', false === plain);
        }

        (true === plain ? textarea : editor).focus();
        this._scheduleAutosave();
    }

    /**
     * Enable or grey the toolbar buttons that only the rich editor can serve.
     *
     * Marked in the template (`richOnly`) rather than found by selector, so
     * that adding a button to the icon row does not silently opt it in — or,
     * worse, opt the permanently-disabled encrypt button in with it.
     */
    _setRichAffordances(enabled) {
        if (false === this.hasRichOnlyTarget) {
            return;
        }

        this.richOnlyTargets.forEach((button) => {
            button.disabled = false === enabled;
            button.classList.toggle('opacity-40', false === enabled);
            button.classList.toggle('cursor-not-allowed', false === enabled);
        });
    }

    /** The editor's content as text, block boundaries becoming newlines. */
    _bodyAsText(editor) {
        // An open template variable is a span in the editor and cannot be one
        // in a textarea, so it crosses as its token — which is the shape
        // _fillTemplateVariables() looks for in text. As its label it would
        // become the words "First name" in the message with nothing left to
        // say they were a placeholder.
        const clone = markersAsTokens(editor);

        clone.querySelectorAll('br').forEach((br) => br.replaceWith('\n'));
        clone.querySelectorAll('p, div, li, tr').forEach((block) => block.append('\n'));

        return clone.textContent.replace(/\n{3,}/g, '\n\n').trim();
    }

    /** Text back into the editor, escaped — never as markup. */
    _textAsHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;

        return div.innerHTML.replace(/\n/g, '<br>');
    }

    _closeFromDropdown() {
        if (this.hasFromDropdownTarget) {
            this.fromDropdownTarget.classList.add('hidden');
        }
        if (this.hasFromChevronTarget) {
            this.fromChevronTarget.style.transform = '';
        }
    }

    // ── Close ─────────────────────────────────────────────────────────

    /**
     * Nothing written yet: no body text, no picture, no subject. The
     * signature the window opens with is not something written in it.
     */
    _isBlank() {
        let body = false;

        if (true === this.hasBodyTarget) {
            const written = this.bodyTarget.cloneNode(true);

            written.querySelectorAll('[data-pl-signature]').forEach((node) => node.remove());
            body = '' !== written.textContent.trim() || null !== written.querySelector('img');
        }

        const plain = true === this.hasPlainBodyTarget && '' !== this.plainBodyTarget.value.trim();
        const subject = true === this.hasSubjectTarget && '' !== this.subjectTarget.value.trim();

        return false === body && false === plain && false === subject;
    }

    async close(event = null) {
        document.body.style.overflow = '';

        const frame = this.element.closest('turbo-frame');
        const id    = this._messageId();

        // A reply or forward whose draft the server saved only to hold the
        // copies it made, closed with nothing done to it: deleted, so it
        // leaves no draft, as an untouched window without copies does
        // (#1216). Only from the close button — `event` is its click. The
        // other callers close a window whose draft is spoken for: the trash
        // button has already deleted it, and a send has turned it into mail.
        if (null !== event && null !== id && true === this._closesUntouched()) {
            await this.#deleteDraft(id);

            return;
        }

        // In-place draft: the frame IS the row, so put the row markup back
        // rather than leaving a hole in the conversation. Rendered server
        // side so the snippet reflects what was just saved.
        if (null !== id && true === await this._restoreDraftRow(frame, id)) {
            return;
        }

        // Reply box: a draft the autosave created has no row yet — add one,
        // otherwise it only turns up after a reload. Keyed on the thread
        // rather than on `inline`, because a reply below md is a dock window
        // that still belongs to the conversation behind it.
        if (null !== id && true === this.hasThreadValue) {
            this._insertDraftRow(id);
        }

        frame.innerHTML = '';
    }

    /**
     * Really delete the draft — the trash button used to just close the
     * window and leave it behind.
     */
    async discard() {
        // A deleted draft is gone from the server and from every device, and
        // the trash can sits one icon from the paperclip — so it asks. Also
        // before the first autosave: a line typed a second ago is not saved
        // yet, and would be lost just the same. Only a window with nothing in
        // it closes without a question.
        if (false === this._isBlank() || null !== this._messageId()) {
            if (false === await askConfirm(this._t('confirmDiscard', 'Delete this draft? This cannot be undone.'))) {
                return;
            }
        }

        const id = this._messageId();

        if (null === id) {
            this.close();

            return;
        }

        await this.#deleteDraft(id);
    }

    /**
     * Whether close() deletes the window's draft rather than keeping it: the
     * server saved it on opening (`openedSaved`), nothing has been done in the
     * window since, and nothing is written in it.
     */
    _closesUntouched() {
        return true === this._openedSavedUntouched && 0 === this._contentLength();
    }

    /**
     * Delete the draft everywhere and take the window and its row away — the
     * trash button's work once it has asked, and close()'s for a draft nobody
     * touched.
     */
    async #deleteDraft(id) {
        clearTimeout(this.#autosaveTimer);

        const frame  = this.element.closest('turbo-frame');
        const params = new URLSearchParams({ frame: frame?.id ?? 'compose_dock' });

        if (this.hasThreadValue) {
            params.set('thread', String(this.threadValue));
        }

        // Which list is behind the window. The Drafts view shows a row per
        // draft, so a conversation that loses its last one has to lose its row
        // there — and only there.
        //
        // Read off the list FRAME rather than off the #message-list pane it
        // sits in: the pane is outside the frame, so after a frame navigation
        // its copy of the scope names the folder that was open before the
        // click. See _layout/_mailbox.html.twig.
        const scope = document.getElementById('inbox-list-frame')?.dataset.syncScope;

        if (undefined !== scope) {
            params.set('scope', scope);
        }

        let response;

        try {
            response = await fetch(`/compose/discard/${id}?${params}`, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() },
            });
        } catch {
            requestFailed(null);

            return;
        }

        // Deleted already, from another browser or a phone (#1116): what the
        // trash button was asked for is done, so the window goes too.
        if (404 === response.status) {
            this._removeWindow(id);

            return;
        }

        // The draft is still there and the window stays open on it; the next
        // keystroke arms the autosave again. The toast says why the trash
        // button did nothing.
        if (requestFailed(response)) {
            return;
        }

        Turbo.renderStreamMessage(await response.text());
    }

    // ── Deleted elsewhere ─────────────────────────────────────────────

    /**
     * The user's mail changed, here or on another device: ask, once the burst
     * is over, whether this window's draft is still there (#1116). A sync
     * announces many changes in a row, and a window with no saved draft, or
     * whose message is being sent, has nothing to ask.
     */
    _checkDraftSoon() {
        clearTimeout(this.#draftCheckTimer);

        this.#draftCheckTimer = setTimeout(() => this._checkDraft(), 500);
    }

    async _checkDraft() {
        const id = this._messageId();

        if (null === id || true === this._sending || true === this._submitting) {
            return;
        }

        let exists = true;
        let sent   = false;

        try {
            const response = await fetch(`/compose/draft-exists/${id}`, {
                headers: { 'X-Requested-With': 'fetch' },
            });

            // Anything but an answer is not one: the window stays.
            if (true === response.ok) {
                const answer = await response.json();

                exists = false !== answer.exists;
                sent   = true === answer.sent;
            }
        } catch {
            return;
        }

        // The window may have closed, or been sent, while the question was out.
        if (true === exists || false === this.element.isConnected || true === this._sending
            || true === this._submitting || id !== this._messageId()) {
            return;
        }

        this._draftIsGone(sent);
    }

    /** Whether a message this window had open has been sent; false when it cannot tell. */
    async _wasSent(id) {
        try {
            const response = await fetch(`/compose/draft-exists/${id}`, {
                headers: { 'X-Requested-With': 'fetch' },
            });

            return true === response.ok && true === (await response.json()).sent;
        } catch {
            return false;
        }
    }

    /**
     * The draft behind this window has been deleted somewhere else, or sent.
     * The window goes with it, unless there is writing in it the server never
     * had: that exists nowhere but on this screen, so it is kept and saved as
     * a new draft.
     */
    _draftIsGone(sent = false) {
        const id = this._messageId();

        if (false === this._hasUnsavedWriting()) {
            showToast(true === sent
                ? this._t('sentElsewhere', 'This message has been sent.')
                : this._t('deletedElsewhere', 'This draft was deleted somewhere else.'));
            // A sent message keeps its place in the conversation.
            this._removeWindow(true === sent ? null : id);

            return;
        }

        // Back to the routes a window without a saved draft has.
        const forget = (url) => url.replace(new RegExp(`/${id}(?=\\?|$)`), '');

        this.draftUrlValue = forget(this.draftUrlValue);
        this.sendUrlValue  = forget(this.sendUrlValue);

        if (true === this.hasScheduleUrlValue) {
            this.scheduleUrlValue = forget(this.scheduleUrlValue);

            for (const button of this.element.querySelectorAll('[data-compose-send-pill] button[formaction]')) {
                button.setAttribute('formaction', this.scheduleUrlValue);
            }
        }

        const form = this.element.querySelector('form');

        if (null !== form) {
            form.action = this.sendUrlValue;
        }

        // The files were the deleted draft's and went with it.
        if (true === this.hasAttachmentsTarget) {
            this.attachmentsTarget.innerHTML = '';
        }

        showToast(true === sent
            ? this._t('sentElsewhereKept', 'This message had already been sent. What you wrote is saved as a new draft.')
            : this._t('deletedElsewhereKept', 'This draft was deleted somewhere else. Your text is saved as a new draft.'));
        this._scheduleAutosave();
    }

    /** Take the window away, and the row its draft had in the conversation; null leaves the row. */
    _removeWindow(id) {
        clearTimeout(this.#autosaveTimer);
        this._unsaved = false;

        const frame = this.element.closest('turbo-frame');

        if (null !== id) {
            document.getElementById(`thread_message_${id}`)?.remove();
        }

        if (null !== frame) {
            frame.innerHTML = '';
        }
    }

    _rowUrl(id) {
        const params = this.hasThreadValue ? `?thread=${this.threadValue}` : '';

        return `/compose/draft-row/${id}${params}`;
    }

    async _fetchRow(id) {
        // Null on a network failure too: every caller already has a fallback
        // for "no row", and a rejection here would stop close() closing.
        try {
            const response = await fetch(this._rowUrl(id), {
                headers: { 'X-Requested-With': 'fetch' },
            });

            return true === response.ok ? await response.text() : null;
        } catch {
            return null;
        }
    }

    /**
     * Add the row for a freshly created draft to the open conversation, at
     * its newest end: the foot, or the top where the reader draws it newest
     * first (#976, `data-newest-first` on the list).
     */
    async _insertDraftRow(id) {
        const list = this.hasThreadValue
            ? document.getElementById(`thread_messages_${this.threadValue}`)
            : null;

        if (null === list || null !== document.getElementById(`thread_message_${id}`)) {
            return;
        }

        const html = await this._fetchRow(id);

        if (null !== html) {
            list.insertAdjacentHTML(undefined === list.dataset.newestFirst ? 'beforeend' : 'afterbegin', html);
        }
    }

    /**
     * Move the inline draft into the floating dock. The draft has to be saved
     * first so the dock can load it by id — saveDraft() rewrites sendUrlValue
     * to /compose/send/{id}, which is where the id comes from.
     *
     * `allowEmpty`, because a reply popped out before anything is written in
     * it still needs that row. It used to get one only because its "Re: …"
     * subject counted as writing; once it no longer did (#1216), popping out
     * an untouched reply saved nothing and the dock never opened.
     */
    async popOut() {
        await this.saveDraft(null, { force: true, allowEmpty: true });

        const id = this.sendUrlValue.match(/\/send\/(\d+)/)?.[1];
        const dock = document.querySelector('turbo-frame#compose_dock');

        if (undefined === id || null === dock) {
            return;
        }

        // With the thread, as a reply opened below md carries it: the window
        // is still answering this conversation, and without it the send had
        // nowhere to put the sent message — compose/_sent.stream.html.twig
        // only touches the conversation the window says it belongs to, so a
        // reply sent from the popped-out window never appeared in the thread.
        dock.src = `/compose/edit/${id}${this.hasThreadValue ? `?thread=${this.threadValue}` : ''}`;

        // Put the row back rather than emptying the frame. Popping out moves
        // where the draft is edited; it does not remove the draft from the
        // conversation, and the row is how the conversation shows it.
        //
        // Emptying was invisible until the window was closed: close() restores
        // the row only when its own frame is still compose_draft_*, and by then
        // the editor lives in the dock. So the draft survived, its row did not,
        // and the thread only told the truth again after a reload.
        const frame = this.element.closest('turbo-frame');

        if (false === await this._restoreDraftRow(frame, id)) {
            frame.innerHTML = '';
        }
    }

    /**
     * Swap an in-place editor back for the draft's row.
     *
     * Server-rendered so the snippet reflects what was just saved. Answers
     * false when this is not an in-place editor, or the row or the fetch is not
     * there — the caller then decides what to leave behind.
     */
    async _restoreDraftRow(frame, id) {
        if (false === frame?.id.startsWith('compose_draft_')) {
            return false;
        }

        const row  = frame.closest('[id^="thread_message_"]');
        const html = await this._fetchRow(id);

        if (null === row || null === html) {
            return false;
        }

        row.outerHTML = html;

        return true;
    }

    // ── Save draft ────────────────────────────────────────────────────

    _scheduleAutosave() {
        clearTimeout(this.#autosaveTimer);
        this._refreshImageSize();

        // Set BEFORE the threshold check, on purpose. Writing that is too short
        // to autosave is exactly the writing that would otherwise vanish
        // without trace, so it is the case the unload guard most needs to know
        // about.
        this._unsaved = this._contentLength() > 0;

        if (false === this._worthSaving()) {
            this._reportPending();

            return;
        }

        if (this.hasSaveStatusTarget && this.saveStatusTarget.textContent.includes('to save')) {
            this.saveStatusTarget.textContent = '';
        }

        this.#autosaveTimer = setTimeout(
            () => this.saveDraft(),
            this.autosaveDelayValue,
        );
    }

    /**
     * `force` covers the deliberate saves — the close button (which passes its
     * click event) and pop-out — so only the debounced autosave is gated on
     * the body having real content. `allowEmpty` additionally lets an empty
     * draft be created: attaching a file needs a row to hang it off.
     */
    async saveDraft(event = null, { force = false, allowEmpty = false } = {}) {
        event?.preventDefault();

        // Not while a send is out. What is on screen during the cancel window
        // is a copy of a message that has already left, and the header is
        // still live — so "save and close" is reachable, and without this it
        // would write the sent message back over itself as a draft. The body
        // is `inert` for the same reason; this is the half of it that a click
        // on the chrome can still reach.
        if (true === this._sending) {
            return;
        }

        const form = this.element.querySelector('form');
        if (!form) { return; }

        if (false === force && null === event && false === this._worthSaving()) {
            return;
        }

        // Nothing written and nothing saved yet: closing an untouched reply
        // box must not leave an empty draft behind.
        //
        // "Nothing written" means the subject as well as the body — this gate
        // asked about the body alone, so a draft whose only content was a
        // subject was refused here even once the threshold above had let it
        // through, and the save never happened. See _contentLength().
        if (false === allowEmpty && 0 === this._contentLength() && null === this._messageId()) {
            return;
        }

        // The same window when the server saved it on opening: close() deletes
        // that draft, and the close button calls this first — a save sent now
        // would race the delete, and could arrive after it.
        if (false === allowEmpty && true === this._closesUntouched()) {
            return;
        }

        const status = this.hasSaveStatusTarget ? this.saveStatusTarget : null;
        const body   = new FormData(form);

        // A draft that is to be encrypted is sealed here, in the browser,
        // before it is saved, and the body fields go empty — see
        // compose--encryption. False means it cannot be sealed right now (the
        // keyring is shut, the sealed draft has not been opened yet), and then
        // nothing is saved: an unsealed save is the one thing that must not
        // happen to it.
        if (false === await this._encryption()?.prepareDraft(body)) {
            return;
        }

        this._setStatus(this._t('saving', 'Saving…'), 'text-ink-faint');

        // One save at a time, and the URL read only once the one before has
        // finished. A window's first save goes to the "create" route and
        // learns its id from the answer (_adoptSavedUrls()); a second save
        // that started before then went to the create route too, and made a
        // second draft. The close button does exactly that when it is pressed
        // just as an autosave is out, and two identical rows stayed in Drafts
        // (#1221). What is saved is still what was on screen at the call:
        // the body is read above, before the wait.
        const previous = this.#draftSave;
        let finished;
        this.#draftSave = new Promise((resolve) => { finished = resolve; });

        try {
            await previous;

            const url      = this.hasDraftUrlValue ? this.draftUrlValue : form.action;
            const response = await fetch(url, {
                method: 'POST',
                body,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            });

            if (true === response.ok) {
                // Outside the status-target check on purpose. Reading the new
                // URLs used to be conditional on there being somewhere to print
                // "Draft saved", which tied whether the window's routes were
                // correct to whether it had a status line — two unrelated
                // things. A window without one still needs to know its own id.
                const html = await response.text();
                const doc  = new DOMParser().parseFromString(html, 'text/html');

                // `response.ok` is not the question. A form the server REFUSED
                // — a stale CSRF token, a validation failure — comes back as a
                // re-rendered window carrying the errors, with HTTP 200, and
                // this used to read that as success and say "Draft saved" about
                // writing that had just been discarded. The marker is the
                // server saying it accepted the save; see _window.html.twig.
                if (null === doc.querySelector('[data-compose-saved]')) {
                    throw new Error('Draft refused');
                }

                this._adoptSavedUrls(doc);

                if (status) {
                    this._setStatus(this._t('saved', 'Draft saved'), 'text-success');
                }

                // What is on screen is now what is on the server, so leaving
                // costs nothing and must not be interrupted.
                this._unsaved = false;
            } else if (404 === response.status && null !== this._messageId()) {
                // Deleted elsewhere, or sent underneath the window, and this
                // save is how the window found out: it asks which (#1393).
                this._draftIsGone(await this._wasSent(this._messageId()));
            } else {
                throw new Error('Server error');
            }
        } catch (_) {
            this._setStatus(this._t('saveFailed', 'Could not save the draft'), 'text-danger');
        } finally {
            finished();
        }
    }

    /**
     * Take the id-bearing URLs out of an autosave response.
     *
     * A window opens with no message id, so every route it knows is the
     * "create" one. The first autosave mints the id and answers with a window
     * that knows all the id-bearing routes; this is where the open window
     * catches up with it.
     *
     * The schedule URL is the one that was missing, and its absence was a
     * permanent duplicate draft rather than a broken button. The send pill's
     * items are submit buttons carrying `formaction`, rendered once when the
     * window opened, so they went on pointing at `/compose/schedule` with no
     * id. ComposeController::schedule() takes a null message there and does
     * exactly what it is told — builds a NEW one. The result was two identical
     * rows in Drafts from one composition, one of them scheduled and one of
     * them stranded, and the stranded one never went away because nothing
     * afterwards knew it was a twin.
     *
     * Belt and braces on the form action too: `formaction` on a submit button
     * beats `action` on the form, so both have to be right.
     */
    _adoptSavedUrls(doc) {
        const fresh = doc.querySelector('[data-compose--compose-draft-url-value]');

        if (!fresh) { return; }

        this.draftUrlValue = fresh.getAttribute('data-compose--compose-draft-url-value');
        this.sendUrlValue  = fresh.getAttribute('data-compose--compose-send-url-value');

        const scheduleUrl = fresh.getAttribute('data-compose--compose-schedule-url-value');

        if (scheduleUrl) {
            this.scheduleUrlValue = scheduleUrl;

            // Every schedule submit button in this window: the presets, and the
            // custom picker's confirm. There are two send pills (the header one
            // below md and the action-bar one above it) and both are live.
            for (const button of this.element.querySelectorAll(
                '[data-compose-send-pill] button[formaction]',
            )) {
                button.setAttribute('formaction', scheduleUrl);
            }
        }

        const form = this.element.querySelector('form');

        if (form) {
            form.action = this.sendUrlValue;
        }
    }

    /** Writing on screen that the server has not been told about yet. */
    _hasUnsavedWriting() {
        return true === this._unsaved && this._contentLength() > 0;
    }

    /** The status line next to the window controls. */
    _setStatus(text, className) {
        if (false === this.hasSaveStatusTarget) {
            return;
        }

        const status = this.saveStatusTarget;

        status.textContent = text;
        status.classList.remove('text-ink-faint', 'text-danger', 'text-success');

        // classList.add('') throws, and _buildAndSubmit clears the line this
        // way right before it shows why the message could not be built.
        if ('' !== className) {
            status.classList.add(className);
        }
    }

    /**
     * Typed body length, ignoring the quoted original — replying to a mail
     * always starts with a screenful of quote that isn't the user's writing.
     */
    _worthSaving() {
        if (false === this.hasBodyTarget) {
            return true;
        }

        return this._contentLength() >= this.minCharsValue;
    }

    /**
     * Everything the user has written that a draft would keep — the subject as
     * well as the body.
     *
     * The threshold used to look at the body alone, so a subject typed on its
     * own was never worth saving no matter how long it got. A tester typed
     * "TEST-RELOAD halbfertig" into Subject, waited past the autosave delay,
     * reloaded, and it was gone: not in the composer, not in Drafts, and no
     * warning on the way out.
     *
     * Counting the subject does not weaken what the threshold is FOR. Its job
     * is to stop a composer that was merely opened from littering the Drafts
     * list — so the subject counts only once it differs from the one the
     * window opened with. A reply opens as "Re: …" and a forward as
     * "Fwd: …", and when any subject counted, the close gate in saveDraft()
     * never held for them: Reply, then the X, left a "Re: …" draft in Drafts
     * with nothing written in it (#1216).
     */
    _contentLength() {
        const subject = this.hasSubjectTarget ? this.subjectTarget.value.trim() : '';
        const written = subject === this._openedSubject ? 0 : subject.length;

        return written + this._typedLength();
    }

    /**
     * Words that say a file comes with the message, in the languages plMail
     * speaks. Matched against what the user wrote, not against the interface
     * language: a German interface writing to a French client still writes
     * "ci-joint". Whole words only, so "attachement" or "Anhänger" do not
     * count — except the Chinese ones, which have no spaces around them to be
     * whole words by. A quote is never read: a reply to a mail that had an
     * attachment would otherwise ask every time.
     */
    static ATTACHMENT_WORDS = /(?<![\p{L}\p{N}])(?:attached|attaching|attachments?|enclosed|ci-jointe?s?|pi[eè]ces? jointes?|en pj|pj|anbei|anhang|angeh[aä]ngt|im anhang)(?![\p{L}\p{N}])|附件|附上/iu;

    /**
     * Does what the user wrote promise a file the window does not carry?
     *
     * Asked only at Send, alongside the empty subject and body, and with the
     * same "Send it anyway?" way out: a false alarm costs one click, a missed
     * attachment costs a second mail saying "sorry, here it is". Inline images
     * do not count as attachments — they are in the body, and "see the
     * attached file" is not about them.
     */
    _mentionsMissingAttachment() {
        const attached = true === this.hasAttachmentsTarget
            ? this.attachmentsTarget.querySelectorAll('[data-compose-part]').length
            : 0;

        if (attached > 0) {
            return false;
        }

        const subject = this.hasSubjectTarget ? this.subjectTarget.value : '';

        return this.constructor.ATTACHMENT_WORDS.test(`${subject}\n${this._typedText()}`);
    }

    /** Characters the user has actually written, quote excluded. */
    _typedLength() {
        return this._typedText().length;
    }

    /**
     * What the user has actually written, quote excluded — the text both the
     * emptiness check and the forgotten-attachment check read, so the two
     * cannot disagree about what "the message" is.
     */
    _typedText() {
        // Plain-text mode: the textarea IS the body, and none of the markup
        // this method strips below can exist in it.
        if (true === this._isPlainText()) {
            return this.plainBodyTarget.value.trim();
        }

        if (false === this.hasBodyTarget) {
            return '';
        }

        const clone = this.bodyTarget.cloneNode(true);

        // The last two selectors cover drafts written before buildQuotedHtml
        // marked the quote with data-quoted. A blockquote in the signature is
        // the signature's, and goes with it below only while it is untouched.
        clone.querySelectorAll(
            `[data-quote-wrapped], [data-quoted], ${HISTORY_QUOTE}:not([data-pl-signature] blockquote), div[style*="border-top"], div[style*="font-size:0.85em"]`,
        ).forEach((node) => node.remove());

        // The signature is dropped for the same reason the quote is: it is not
        // the user's writing. A new window opens with it already in the body,
        // and counting it would put every fresh draft over minChars — so
        // opening the composer and closing it again would leave an autosaved
        // draft containing nothing but a sign-off.
        //
        // ONLY WHILE IT IS UNTOUCHED, though, and that qualifier is the fix.
        // Text typed into the signature block still counts, because it is still
        // text the user wrote. Dropping the block unconditionally is what made
        // Send insist "this message has no text" about a message the user could
        // read on screen — the caret had landed in the signature (see
        // claimWritingSpace) and every word they typed was being subtracted
        // again before the count.
        clone.querySelectorAll('[data-pl-signature]').forEach((node) => {
            if (node.textContent.trim() === this._pristineSignatureText()) {
                node.remove();
            }
        });

        return clone.textContent.trim();
    }

    /**
     * The current identity's signature as plain text — what an UNEDITED
     * signature block in the body reads as.
     *
     * Text rather than HTML because the comparison has to survive the round
     * trip through contenteditable, which normalises markup freely (attribute
     * order, `<br>` versus `<br/>`, whitespace between blocks) without anyone
     * having typed a thing. The words are what "untouched" means here.
     */
    _pristineSignatureText() {
        const html = this._currentSignature();

        if ('' === html) {
            return '';
        }

        const probe = document.createElement('div');
        probe.innerHTML = html;

        return probe.textContent.trim();
    }

    /**
     * Below the threshold the status line counts down instead of going quiet,
     * so it is obvious the draft is not being kept yet.
     */
    _reportPending() {
        if (false === this.hasSaveStatusTarget) {
            return;
        }

        const missing = this.minCharsValue - this._contentLength();
        const status  = this.saveStatusTarget;

        status.classList.remove('text-danger', 'text-success');
        status.classList.add('text-ink-faint');
        status.textContent = missing <= 0
            ? ''
            : this._pendingText(missing);
    }

    /**
     * The countdown line, in the right plural form.
     *
     * Two keys rather than one plural string: the catalogue's pluralisation is
     * Symfony's, evaluated server-side, and there is no count to evaluate it
     * against until the user is typing.
     */
    _pendingText(missing) {
        return 1 === missing
            ? this._t('pendingOne', 'one more character to save')
            : this._t('pendingMany', '%d more characters to save').replace('%d', String(missing));
    }

    /** A translated string, falling back to English if the value is absent. */
    _t(key, fallback) {
        return this.i18nValue?.[key] ?? fallback;
    }

    /** Show a refusal next to the address rows. */
    _reportError(text) {
        if (false === this.hasErrorsTarget) {
            this._setStatus(text, 'text-danger');

            return;
        }

        this.errorsTarget.classList.remove('hidden');
        this.errorsTarget.querySelector('p').textContent = text;
        this._errorsId();
        this._markInvalid(true);
    }

    _clearError() {
        if (true === this.hasErrorsTarget) {
            this.errorsTarget.classList.add('hidden');
            this.errorsTarget.querySelector('p').textContent = '';
        }

        this._markInvalid(false);
    }

    /** Move the caret into the body — where Enter on a header row leads. */
    _focusBody() {
        if (true === this.hasBodyTarget) {
            this.bodyTarget.focus();
        }
    }

    /**
     * The committed recipients across To, Cc and Bcc.
     *
     * Counted per address row rather than by sweeping the window for
     * `.ts-control .item`: the typeface and size pickers are Tom Selects too
     * now, and each renders its *selected option* as an `.item`. Swept, an
     * empty To read as two recipients and the send guard waved it through.
     */
    _recipientCount() {
        return this._addressRows()
            .reduce((total, row) => total + row.querySelectorAll('.ts-control .item').length, 0);
    }

    /**
     * Does this window arrive with a recipient already on it?
     *
     * Read off the <select> rather than off the chips, and that is timing
     * rather than taste: this is asked from connect(), and the chips are
     * Tom Select's — they do not exist until the autocomplete bundle has built
     * the widget, which connect() can beat. The selected options are in the
     * server's markup from the first byte.
     */
    _alreadyAddressed() {
        if (false === this.hasToFieldTarget) {
            return false;
        }

        return null !== this.toFieldTarget.querySelector('select option:checked');
    }

    /**
     * Ask the form to submit, going through every guard in _handleSubmit.
     *
     * With no submitter the server does what the pill does (#1012); with the
     * chevron's other entry (Send & archive, or Send) it does that.
     */
    _requestSend(submitter = null) {
        this.element.querySelector('form')?.requestSubmit(submitter ?? undefined);
    }

    /** The chevron's other way to send, or null where a send archives nothing. */
    _otherSendButton() {
        return this.element.querySelector('[data-compose-send-other]');
    }

    /**
     * The last gate before a message leaves.
     *
     * Everything here is a question the user would rather be asked than have
     * answered for them — and the first one is not a question at all, because
     * a send with no recipient cannot be what anyone meant. The server refuses
     * the same three things (ComposeType's `send` group, and
     * ComposeController::send); this is only the half that can still be
     * friendly about it.
     */
    _guardSend(submitter) {
        // What is half-typed in an address field is an address the user
        // believes they have entered. Committing it here is what stops Send
        // from reporting "no recipient" about a field with an address visibly
        // in it — and, when the address is malformed, what makes the refusal
        // say so instead of blaming the count.
        if (false === this._commitPendingAddresses()) {
            return false;
        }

        if (0 === this._recipientCount()) {
            this._reportError(this._t('recipientRequired', 'Add at least one recipient before sending.'));

            return false;
        }

        // Too large for its From: not a question with "send anyway" on it,
        // because the server would refuse it anyway. The size line beside
        // the attachments already says so in red; it is brought into view
        // rather than said a second time. The server refuses the same if this
        // is skipped (SendSizeCheck).
        const size = this._sendSizeState();

        if (null !== size && true === size.over) {
            this.syncSendSize();
            this.sendSizeTarget.scrollIntoView({ block: 'nearest' });

            return false;
        }

        this._clearError();

        // Answered already, on the panel below. One question, one answer.
        if (true === this._sendConfirmed) {
            this._sendConfirmed = false;

            return true;
        }

        const missing = [];

        if ('' === (this.hasSubjectTarget ? this.subjectTarget.value.trim() : 'x')) {
            missing.push(this._t('confirmNoSubject', 'This message has no subject.'));
        }

        // On a forward the quoted original IS the message - asking "send an
        // empty mail?" about it told the user their content did not count.
        if (0 === this._typedLength() && false === this._forwardCarryingQuote()) {
            missing.push(this._t('confirmNoBody', 'This message has no text.'));
        }

        // One last chance to fill them — a recipient committed by
        // _commitPendingAddresses() a moment ago is one the item_add hook has
        // already seen, but a draft reopened with its recipient in place has
        // had no event at all.
        this._fillTemplateVariables();

        if (true === this._hasOpenTemplateVariables()) {
            missing.push(this._t('confirmOpenVariables', 'A template placeholder has not been filled in.'));
        }

        if (true === this._mentionsMissingAttachment()) {
            missing.push(this._t('confirmNoAttachment', 'The message mentions an attachment, but nothing is attached.'));
        }

        if (0 === missing.length) {
            return true;
        }

        this._openSendWarning(missing, submitter);

        return false;
    }

    /**
     * Turn anything typed-but-uncommitted in To/Cc/Bcc into a chip.
     *
     * @returns {boolean} false when something typed is not an address, having
     *                    said so — and having LEFT IT IN THE FIELD. Tom Select
     *                    drops an uncommittable string on blur, so pressing Send
     *                    with a malformed address in the box used to throw the
     *                    text away and then complain there were no recipients:
     *                    two wrongs, and the user could no longer see what they
     *                    had typed to fix it.
     */
    _commitPendingAddresses() {
        for (const row of this._addressFieldRows()) {
            const input  = row.querySelector('.ts-control input');
            const select = this._tomSelectFor(row.querySelector('.ts-wrapper'));

            // The box first, then what was last typed into it — see the `type`
            // handler in _tameAddressField for why the box is usually empty by
            // the time we get here.
            const typed = (input?.value.trim() || select?.plmailTyped?.trim()) ?? '';

            if ('' === typed) {
                continue;
            }

            if (false === this.constructor.ADDRESS.test(typed)) {
                this._reportError(
                    this._t('invalidAddress', '"%s" is not a valid email address').replace('%s', typed),
                );

                // Put it back where the user left it. A refusal that also
                // deletes the thing being refused leaves nothing to correct.
                select?.setTextboxValue(typed);
                input?.focus();

                return false;
            }

            if (null !== select) {
                select.createItem(typed, false);
                select.setTextboxValue('');
                select.plmailTyped = '';
            }
        }

        return true;
    }

    /** The in-app replacement for the two `window.confirm()` calls. */
    _openSendWarning(reasons, submitter) {
        if (false === this.hasSendWarningTarget) {
            return;
        }

        // Held so the retry submits through the SAME button. The schedule
        // buttons carry `formaction`, and re-submitting without the submitter
        // would quietly turn "send on Monday" into "send now".
        this._pendingSubmitter = submitter ?? null;

        this.sendWarningBodyTarget.textContent =
            `${reasons.join(' ')} ${this._t('confirmSendAnyway', 'Send it anyway?')}`;
        this.sendWarningTarget.hidden = false;

        // Over the Send button that was pressed — the one laid out; the window
        // renders a second pill for the other layout. See place_above.js.
        this._unliftSendWarning?.();
        this._unliftSendWarning = liftAbove(this.sendWarningTarget, () =>
            this.sendBtnTargets.map((button) => visible(button)).find((button) => null !== button)
            ?? this.sendWarningTarget.parentElement);

        this._boundSendWarningEscape ??= (event) => {
            if ('Escape' === event.key) {
                event.stopPropagation();
                this.cancelSendAnyway();
            }
        };

        document.addEventListener('keydown', this._boundSendWarningEscape);

        if (this.hasSendWarningConfirmTarget) {
            this.sendWarningConfirmTarget.focus();
        }
    }

    _closeSendWarning() {
        if (true === this.hasSendWarningTarget) {
            this.sendWarningTarget.hidden = true;
        }

        this._unliftSendWarning?.();
        this._unliftSendWarning = undefined;

        document.removeEventListener('keydown', this._boundSendWarningEscape);
    }

    /** "Send anyway" — go back through the same submit, past the question. */
    confirmSendAnyway() {
        const submitter = this._pendingSubmitter;

        this._closeSendWarning();
        this._sendConfirmed  = true;
        this._pendingSubmitter = null;

        const form = this.element.querySelector('form');

        if (null !== form) {
            form.requestSubmit(submitter ?? undefined);
        }
    }

    /** "Cancel" or Escape. Nothing is sent and nothing is lost. */
    cancelSendAnyway() {
        this._closeSendWarning();
        this._sendConfirmed  = false;
        this._pendingSubmitter = null;
    }

    /**
     * A send has left the window. Everything from here to `_settleSend()` is
     * one state, and the pill is the only thing that shows it.
     *
     * The old shape closed the window the moment the server answered and put
     * the way back somewhere else — a toast in the dock, a countdown bar in
     * the thread — which is how the app came to have two cancel surfaces that
     * disagreed, plus a hidden button beside the pill that made a third. The
     * window now stays exactly where it is, with the pill reading "Sending…
     * click to cancel", until one of two things happens: the user clicks it,
     * or the cancel window runs out and `_settleSend()` asks the server to
     * tidy up. See _send_pill.html.twig for why that costs no layout shift.
     */
    _handleSubmit(event) {
        if (true === this._submitting || true === this._building) {
            event.preventDefault();
            return;
        }

        // The second pass of a send whose message the browser has just built:
        // every guard below was already answered on the first.
        const built = true === this._builtResubmit;
        this._builtResubmit = false;

        if (false === built && false === this._guardSend(event.submitter)) {
            event.preventDefault();

            return;
        }

        // Encrypted, signed, or from a draft the server cannot read: the
        // message is built here before the form goes. Asynchronous, so this
        // submit is stopped and a second one is sent once it is ready.
        if (false === built && true === this._encryption()?.mustBuild()) {
            event.preventDefault();
            this._buildAndSubmit(event.submitter);

            return;
        }

        clearTimeout(this.#autosaveTimer);
        this._submitting = true;

        // The form is on its way to the server with everything in it. Whatever
        // happens next, nothing is being abandoned.
        this._unsaved = false;

        // A scheduled send comes through this same handler — the menu's items
        // are real submit buttons with a `formaction` — and it has no cancel
        // window to offer: the hold itself is the affordance, called off from
        // the menu or the row for as long as it lasts. So it gets the sending
        // face without the invitation to click it.
        const scheduling = true === event.submitter?.hasAttribute('formaction');

        // Nor does an optimistic send (#302). Its cancel is the toast's Undo,
        // which is on screen the moment the server answers; until then the
        // pill is only busy. As a cancel it was a trap: a double click, or a
        // second press from somebody who thought the first did nothing, called
        // off the mail they had just sent.
        this._beginSending(false === scheduling && true === this.holdSendValue);
    }

    async _buildAndSubmit(submitter) {
        const encryption = this._encryption();

        clearTimeout(this.#autosaveTimer);
        this._building = true;
        this._setStatus(this._t('sealing', 'Encrypting…'), 'text-ink-faint');

        try {
            await encryption.build();
        } catch (error) {
            this._building = false;
            this._setStatus('', '');
            encryption.report(error);

            // Called off above for a send that did not go. What was typed just
            // before it is still only in the window.
            if (true === this._unsaved) {
                this._scheduleAutosave();
            }

            return;
        }

        this._building = false;
        this._builtResubmit = true;
        this.element.querySelector('form')?.requestSubmit(submitter ?? undefined);
    }

    /** The window's encryption controller, when this window has one. */
    _encryption() {
        return this.application.getControllerForElementAndIdentifier(this.element, 'compose--encryption');
    }

    /**
     * Put the pill into its sending face and start the dots.
     *
     * TWO pills in the DOM, one on screen: the partial is rendered twice —
     * `md:hidden` in the header for phones, `hidden md:flex` in the action bar
     * for the desktop — so every one of these is a target LIST. The copy the
     * user cannot see has to be in the same state as the one they can, or a
     * resize mid-send would reveal a button still saying "Send".
     *
     * The fallback covers the settings signature editor, which renders this
     * toolbar with no pill at all: there is nothing there to animate and
     * nothing to cancel, so its submit buttons are simply disabled the way
     * they always were.
     */
    _beginSending(cancellable) {
        this._sending         = true;
        this._cancellable     = cancellable;
        this._cancelRequested = false;
        this._undoUrl         = null;
        this._settleUrl       = null;

        if (false === this.hasSendProgressTarget) {
            this._plainSubmitButtons().forEach((button) => { button.disabled = true; });
        }

        this.sendLabelTargets.forEach((span)   => { span.classList.add('invisible'); });
        this.sendProgressTargets.forEach((span) => { span.classList.remove('invisible'); });
        this.sendCancelHintTargets.forEach((span) => {
            span.classList.toggle('invisible', false === cancellable);
        });

        this.sendBtnTargets.forEach((button) => {
            button.setAttribute('aria-busy', 'true');
            // Not disabled while it is cancellable: then this button IS the
            // cancel, and a disabled button takes no clicks. Disabled when it
            // is not — a schedule, or an optimistic send, whose cancel is
            // somewhere else. Re-submission is
            // stopped by `_submitting` in the handler above and by
            // sendOrCancel() swallowing the click, not by the attribute.
            button.disabled = false === cancellable;
        });

        this._dotTick = 0;
        this._paintDots();
        clearInterval(this._sendingTicker);
        this._sendingTicker = setInterval(() => this._paintDots(), 400);

        // The message is gone; what is on screen is a copy of it. Editing it
        // would be writing into something already sent, and the next autosave
        // would file those edits against the sent row — so the body goes out of
        // reach, keyboard included, for as long as the send is out.
        this._freeze();

        // If the answer never comes — a dropped connection, a 500 that Turbo
        // renders somewhere else — the window must not sit there animating for
        // ever. The hold, when it arrives, clears this.
        clearTimeout(this._sendFallback);
        this._sendFallback = setTimeout(() => {
            this._submitting = false;
            this._settleSendUi();
        }, 20_000);
    }

    /** One, two, three dots, over again — by opacity, never by width. */
    _paintDots() {
        const lit = 1 + (this._dotTick++ % 3);

        for (const group of this.sendDotsTargets) {
            Array.from(group.children).forEach((dot, index) => {
                dot.style.opacity = index < lit ? '1' : '0';
            });
        }
    }

    /** Submit buttons in a window that has no send pill (the signature editor). */
    _plainSubmitButtons() {
        return this.hasSendBtnTarget
            ? this.sendBtnTargets
            : Array.from(this.element.querySelectorAll('[type="submit"]'));
    }

    /**
     * The send pill was clicked. Which of its two jobs that is depends on
     * whether a send is already out.
     *
     * At rest this does nothing at all and the button submits the form the way
     * a submit button does. In flight it is the cancel, and the click must not
     * also reach the form — hence preventDefault on the click itself rather
     * than a guard in the submit handler, which would fire after the browser
     * had already begun the submission.
     */
    sendOrCancel(event) {
        if (true !== this._sending) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        if (false === this._cancellable || true === this._cancelRequested) {
            return;
        }

        this._cancelRequested = true;

        // Remembered OUTSIDE this controller as well, because this controller
        // may not be here when the answer arrives. The undo URL does not exist
        // yet (see below), so the only way to honour this press is to hand it
        // to whatever turns up holding that URL — and if the reader closes the
        // window in the same gap, the thing that turns up finds no composer at
        // all. See assets/compose/pending_cancel.js.
        markPendingCancel(this.#frameId);

        // Pressed has to look pressed. The cancel may not be sendable yet —
        // the undo URL only exists once the server has answered with the
        // message's id — so this is often a beat ahead of the request, and a
        // button that showed nothing would read as a click that fell on the
        // floor. Deliberately no text change: the label is what the button is
        // sized to, and this round is about a button that never resizes.
        this.sendBtnTargets.forEach((button) => {
            button.classList.add('opacity-60', 'pointer-events-none');
        });

        if (null !== this._undoUrl) {
            this._cancelSend();
        }
    }

    /**
     * The server has answered the send: here is how to call it off, here is
     * how to tidy up, and here is how long the offer stands.
     *
     * Called by compose--send-hold, which rides in on the send response — see
     * compose/_sending.stream.html.twig. A cancel clicked BEFORE this arrives
     * is not lost: `_cancelRequested` is standing, and it is honoured the
     * moment there is a URL to send it to.
     */
    armSendHold({ undoUrl, settleUrl, delay }) {
        // This composer is alive and owns the request from here, so the copy
        // kept for the case where it is not must go — a cancel honoured twice
        // would land the second time on whatever this frame sent next.
        forgetPendingCancel(this.#frameId);

        clearTimeout(this._sendFallback);

        this._undoUrl   = undoUrl;
        this._settleUrl = settleUrl;

        if (true === this._cancelRequested) {
            this._cancelSend();

            return;
        }

        clearTimeout(this._sendHoldTimer);
        this._sendHoldTimer = setTimeout(() => this._settleSend(), delay);
    }

    /**
     * Call the send off.
     *
     * Honest about the race it can lose: the window closes a couple of seconds
     * before the worker picks the envelope up (CANCEL_WINDOW_MS against
     * SEND_DELAY_MS), but a slow request inside those seconds can still arrive
     * late — and the server says so rather than confirming a cancel it did not
     * make. Either answer is a stream: the draft reopened where it was, or an
     * error toast and the window settled as sent.
     */
    async _cancelSend() {
        clearTimeout(this._sendHoldTimer);

        let response;

        try {
            response = await fetch(this._undoUrl, {
                method:  'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() },
            });
        } catch (error) {
            requestFailed(null);
            this._cancelFailed();

            return;
        }

        // The pill going back to "sending" is not enough on its own to say
        // the cancel was lost; the toast is.
        if (requestFailed(response)) {
            this._cancelFailed();

            return;
        }

        // The answer to a cancel is a compose window, and by the time it gets
        // here the reader may have put that window away themselves — the held
        // shape leaves it on screen for the whole cancel window, so "Save
        // draft and close" is one click away for every second this request is
        // out. Rendering it then reopens, unasked, a composer that was
        // deliberately shut a beat earlier. Nothing is lost by dropping it:
        // the cancel has already happened server-side, and the message is a
        // draft again — which is exactly what close() was asking for.
        const html = await response.text();

        Turbo.renderStreamMessage(
            this._stillOnScreen() ? html : this._withoutReopen(html),
        );
    }

    /**
     * Is the window this cancel was clicked in still the window on screen?
     *
     * `isConnected` rather than a flag set in close(): close() empties the
     * frame, discard() takes the row away with it, pop-out moves the editor to
     * the dock and a fresh Compose navigates the frame — four gestures, all of
     * which take this element out of the document, and all of which mean the
     * same thing here. A flag would have covered whichever one it was written
     * for.
     */
    _stillOnScreen() {
        return true === this.element.isConnected;
    }

    /**
     * The same stream message with the part that would put this window back
     * removed from it.
     *
     * Only the streams addressed at this window's own frame go. An inline
     * cancel also takes the sent message out of the conversation and redraws
     * the reply zone (compose/_inline_undo.stream.html.twig): that tidying is
     * about the thread, which is still on screen and still wrong until it
     * runs. Dropping the whole message would leave a sent mail sitting in a
     * conversation it was called back out of.
     *
     * Parsed rather than matched with a regex — the target is an attribute in
     * HTML the server wrote, and a pattern over it would be one quoting change
     * away from silently dropping nothing at all.
     */
    _withoutReopen(html) {
        const doc = new DOMParser().parseFromString(html, 'text/html');

        for (const stream of doc.querySelectorAll('turbo-stream')) {
            if (stream.getAttribute('target') === this.#frameId) {
                stream.remove();
            }
        }

        return doc.body.innerHTML;
    }

    /**
     * The cancel never reached the server. The send is still going, so the
     * window goes back to sending rather than pretending to be an editor
     * again — and the hold is restarted so the message still gets tidied out
     * of the window when its time is up.
     */
    _cancelFailed() {
        this._cancelRequested = false;

        this.sendBtnTargets.forEach((button) => {
            button.classList.remove('opacity-60', 'pointer-events-none');
        });

        this._sendHoldTimer = setTimeout(() => this._settleSend(), 2_000);
    }

    /**
     * The cancel window is over. Ask the server to put the sent message where
     * it belongs and take this window away.
     *
     * A POST rather than a GET: it changes nothing on the server, but it is a
     * one-shot instruction rather than a resource, and nothing should ever
     * replay it out of a cache or a prefetch.
     */
    async _settleSend() {
        if (null === this._settleUrl || undefined === this._settleUrl) {
            return;
        }

        try {
            const response = await fetch(this._settleUrl, {
                method:  'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });

            if (true === response.ok) {
                Turbo.renderStreamMessage(await response.text());

                return;
            }

            console.error('[compose] settle failed', response.status);
        } catch (error) {
            console.error('[compose] settle failed', error);
        }

        // The mail has gone either way; only the tidying failed. Give the
        // window back rather than leaving a frozen editor on screen.
        this._submitting = false;
        this._settleSendUi();
    }

    /** Put the pill back to rest: faces, dots, and the body's editability. */
    _settleSendUi() {
        clearInterval(this._sendingTicker);
        clearTimeout(this._sendHoldTimer);
        clearTimeout(this._sendFallback);

        this._sendingTicker   = null;
        this._sending         = false;
        this._cancelRequested = false;

        this._plainSubmitButtons().forEach((button) => { button.disabled = false; });

        this.sendLabelTargets.forEach((span)      => { span.classList.remove('invisible'); });
        this.sendProgressTargets.forEach((span)   => { span.classList.add('invisible'); });
        this.sendCancelHintTargets.forEach((span) => { span.classList.remove('invisible'); });

        this.sendBtnTargets.forEach((button) => {
            button.removeAttribute('aria-busy');
            button.classList.remove('opacity-60', 'pointer-events-none');
        });

        this._thaw();
    }

    /**
     * Take the window's body out of reach while a send is in flight — every
     * part of it EXCEPT the send pill, which is the one live control left.
     *
     * `inert` on the whole collapsible region was the obvious move and the
     * wrong one: on the desktop the pill lives IN that region, first in the
     * action bar, so inerting its ancestor made the cancel unclickable —
     * pointer events land on the form behind it and nothing happens. Inert
     * cannot be lifted again on a descendant, so the exception has to be made
     * on the way down: anything containing the send button is descended into
     * rather than frozen, and only the button itself is left alone.
     *
     * The BUTTON, not the pill it sits in. The chevron beside it and the whole
     * send-later menu behind that are frozen with everything else, because
     * scheduling a message that has already gone out would post the draft a
     * second time — a hold set on a sent mail is not a feature, it is a
     * duplicate.
     *
     * The elements are remembered rather than re-derived, because what has to
     * be thawed is exactly what was frozen — a second walk after the DOM has
     * moved on would miss some and un-freeze things that were never ours. The
     * dimming is remembered separately for the same reason: some of these
     * elements are already greyed for their own reasons (the rich-only
     * affordances in plain-text mode), and un-dimming those on the way out
     * would leave the window looking wrong about something else entirely.
     */
    _freeze() {
        this._frozen = [];
        this._dimmed = [];

        if (false === this.hasCollapsibleTarget) {
            return;
        }

        const live = '[data-compose--compose-target="sendBtn"]';

        const walk = (root) => {
            for (const child of root.children) {
                if (true === child.matches(live)) {
                    continue;
                }

                if (null !== child.querySelector(live)) {
                    walk(child);

                    continue;
                }

                child.inert = true;
                this._frozen.push(child);

                if (false === child.classList.contains('opacity-60')) {
                    child.classList.add('opacity-60', 'transition-opacity');
                    this._dimmed.push(child);
                }
            }
        };

        walk(this.collapsibleTarget);
    }

    /** Give the body back. */
    _thaw() {
        for (const element of this._frozen ?? []) {
            element.inert = false;
        }

        for (const element of this._dimmed ?? []) {
            element.classList.remove('opacity-60');
        }

        this._frozen = [];
        this._dimmed = [];
    }

    /**
     * Whether this window is a forward that still carries the original:
     * quoted in the body, or attached as an .eml (#1199), where the file is
     * the message and an empty body is the usual case, not a mistake.
     */
    _forwardCarryingQuote() {
        if ('forward' !== this.modeValue) {
            return false;
        }

        if (true === this.hasAttachmentsTarget
            && null !== this.attachmentsTarget.querySelector('[data-compose-part][data-part-type="message/rfc822"]')) {
            return true;
        }

        if (false === this.hasBodyTarget) {
            return false;
        }

        return null !== this.bodyTarget.querySelector(
            `[data-quote-wrapped], [data-quoted], ${HISTORY_QUOTE}, div[style*="border-top"]`,
        );
    }

    /**
     * A blinking caret in a typable To — an unaddressed window's first missing
     * piece, a new message's or a forward's.
     *
     * One obstacle is left between connect() and that caret. Tom Select owns
     * the row only once its enhancement has run, and connect() can beat it —
     * so the focus retries briefly for the enhanced input and falls back to
     * the raw widget rather than give up silently.
     *
     * The other used to be the fold: the inline window kept every address row
     * behind a "to …" summary, and a hidden field cannot take focus, so this
     * had to unfold the lot on the way past. The To row is in the header now
     * and needs no unfolding — the guard below is what is left of that, and it
     * is still needed for a dock window, where the block is the only place the
     * row lives.
     */
    _focusRecipients() {
        if (false === this.hasToFieldTarget) {
            return;
        }

        // Only when the field is actually behind the fold. It no longer is in
        // an inline window — the To row moved into the header precisely so a
        // forward opens with a typable recipient and nothing else unfolded —
        // and unfolding From, Cc, Bcc and Subject on the way to it would undo
        // the reduced header on every forward.
        if (true === this.hasFieldsTarget && this.fieldsTarget.contains(this.toFieldTarget)) {
            this._revealFields();
        }

        const deadline = Date.now() + 1500;

        // A retry is only a retry while nobody has picked a field: somebody
        // who clicked into the body or the subject in the meantime has chosen
        // where to type, and a late focus() would pull the caret out from
        // under them mid-word. Once every new message came here, not only
        // forwards, that stopped being hypothetical (#688: a phone spec lost
        // the last letter it typed in the body to To). Asked of this window
        // only: where the focus was before it opened, the Compose link on a
        // sidebar that may already be gone, says nothing about a choice.
        const elsewhere = () => {
            const active = document.activeElement;

            return null !== active
                && this.element.contains(active)
                && false === this.toFieldTarget.contains(active);
        };

        const attempt = () => {
            if (true === elsewhere()) {
                return;
            }

            const input = this.toFieldTarget.querySelector('.ts-control input');

            if (null !== input) {
                input.focus();

                return;
            }

            if (Date.now() > deadline) {
                this.toFieldTarget.querySelector('select, input')?.focus();

                return;
            }

            setTimeout(attempt, 80);
        };

        attempt();
    }

    // ── Attachments ───────────────────────────────────────────────────

    openFilePicker() {
        if (true === this.hasFileInputTarget) {
            this.fileInputTarget.click();
        }
    }

    /**
     * Open a connected service's file picker.
     *
     * The draft is force-saved first for the same reason uploadFiles() does
     * it: attachments are rows hanging off a Message, so one has to exist
     * before the picker can add to it. Saving here rather than inside the
     * picker keeps the id in the URL correct from the moment the modal opens.
     */
    async openIntegrationPicker(event) {
        const button = event.currentTarget;
        const integrationId = button.dataset.integrationId;

        if (undefined === integrationId) {
            return;
        }

        await this.saveDraft(null, { force: true, allowEmpty: true });

        const id = this._messageId();

        if (null === id) {
            this._setStatus(this._t('attachFailed', 'Could not attach'), 'text-danger');

            return;
        }

        // The modal controller takes its URL from the trigger's own values, and
        // the draft id is only known once the save above has run — so the
        // button carries data-controller="ui--modal" and gets pointed at the right
        // URL here, immediately before being opened.
        button.setAttribute('data-ui--modal-src-value', `/integrations/${integrationId}/browse?draft=${id}`);

        this.application
            .getControllerForElementAndIdentifier(button, 'ui--modal')
            ?.open();
    }

    /**
     * Result of an integration pick: the re-rendered attachment strip, plus
     * any share links to drop into the body.
     *
     * Every open compose window hears this, so windows that are not the one
     * that opened the picker have to ignore it — the picker names the draft it
     * acted on and that is the only window allowed to act.
     */
    _handleIntegrationAttached(event) {
        const { attachmentsHtml, links, draftId } = event.detail ?? {};

        if (undefined !== draftId && String(draftId) !== String(this._messageId())) {
            return;
        }

        if (undefined !== attachmentsHtml && true === this.hasAttachmentsTarget) {
            this.attachmentsTarget.innerHTML = attachmentsHtml;
        }

        if (0 < (links ?? []).length) {
            this._insertLinks(links);
        }

        this._setStatus(this._t('saved', 'Draft saved'), 'text-success');

        // The links went into the body directly, so the form has not fired an
        // input event — without this the draft would keep the pre-link body
        // until the next keystroke.
        this.saveDraft(null, { force: true, allowEmpty: true });
    }

    /**
     * "Attach inline" in the integration picker: each chosen picture fetched
     * from the service and placed at the caret like one from the disk.
     *
     * Same window filter as _handleIntegrationAttached. A plain-text body has
     * nowhere to put a picture, so there the files are refused with the same
     * sentence a failed insert gets rather than attached some other way.
     *
     * Every picture gets its placeholder at once, in the order chosen, and the
     * pictures then arrive one after the other into them. The server pulls a
     * file from the service before it answers, which can take a while and
     * says nothing about how far it got, so the ring spins until the first
     * byte; from there the download to the browser fills the first half and
     * the upload to the draft the second (_placeImage).
     */
    async _handleIntegrationInline(event) {
        const { draftId, integrationId, fileIds, thumbnails } = event.detail ?? {};

        if (undefined !== draftId && String(draftId) !== String(this._messageId())) {
            return;
        }

        const failure = this._t('imageFailed', 'Could not insert the image');

        if (true === this._isPlainText()) {
            this._setStatus(failure, 'text-danger');

            return;
        }

        const fetching = this._t('fetching', 'Fetching…');
        const pending = (fileIds ?? []).map((fileId) => {
            const placeholder = this._toolbar()?.insertImagePlaceholder() ?? null;

            this._setPlaceholderProgress(placeholder, null, fetching);

            // The picker's own preview, blurred, from the first moment: the
            // file itself replaces it once it is down (_placeImage).
            if ('string' === typeof thumbnails?.[fileId]) {
                this._toolbar()?.previewInPlaceholder(placeholder, thumbnails[fileId]);
            }

            return { fileId, placeholder };
        });

        for (const { fileId, placeholder } of pending) {
            this._setStatus(fetching, 'text-ink-faint');

            let file = null;

            try {
                const response = await fetch(
                    `/integrations/${encodeURIComponent(integrationId)}/inline-image?file=${encodeURIComponent(fileId)}`,
                    { headers: { 'X-Requested-With': 'XMLHttpRequest' } },
                );

                if (415 === response.status) {
                    this._toolbar()?.removeImagePlaceholder(placeholder);
                    this._setStatus(this._t('notAnImage', 'Not a picture'), 'text-danger');

                    continue;
                }

                if (true === response.ok) {
                    const name = decodeURIComponent(response.headers.get('X-File-Name') ?? 'image');
                    const type = response.headers.get('X-File-Type') ?? 'application/octet-stream';
                    const blob = await this._readWithProgress(
                        response,
                        (share) => this._setPlaceholderProgress(placeholder, null === share ? null : share / 2, fetching),
                        (size) => this._sizePlaceholder(placeholder, size),
                    );

                    file = new File([blob], name, { type });
                }
            } catch (_) {
                file = null;
            }

            if (null === file) {
                this._toolbar()?.removeImagePlaceholder(placeholder);
                this._setStatus(failure, 'text-danger');

                continue;
            }

            await this._placeImage(file, placeholder, 0.5);
        }
    }

    /**
     * A response body as a Blob, reporting the share of it read so far and,
     * as soon as its first bytes say, the size the picture will be shown at.
     *
     * The share is null where the length is unknown — no Content-Length, or a
     * body the browser decompresses, whose length is not the one announced —
     * and the ring then keeps spinning instead of showing a number it made up.
     * The size is looked for in the first IMAGE_HEAD_BYTES only; a picture
     * that does not say by then is measured whole by _placeImage.
     */
    async _readWithProgress(response, onProgress, onSize) {
        const total = Number(response.headers.get('Content-Length') ?? 0);
        const measurable = total > 0 && null === response.headers.get('Content-Encoding');

        if (null === response.body) {
            onProgress(null);

            return response.blob();
        }

        if (false === measurable) {
            onProgress(null);
        }

        const reader = response.body.getReader();
        const chunks = [];
        let received = 0;
        let head = new Uint8Array(0);

        for (;;) {
            const { done, value } = await reader.read();

            if (true === done) {
                break;
            }

            chunks.push(value);
            received += value.length;

            if (true === measurable) {
                onProgress(Math.min(1, received / total));
            }

            if (null !== head) {
                const grown = new Uint8Array(Math.min(IMAGE_HEAD_BYTES, head.length + value.length));

                grown.set(head);
                grown.set(value.subarray(0, grown.length - head.length), head.length);
                head = grown;

                const size = imageDimensions(head);

                if (null !== size) {
                    onSize(size);
                    head = null;
                } else if (head.length >= IMAGE_HEAD_BYTES) {
                    head = null;
                }
            }
        }

        return new Blob(chunks);
    }

    /**
     * The size a picture file will be shown at: from its first bytes where
     * they say (image_dimensions.js), else from the picture decoded, which
     * costs a decode but knows every format the browser does.
     */
    async _measureImage(file) {
        try {
            const size = imageDimensions(new Uint8Array(await file.slice(0, IMAGE_HEAD_BYTES).arrayBuffer()));

            if (null !== size) {
                return size;
            }

            const bitmap = await createImageBitmap(file);
            const decoded = { width: bitmap.width, height: bitmap.height };

            bitmap.close();

            return decoded;
        } catch (_) {
            return null;
        }
    }

    /**
     * Give a picture placeholder the picture's own size, so the picture
     * takes its place without the text around it moving.
     *
     * Its width in CSS pixels, as an <img> without a width shows it, held to
     * the editor's width by the max-width both have, and its height from the
     * proportions; a block, like the picture, so it stands where the picture
     * will. Too small a box for the words keeps only the ring.
     */
    _sizePlaceholder(placeholder, size) {
        if (null === placeholder || false === placeholder.isConnected || null === size) {
            return;
        }

        placeholder.dataset.sized = '';
        placeholder.classList.remove('w-full', 'h-24');
        placeholder.style.width = `${size.width}px`;
        placeholder.style.aspectRatio = `${size.width} / ${size.height}`;

        const shown = placeholder.getBoundingClientRect();

        placeholder.querySelector('[data-words]')?.classList.toggle('hidden', shown.width < 160 || shown.height < 32);
    }

    /**
     * Move a picture placeholder's ring and words.
     *
     * `share` is 0…1 of the whole way, or null while there is nothing to
     * measure, which spins a quarter ring and shows no number.
     */
    _setPlaceholderProgress(placeholder, share, label) {
        if (null === placeholder || false === placeholder.isConnected) {
            return;
        }

        const ring = placeholder.querySelector('[data-ring]');
        const svg = ring?.ownerSVGElement;
        const known = null !== share && Number.isFinite(share);
        const percent = known ? Math.round(Math.min(1, Math.max(0, share)) * 100) : null;

        svg?.classList.toggle('animate-spin', false === known);
        ring?.setAttribute('stroke-dashoffset', String(known ? 100 - percent : 75));

        placeholder.querySelector('[data-label]').textContent = label;
        placeholder.querySelector('[data-percent]').textContent = known ? `${percent} %` : '';
    }

    /** Append share links as anchors at the top of the user's own writing. */
    _insertLinks(links) {
        if (false === this.hasBodyTarget) {
            return;
        }

        const block = document.createElement('div');

        links.forEach(({ name, url }) => {
            const line = document.createElement('div');
            const anchor = document.createElement('a');

            anchor.href = url;
            anchor.textContent = name;
            anchor.rel = 'noopener noreferrer';

            line.append(anchor);
            block.append(line);
        });

        // Before any quoted original, so the links sit with the reply rather
        // than being buried under the thread history.
        this.bodyTarget.prepend(block);
    }

    /**
     * Attachments are rows hanging off the draft, so an unsaved window has to
     * become one first — hence the forced save before the upload.
     */
    async uploadFiles(event) {
        const input = event.currentTarget;
        const files = Array.from(input.files ?? []);

        // Clearing it early keeps the picked files out of every later autosave
        // (the input sits inside the form) and lets the same file be picked
        // again after a removal.
        input.value = '';

        await this._attachFiles(files);
    }

    /** Attach files, whether the paperclip picked them or they were dropped on the window. */
    async _attachFiles(files) {
        if (0 === files.length) {
            return;
        }

        const tooBig = files.find((file) => file.size > this.maxAttachmentBytesValue);

        if (undefined !== tooBig) {
            const limit = Math.round(this.maxAttachmentBytesValue / (1024 * 1024));
            this._setStatus(
                this._t('tooLarge', '%s is over %d MB')
                    .replace('%s', tooBig.name)
                    .replace('%d', String(limit)),
                'text-danger',
            );

            return;
        }

        await this.saveDraft(null, { force: true, allowEmpty: true });

        const id = this._messageId();

        if (null === id) {
            this._setStatus(this._t('attachFailed', 'Could not attach'), 'text-danger');

            return;
        }

        const body = new FormData();
        const sealed = await this._encryption()?.sealUploads(files) ?? null;

        if (null !== sealed) {
            sealed.forEach((file) => body.append('files[]', file));
            body.append('sealed', '1');
        } else {
            files.forEach((file) => body.append('files[]', file));
        }

        this._setStatus(this._t('uploading', 'Uploading…'), 'text-ink-faint');

        // Files just added are what the person wants to see next.
        this.expandAttachments();

        await this._renderAttachments(
            () => fetch(`/compose/attachments/${id}`, {
                method: 'POST',
                body,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() },
            }),
            this._t('attachFailed', 'Could not attach'),
        );

        // The strip that just came back lists the new files; a size already
        // picked applies to them too (#502).
        await this._scaleNewImages();
    }

    async removeAttachment(event) {
        const partId = event.currentTarget.dataset.partId;

        if (undefined === partId) {
            return;
        }

        this.expandAttachments();

        await this._renderAttachments(
            () => fetch(`/compose/attachment/${partId}/remove`, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() },
            }),
            this._t('attachRemoveFailed', 'Could not remove attachment'),
        );
    }

    /**
     * Swap in the server-rendered attachment strip, or report why not.
     *
     * One request at a time, in the order they were asked for. Every upload is
     * followed by an image-size request that answers with the strip too, and
     * with files added one after another the two overlapped: the answer to an
     * older request, arriving after a newer one's, put back a strip without the
     * file just added, until the next answer brought it back. Ordering the
     * answers alone would not do, since a request sent first can still reach
     * the server second; queued, each one is sent once the one before it has
     * been answered and drawn, so every answer knows of every write before it.
     *
     * [send] starts the request; it is called when its turn comes.
     */
    _renderAttachments(send, failureMessage) {
        const run = () => this._drawAttachments(send, failureMessage);

        this._attachmentsQueue = (this._attachmentsQueue ?? Promise.resolve()).then(run, run);

        return this._attachmentsQueue;
    }

    async _drawAttachments(send, failureMessage) {
        let response;

        try {
            response = await send();
        } catch (_) {
            this._setStatus(failureMessage, 'text-danger');

            return;
        }

        if (false === response.ok) {
            this._setStatus(await this._errorText(response, failureMessage), 'text-danger');

            return;
        }

        if (true === this.hasAttachmentsTarget) {
            // The strip is replaced whole, and the summary line with it: if
            // that line had the focus (Hide was just pressed while an upload
            // was still being brought to the image size), the new one takes
            // it, rather than the focus falling to the page.
            const summaryFocused = null !== document.activeElement?.closest?.('[data-attachments-summary]')
                && this.attachmentsTarget.contains(document.activeElement);

            this.attachmentsTarget.innerHTML = await response.text();

            if (true === summaryFocused) {
                this.attachmentsTarget.querySelector('[data-attachments-summary]')?.focus();
            }
        }

        this._setStatus(this._t('saved', 'Draft saved'), 'text-success');
    }

    /**
     * The server states why an upload was refused in plain text. Anything else
     * — an HTML error page, a proxy cutting the request off — falls back to the
     * generic message rather than dumping markup into the status line.
     */
    async _errorText(response, fallback) {
        if (false === (response.headers.get('Content-Type') ?? '').startsWith('text/plain')) {
            return fallback;
        }

        const detail = (await response.text()).trim();

        return '' === detail ? fallback : detail;
    }

    // ── Attachment strip, folded while writing ────────────────────────

    /**
     * Into the text: the strip folds to its one-line summary, so the message
     * gets the room the chips and the Image size row were taking. Nothing to
     * fold while the draft has no files and no pictures (the partial renders
     * no summary then).
     *
     * Not on the focus the window gives the text itself when it opens
     * (_focusCursorAtTop): that fired on every reply and every reopened
     * draft, so a window that came with files showed them folded away before
     * anybody had written a word. The focus event is dispatched inside the
     * focus() call, which is what lets a flag around it tell the two apart.
     */
    collapseAttachments(event) {
        if (true === this._quietFocus) {
            return;
        }

        const summary = true === this.hasAttachmentsTarget
            ? this.attachmentsTarget.querySelector('[data-attachments-summary]')
            : null;

        if (null === summary) {
            return;
        }

        this._closeImageSizePanel();
        this.attachmentsTarget.dataset.collapsed = '';
        this._refreshAttachmentSummary();

        // Folded with the Hide button, which has just disappeared: the focus
        // goes to the line that takes its place, not to the top of the page.
        // Folded by the editor's focus, it stays in the editor.
        // On the next frame: the line is display:none until the attribute
        // above has been styled, and a hidden element takes no focus.
        if ('click' === event?.type) {
            requestAnimationFrame(() => summary.focus());
        }
    }

    /** The summary was clicked, or files were added or taken away: the whole strip again. */
    expandAttachments() {
        if (true === this.hasAttachmentsTarget) {
            delete this.attachmentsTarget.dataset.collapsed;
        }
    }

    /**
     * The summary's size: the same numbers as the Image size row's total.
     *
     * And whether there is anything to sum up. The server draws the line for
     * a draft with a file or a stored picture, and a stored picture need not
     * be in the text: one deleted from it stays a part until the draft is
     * saved, and one still on its way is a placeholder, not a picture yet. So
     * the line shows only for files, or for pictures the text holds now —
     * the test the Image size row makes (_refreshImageSize), on every edit.
     */
    _refreshAttachmentSummary() {
        const summary = true === this.hasAttachmentsTarget
            ? this.attachmentsTarget.querySelector('[data-attachments-summary]')
            : null;
        const label = summary?.querySelector('[data-attachments-summary-size]') ?? null;

        if (null === summary || null === label) {
            return;
        }

        const files = this.element.querySelectorAll('[data-compose-part]').length;
        const pictures = this._bodyImages().some((image) => null !== this._inlinePartId(image))
            || this._bodyDataImages().length > 0;

        summary.hidden = 0 === files && false === pictures;

        const { now, before } = this._attachmentTotals();

        label.textContent = before > now
            ? this._t('imageSizeSaving', '%before% → %after%')
                .replace('%before%', formatBytes(before))
                .replace('%after%', formatBytes(now))
            : formatBytes(now);
    }

    // ── Image size (#502) ─────────────────────────────────────────────

    /**
     * Image size row: every image of the draft goes out at the size picked,
     * attached or in the body, until another is picked.
     *
     * The browser does the scaling (see ImageSize for why not the server).
     * Each picture is scaled from its original, which the server keeps beside
     * the smaller copy, so going from Small to Large is as sharp as going
     * from Original to Large, and Original puts the original back.
     *
     * A choice is { size, edge, quality }: a preset's numbers come from its
     * button, Custom's from the Adjust panel, and Original is 0 and 100.
     */
    pickImageSize(event) {
        const { size, edge, quality } = event.params;

        this._closeImageSizePanel();

        return this._queueImageSize(this._imageChoice(String(size), Number(edge) || 0, Number(quality) || 100), true);
    }

    /**
     * The row arrived with the strip: show it or not, and its total.
     *
     * Caught, because this runs inside the window's own connect(): a
     * failure here once left the To field without its address picker. The
     * row is a convenience; the window must open whatever it does.
     */
    imageSizeTargetConnected() {
        try {
            this._refreshImageSize();
        } catch (error) {
            console.error('compose: the Image size row could not be drawn', error);
        }
    }

    /**
     * Adjust: longest side and quality, set apart. The row's ui--dropdown
     * opens and closes the popover; this fills it, each time it opens, with
     * the numbers of the choice in force. For Original that is each photo's
     * own size at full quality, which is what Original sends.
     */
    openImageSizePanel() {
        const panel = this._imageSizePanel();

        if (null === panel) {
            return;
        }

        const row = this.imageSizeTarget;
        const size = row.dataset.size ?? 'original';
        const edge = Number(row.dataset.edge) || 0;
        const quality = Number(row.dataset.quality) || 100;

        panel.querySelector('[data-image-size-keep]').checked = 0 === edge;
        panel.querySelector('[data-image-size-edge]').value = String(0 === edge ? 2048 : edge);
        panel.querySelector('[data-image-size-quality]').value = String('original' === size ? 100 : quality);

        row.querySelector('[data-image-size-adjust]')?.setAttribute('aria-expanded', 'true');
        this.previewImageSize();
        this._liftImageSizePanel(panel);
    }

    /**
     * Into the browser's top layer while open, so the popover is clipped by
     * nothing: it may be taller and wider than the compose window, which is
     * overflow-hidden and, in the boxed layout, carries a backdrop blur that
     * makes `position: fixed` relative to it rather than to the viewport.
     * The same escape as mail--label-menu, for the same reasons: the panel
     * stays where it is in the DOM, so its actions keep reaching this
     * controller, and `manual` rather than `auto`, because closing is
     * ui--dropdown's (an outside click, Escape) and auto's light dismiss
     * would eat the first click inside it.
     *
     * In the top layer the template's `absolute bottom-full right-0` mean
     * nothing, so the place is written by hand: above the row, its right
     * edge on the Adjust button's, inside the viewport; below the row
     * instead when there is more room there. A browser without the API keeps
     * the template's placement.
     */
    _liftImageSizePanel(panel) {
        if ('function' !== typeof panel.showPopover) {
            return;
        }

        if (false === panel.hasAttribute('popover')) {
            panel.setAttribute('popover', 'manual');
        }

        if (false === panel.matches(':popover-open')) {
            panel.showPopover();
        }

        this._placeImageSizePanel(panel);

        this._boundPlaceImageSizePanel ??= () => this._placeImageSizePanel(panel);
        window.addEventListener('resize', this._boundPlaceImageSizePanel);
    }

    _placeImageSizePanel(panel) {
        if (false === panel.matches(':popover-open')) {
            return;
        }

        const margin = 8;
        const row = this.imageSizeTarget.getBoundingClientRect();
        const button = (this.imageSizeTarget.querySelector('[data-image-size-adjust]') ?? this.imageSizeTarget).getBoundingClientRect();
        const width = panel.getBoundingClientRect().width;
        const above = row.top - margin * 2;
        const below = window.innerHeight - row.bottom - margin * 2;
        const flip = above < 320 && below > above;
        const left = Math.min(Math.max(margin, button.right - width), Math.max(margin, window.innerWidth - width - margin));

        panel.style.position = 'fixed';
        panel.style.margin = '0';
        panel.style.left = `${Math.round(left)}px`;
        panel.style.right = 'auto';
        panel.style.maxHeight = `${Math.max(160, Math.floor(true === flip ? below : above))}px`;

        if (true === flip) {
            panel.style.top = `${Math.round(row.bottom + margin)}px`;
            panel.style.bottom = 'auto';
        } else {
            panel.style.top = 'auto';
            panel.style.bottom = `${Math.round(window.innerHeight - row.top + margin)}px`;
        }
    }

    /** Closed by an outside click, Escape, Apply or a size picked: the button says so. */
    imageSizePanelClosed() {
        if (false === this.hasImageSizeTarget) {
            return;
        }

        this.imageSizeTarget.querySelector('[data-image-size-adjust]')?.setAttribute('aria-expanded', 'false');

        const panel = this._imageSizePanel();

        if (null !== panel && 'function' === typeof panel.hidePopover && panel.matches(':popover-open')) {
            panel.hidePopover();
        }

        // Back to the template's own placement for the next open.
        for (const property of ['position', 'margin', 'left', 'right', 'top', 'bottom', 'maxHeight']) {
            panel?.style.removeProperty(property.replace(/[A-Z]/g, (c) => `-${c.toLowerCase()}`));
        }

        if (undefined !== this._boundPlaceImageSizePanel) {
            window.removeEventListener('resize', this._boundPlaceImageSizePanel);
            this._boundPlaceImageSizePanel = undefined;
        }
    }

    /** A slider or the checkbox moved: the panel's labels and estimate follow. */
    previewImageSize() {
        const panel = this._imageSizePanel();

        if (null === panel) {
            return;
        }

        const { edge, quality, keep } = this._panelValues(panel);

        panel.querySelector('[data-image-size-edge]').disabled = keep;
        panel.querySelector('[data-image-size-edge-label]').textContent = true === keep
            ? this._t('imageSizeOwnSize', 'Own size')
            : this._t('imageSizeEdgePx', '%s px').replace('%s', String(edge));
        panel.querySelector('[data-image-size-quality-label]').textContent = `${quality} %`;
        panel.querySelector('[data-image-size-hint]').textContent = quality >= 90
            ? this._t('imageSizeHintHigh', 'Hard to tell from the original.')
            : quality >= 75
                ? this._t('imageSizeHintFine', 'Fine on any screen; differences show only zoomed right in.')
                : quality >= 60
                    ? this._t('imageSizeHintSoft', 'Slightly soft when zoomed in; fine for a quick look.')
                    : this._t('imageSizeHintBlocky', 'Blocky around edges and text. Use it only when size matters most.');

        const { before, after } = this._estimate(true === keep ? 0 : edge, quality);

        panel.querySelector('[data-image-size-estimate]').textContent = this._t('imageSizeEstimate', '%before% → ≈ %after%')
            .replace('%before%', formatBytes(before))
            .replace('%after%', formatBytes(after));
        panel.querySelector('[data-image-size-bar]').style.width = `${before > 0 ? Math.max(2, Math.round(after / before * 100)) : 100}%`;
    }

    /** Back to Medium's numbers, without applying them. */
    resetImageSizePanel() {
        const panel = this._imageSizePanel();

        if (null === panel) {
            return;
        }

        const medium = this.imageSizeTarget.querySelector('[data-compose--compose-size-param="medium"]');

        panel.querySelector('[data-image-size-keep]').checked = false;
        panel.querySelector('[data-image-size-edge]').value = medium?.getAttribute('data-compose--compose-edge-param') ?? '1280';
        panel.querySelector('[data-image-size-quality]').value = medium?.getAttribute('data-compose--compose-quality-param') ?? '85';
        this.previewImageSize();
    }

    /**
     * Apply the panel to every image. Numbers that are a preset's select that
     * preset, own size at 100 % is Original, and anything else is Custom.
     */
    applyImageSizePanel() {
        const panel = this._imageSizePanel();

        if (null === panel) {
            return;
        }

        const { edge, quality, keep } = this._panelValues(panel);
        let choice = null;

        if (true === keep && quality >= 100) {
            choice = this._imageChoice('original', 0, 100);
        } else {
            this.imageSizeTarget.querySelectorAll('[data-action~="click->compose--compose#pickImageSize"]').forEach((button) => {
                const presetEdge = Number(button.getAttribute('data-compose--compose-edge-param'));
                const presetQuality = Number(button.getAttribute('data-compose--compose-quality-param'));

                if (false === keep && presetEdge > 0 && presetEdge === edge && presetQuality === quality) {
                    choice = this._imageChoice(button.getAttribute('data-compose--compose-size-param'), presetEdge, presetQuality);
                }
            });
        }

        this._closeImageSizePanel();

        return this._queueImageSize(choice ?? this._imageChoice('custom', true === keep ? 0 : edge, quality), true);
    }

    _imageChoice(size, edge, quality) {
        return { size, edge, quality, restore: 'original' === size, custom: 'custom' === size };
    }

    _imageSizePanel() {
        return true === this.hasImageSizeTarget ? this.imageSizeTarget.querySelector('[data-image-size-panel]') : null;
    }

    _closeImageSizePanel() {
        if (false === this.hasImageSizeTarget) {
            return;
        }

        this.application.getControllerForElementAndIdentifier(this.imageSizeTarget, 'ui--dropdown')?.close();
    }

    _panelValues(panel) {
        return {
            edge: Number(panel.querySelector('[data-image-size-edge]').value) || 2048,
            quality: Number(panel.querySelector('[data-image-size-quality]').value) || 85,
            keep: true === panel.querySelector('[data-image-size-keep]').checked,
        };
    }

    /**
     * What a longest side (0: each photo's own) and a quality would make of
     * the draft's pictures, before and after — for the panel, while a slider
     * moves, so without encoding anything.
     *
     * From each original's width and height (read by the server from the
     * file's header) and the photo's own bytes: fewer pixels at the photo's
     * own bits per pixel, capped at a typical rate for the quality picked.
     * Rough by nature, which is why the row shows the exact sizes once Apply
     * has run. A picture whose size is not known here (sealed, or in a sealed
     * body) counts as it is.
     */
    _estimate(edge, quality) {
        const inBody = new Set(this._bodyImages().map((image) => this._inlinePartId(image)).filter((id) => null !== id));
        let before = 0;
        let after = 0;

        this._imageParts()
            .filter((part) => false === part.inline || inBody.has(String(part.id)))
            .forEach((part) => {
                const original = Number(part.original) || 0;
                before += original;

                if (false === Array.isArray(part.dims)) {
                    after += original;

                    return;
                }

                const [width, height] = part.dims;
                const scale = 0 === edge ? 1 : Math.min(1, edge / Math.max(width, height));

                if ('image/png' === part.type || (1 === scale && quality >= 100)) {
                    after += Math.round(original * scale * scale);
                } else {
                    // Fewer pixels, and each of them at most as dear as at
                    // the quality picked. Measured on the photo itself: a
                    // picture already compressed harder than that (anything
                    // that went through WhatsApp) keeps its own rate rather
                    // than being "estimated" back up to a camera's.
                    const own = original * 8 / (width * height);

                    after += Math.round(original * scale * scale * Math.min(1, bitsPerPixel(quality) / own));
                }
            });

        this._bodyDataImages().forEach((image) => {
            const bytes = dataUriBytes(image.dataset.plmailOriginal ?? image.getAttribute('src') ?? '');
            before += bytes;
            after += bytes;
        });

        return { before, after };
    }

    /**
     * One at a time: a second pick while the first is still scaling waits
     * for it, so two passes never upload copies of the same picture at once.
     */
    _queueImageSize(choice, all) {
        this._imageSizeQueue = (this._imageSizeQueue ?? Promise.resolve())
            .then(() => this._applyImageSize(choice, all))
            .catch(() => {});

        return this._imageSizeQueue;
    }

    /**
     * After an upload or a picture placed in the body: bring what is new to
     * the choice already made. Nothing to do while that is Original.
     */
    _scaleNewImages() {
        if (false === this.hasImageSizeTarget) {
            return Promise.resolve();
        }

        const row = this.imageSizeTarget;
        const size = row.dataset.size ?? 'original';

        if ('original' === size) {
            return Promise.resolve();
        }

        // From a strip rendered now, not the one on screen. A pass still
        // running when the picture was uploaded ends by rendering the strip
        // its request saw, which can be from before this picture's part
        // existed — and a pass reading that list would never see the new
        // picture, leaving it at full size under a row that says Small.
        this._imageSizeQueue = (this._imageSizeQueue ?? Promise.resolve())
            .then(() => this._refreshImageStrip())
            .then(() => {
                const choice = this._currentImageChoice();

                return true === choice.restore ? undefined : this._applyImageSize(choice, false);
            })
            .catch(() => {});

        return this._imageSizeQueue;
    }

    /**
     * Bring every picture to the choice, or put the originals back for
     * Original, then tell the server what was chosen.
     *
     * `all` false is for pictures added since: those already scaled are left
     * alone. A picture that fails stays as it was and the rest go on; the
     * status line says some could not be made smaller.
     */
    async _applyImageSize(choice, all) {
        const id = this._messageId();

        if (null === id || false === this.hasImageSizeTarget) {
            return;
        }

        const row = this.imageSizeTarget;
        const parts = this._imageParts();
        const buttons = Array.from(row.querySelectorAll('[role="radio"], [data-image-size-adjust]'));
        let failed = false;
        let bodyChanged = false;

        buttons.forEach((button) => {
            button.disabled = true;

            if ('radio' === button.getAttribute('role')) {
                button.setAttribute('aria-checked', choice.size === button.getAttribute('data-compose--compose-size-param') ? 'true' : 'false');
            }
        });
        // All three, not just the name: a picture added while this pass runs
        // reads its size from here (_scaleNewImages), and the name of a
        // preset with the numbers of the size before it was a picture sent
        // at full size and full quality under a row that said Small.
        row.dataset.size = choice.size;
        row.dataset.edge = String(choice.edge);
        row.dataset.quality = String(choice.quality);
        this._setStatus(this._t('imageSizeResizing', 'Resizing images…'), 'text-ink-faint');

        // A size picked in the row is for every picture: one given a size of
        // its own under it (the picture bar's Small … Full size) takes the
        // row's again. Pictures added later have none to begin with.
        if (true === all) {
            for (const image of this._bodyImages()) {
                if (image.hasAttribute('data-pl-size')) {
                    image.removeAttribute('data-pl-size');
                    bodyChanged = true;
                }
            }

            if (true === bodyChanged) {
                this._toolbar()?._bodyChanged();
            }
        }

        for (const part of parts) {
            if (false === all && true === part.scaled) {
                continue;
            }

            try {
                const edits = this._editsForPart(part);

                await this._scalePart(part, choice, edits);

                if (true === part.inline) {
                    this._appliedEdits?.set(String(part.id), editSignature(edits));
                    bodyChanged = this._reloadInlineImage(part.id) || bodyChanged;
                }
            } catch (_) {
                failed = true;
            }
        }

        // A sealed draft keeps its pictures in the body as data: URIs: those
        // are scaled where they are, the original riding along in an attribute
        // that compose--encryption leaves out of the mail it builds.
        for (const image of this._bodyDataImages()) {
            if (false === all && undefined !== image.dataset.plmailOriginal) {
                continue;
            }

            try {
                bodyChanged = await this._scaleDataImage(image, choice) || bodyChanged;
            } catch (_) {
                failed = true;
            }
        }

        const body = new FormData();
        body.append('size', choice.size);

        if (true === choice.custom) {
            body.append('edge', String(choice.edge));
            body.append('quality', String(choice.quality));
        }

        await this._renderAttachments(
            () => fetch(`/compose/image-size/${id}`, {
                method: 'POST',
                body,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() },
            }),
            this._t('imageSizeFailed', 'Some images could not be made smaller'),
        );

        if (true === bodyChanged) {
            await this.saveDraft(null, { force: true, allowEmpty: true });
        }

        // The strip came back, and the row with it; a row the swap did not
        // replace (the request failed) is unlocked by hand.
        buttons.forEach((button) => { button.disabled = false; });

        if (true === failed) {
            this._setStatus(this._t('imageSizeFailed', 'Some images could not be made smaller'), 'text-danger');
        }
    }

    /**
     * One stored picture: brought to the choice from its original, or the
     * original put back. `edits` is what the person did to it in the body
     * (#515) — a crop or a turn is made again from the original each time,
     * on top of whatever size the draft is sent at.
     */
    async _scalePart(part, choice, edits = noEdits()) {
        const headers = { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() };

        const restore = async () => {
            if (true !== part.scaled) {
                return;
            }

            const response = await fetch(`/compose/attachment/${part.id}/restore`, { method: 'POST', headers });

            if (false === response.ok) {
                throw new Error('restore');
            }
        };

        if (true === choice.restore && false === hasEdits(edits)) {
            return restore();
        }

        const encryption = true === part.sealed ? this._encryption() : null;
        const smaller = await renderImage(await this._partOriginal(part), edits, choice);

        // Nothing to gain: the original is what goes out.
        if (null === smaller) {
            return restore();
        }

        let file = new File([smaller], part.name, { type: part.type });

        if (true === part.sealed) {
            const sealed = await encryption.sealUploads([file]);

            if (null === sealed) {
                throw new Error('locked');
            }

            file = sealed[0];
        }

        const body = new FormData();
        body.append('file', file);

        if (true === part.sealed) {
            body.append('sealed', '1');
        }

        const upload = await fetch(`/compose/attachment/${part.id}/scaled`, { method: 'POST', body, headers });

        if (false === upload.ok) {
            throw new Error('scaled');
        }
    }

    /**
     * A stored picture as it was uploaded, opened again when the draft is
     * sealed. The part's own address serves the smaller copy once there is
     * one; this is what every size and every edit is made from.
     *
     * @returns {Promise<Blob>}
     */
    async _partOriginal(part) {
        const response = await fetch(`/compose/attachment/${part.id}/original`, { cache: 'no-store' });

        if (false === response.ok) {
            throw new Error('original');
        }

        let bytes = new Uint8Array(await response.arrayBuffer());

        if (true === part.sealed) {
            const encryption = this._encryption();

            if (null === encryption) {
                throw new Error('locked');
            }

            bytes = await encryption.openUpload(bytes);
        }

        return new Blob([bytes], { type: part.type });
    }

    /**
     * A data: picture in the body, brought to the choice where it is, with
     * whatever the person did to it (#515).
     *
     * @returns {Promise<boolean>} whether the body changed
     */
    async _scaleDataImage(image, choice) {
        const original = image.dataset.plmailOriginal ?? image.getAttribute('src');

        const putBack = () => {
            if (undefined === image.dataset.plmailOriginal) {
                return false;
            }

            image.setAttribute('src', original);
            delete image.dataset.plmailOriginal;

            return true;
        };

        const edits = readEdits(image);

        if (true === choice.restore && false === hasEdits(edits)) {
            return putBack();
        }

        const blob = await (await fetch(original)).blob();
        const smaller = await renderImage(blob, edits, choice);

        if (null === smaller) {
            return putBack();
        }

        const url = await dataUrl(smaller);

        image.dataset.plmailOriginal = original;
        image.setAttribute('src', url);

        return true;
    }

    /**
     * The editor shows an uploaded picture from its part's address, which now
     * serves other bytes: load it again rather than leave the old size on
     * screen. The query string never reaches the mail — InlineImageRewriter
     * finds the picture by its data-cid.
     *
     * @returns {boolean} whether the body changed
     */
    _reloadInlineImage(partId) {
        let changed = false;
        const next = `/mail/attachment/${partId}?v=${Date.now()}`;
        let ready = null;

        this._bodyImages().forEach((image) => {
            if (String(partId) !== this._inlinePartId(image)) {
                return;
            }

            // The smaller picture loaded and decoded off screen first, then
            // swapped in whole. Pointed at the new address straight away, the
            // picture on screen emptied and painted again in bands — the
            // second flicker after an upload whenever Image size is not
            // Original.
            ready ??= (() => {
                const loader = new Image();

                loader.src = next;

                return loader.decode().catch(() => {});
            })();

            ready.then(() => image.setAttribute('src', next));
            changed = true;
        });

        return changed;
    }

    /**
     * Show the row while the draft holds a picture it can make smaller, and
     * the message's size beside it: before → after once something is
     * smaller, the plain total while nothing is. Runs on every edit
     * (_scheduleAutosave), because deleting a picture from the body does not
     * render the strip.
     */
    _refreshImageSize() {
        this._refreshAttachmentSummary();

        if (false === this.hasImageSizeTarget) {
            return;
        }

        const row = this.imageSizeTarget;
        const inBody = new Set(this._bodyImages().map((image) => this._inlinePartId(image)).filter((id) => null !== id));
        const parts = this._imageParts();

        row.hidden = false === (parts.some((part) => false === part.inline || inBody.has(String(part.id))) || this._bodyDataImages().length > 0);

        if (true === row.hidden) {
            return;
        }

        const { now, before } = this._attachmentTotals();
        const label = row.querySelector('[data-image-size-total]');

        if (null !== label) {
            label.textContent = before > now
                ? this._t('imageSizeSaving', '%before% → %after%')
                    .replace('%before%', formatBytes(before))
                    .replace('%after%', formatBytes(now))
                : this._t('imageSizeTotal', '%s in all').replace('%s', formatBytes(now));
        }
    }

    /**
     * The message's attachments and pictures in bytes, now and before any of
     * them was made smaller: the chips, the uploaded pictures still in the
     * body, and a sealed body's data: pictures.
     */
    _attachmentTotals() {
        const inBody = new Set(this._bodyImages().map((image) => this._inlinePartId(image)).filter((id) => null !== id));
        const parts = true === this.hasImageSizeTarget ? this._imageParts() : [];
        const byId = new Map(parts.map((part) => [String(part.id), part]));
        let now = 0;
        let before = 0;

        this.element.querySelectorAll('[data-compose-part]').forEach((chip) => {
            const size = Number(chip.dataset.partSize) || 0;

            now += size;
            before += Number(byId.get(chip.dataset.composePart)?.original) || size;
        });
        parts.filter((part) => true === part.inline && inBody.has(String(part.id))).forEach((part) => {
            now += part.size;
            before += Number(part.original) || part.size;
        });
        this._bodyDataImages().forEach((image) => {
            const size = dataUriBytes(image.getAttribute('src') ?? '');

            now += size;
            before += dataUriBytes(image.dataset.plmailOriginal ?? '') || size;
        });

        return { now, before };
    }

    /**
     * The draft's stored pictures, as the strip lists them.
     *
     * Always a list. The template filters the draft's parts down to its
     * pictures, and Twig's filter keeps each part's key, so a draft whose
     * first attachment is not a picture (a PDF, then photos) encoded as an
     * object — {"1": …, "2": …} — and the first `.map()` on it threw inside
     * the row's targetConnected, which stopped the window's connect() before
     * the address fields were set up: To came up as a bare <select>.
     */
    _imageParts() {
        try {
            const parts = JSON.parse(this.imageSizeTarget.dataset.imageParts ?? '[]');

            return Array.isArray(parts) ? parts : Object.values(parts ?? {});
        } catch (_) {
            return [];
        }
    }

    _bodyImages() {
        // Not the blurred preview inside a picture's placeholder, which is
        // the placeholder's, not a picture of the message.
        return true === this.hasBodyTarget
            ? Array.from(this.bodyTarget.querySelectorAll('img')).filter((image) => null === image.closest('[data-image-placeholder]'))
            : [];
    }

    /** Pictures held in the body itself, which only a sealed draft has. */
    _bodyDataImages() {
        return this._bodyImages().filter((image) => SCALABLE_DATA_URI.test(image.getAttribute('src') ?? ''));
    }

    /** The part an uploaded picture in the body is served from, or null. */
    _inlinePartId(image) {
        if (null === image.getAttribute('data-cid')) {
            return null;
        }

        return (image.getAttribute('src') ?? '').match(/\/mail\/attachment\/(\d+)/)?.[1] ?? null;
    }

    // ── Picture edits (#515) ──────────────────────────────────────────

    /**
     * Resize, crop and rotate for the pictures in the body. The handles and
     * the bar are compose/image_editor.js; the edit itself is a recipe on the
     * <img> (compose/image_edit.js), and turning it into the bytes the mail
     * carries is this controller's, through the same path the Image size row
     * uses (#502): from the original, uploaded in place of the part's copy.
     *
     * The frame and the bar hang off the editor's parent, which is made the
     * positioned box for them in the template: inside the editor they would
     * be part of the message.
     */
    _connectImageEditor() {
        const host = this.bodyTarget.parentElement;

        if (null === host) {
            return;
        }

        this._appliedEdits = new Map();
        this._imageEditor = new InlineImageEditor({
            editor: this.bodyTarget,
            host,
            t: (key, fallback) => this._t(key, fallback),
            editable: (image) => this._editableImage(image),
            original: (image) => this._originalImage(image),
            changed: (image) => this._queueImageEdit(image),
            failed: (message) => this._setStatus(message, 'text-danger'),
            draftSize: () => (true === this.hasImageSizeTarget ? this.imageSizeTarget.dataset.size : null) ?? 'original',
        });

        // Undo and redo put an earlier or later <img> back, attributes and
        // all; the stored picture has to follow it.
        this._boundBodyHistory = (event) => this._bodyHistory(event);
        this.bodyTarget.addEventListener('input', this._boundBodyHistory);
    }

    /**
     * The person's own pictures: uploaded into this draft in a format a
     * browser can write back, or held in a sealed body as data:. Not a
     * picture in the quoted mail or the signature — those belong to someone
     * else's message or to the settings, and are not this draft's to cut.
     */
    _editableImage(image) {
        if (null !== image.closest(`[data-quoted], [data-quote-wrapped], ${HISTORY_QUOTE}, [data-pl-signature]`)) {
            return false;
        }

        if (true === SCALABLE_DATA_URI.test(image.dataset.plmailOriginal ?? image.getAttribute('src') ?? '')) {
            return true;
        }

        const part = this._partForImage(image);

        return null !== part && SCALABLE_TYPES.includes(part.type);
    }

    /** The picture as it came, for the crop dialog to show whole. */
    async _originalImage(image) {
        const source = image.dataset.plmailOriginal ?? image.getAttribute('src') ?? '';

        if (true === SCALABLE_DATA_URI.test(source)) {
            return (await fetch(source)).blob();
        }

        const part = this._partForImage(image);

        return null === part ? null : this._partOriginal(part);
    }

    _partForImage(image) {
        const id = this._inlinePartId(image);

        if (null === id || false === this.hasImageSizeTarget) {
            return null;
        }

        return this._imageParts().find((part) => String(part.id) === id) ?? null;
    }

    /** What the body says was done to a stored picture; nothing for one not in it. */
    _editsForPart(part) {
        const image = this._bodyImages().find((candidate) => String(part.id) === this._inlinePartId(candidate));

        return undefined === image ? noEdits() : readEdits(image);
    }

    /** The draft's Image size as a choice, for an edit made between two picks. */
    _currentImageChoice() {
        if (false === this.hasImageSizeTarget) {
            return ORIGINAL_CHOICE;
        }

        const row = this.imageSizeTarget;
        const size = row.dataset.size ?? 'original';

        if ('original' === size) {
            return ORIGINAL_CHOICE;
        }

        return this._imageChoice(size, Number(row.dataset.edge) || 0, Number(row.dataset.quality) || 85);
    }

    /** In the same line as the Image size row's passes: one picture written at a time. */
    _queueImageEdit(image) {
        this._imageSizeQueue = (this._imageSizeQueue ?? Promise.resolve())
            .then(() => this._applyImageEdit(image))
            .catch(() => {});

        return this._imageSizeQueue;
    }

    /**
     * Make one picture's bytes match its recipe, save the body that carries
     * the recipe, and bring the strip's sizes up to date.
     *
     * A picture that cannot be done is left as it was on the server, and the
     * status line says so; the recipe stays in the body, so the next size
     * picked or the next edit tries again.
     */
    async _applyImageEdit(image) {
        if (false === this.bodyTarget.contains(image)) {
            return;
        }

        const choice = this._currentImageChoice();

        // Only the width it is shown at changed: that is the body's alone, and
        // the bytes stay as they are (image_edit.js, "What changes the
        // bytes"). Saving the body is all there is to do. A picture never
        // written in this window counts as written with no edits, which is
        // what a fresh upload or an untouched picture in a reopened draft is.
        const original = image.dataset.plmailOriginal ?? image.getAttribute('src') ?? '';
        const key = true === SCALABLE_DATA_URI.test(original) ? original : this._inlinePartId(image);
        const signature = editSignature(readEdits(image));

        if (null !== key && (this._appliedEdits?.get(String(key)) ?? editSignature(noEdits())) === signature) {
            await this.saveDraft(null, { force: true, allowEmpty: true });
            this._imageEditor?.place();

            return;
        }

        this._setStatus(this._t('imageEditing', 'Editing picture…'), 'text-ink-faint');

        // The parts as the server has them now — whether this one is already
        // a smaller copy decides whether Full size has an original to put
        // back — rather than a list a slower request may have overwritten.
        await this._refreshImageStrip();

        try {
            if (true === SCALABLE_DATA_URI.test(original)) {
                await this._scaleDataImage(image, choice);
                this._appliedEdits?.set(original, signature);
            } else {
                const part = this._partForImage(image);

                if (null === part) {
                    return;
                }

                const edits = readEdits(image);

                await this._scalePart(part, choice, edits);
                this._appliedEdits?.set(String(part.id), editSignature(edits));
                this._reloadInlineImage(part.id);
            }
        } catch (_) {
            this._setStatus(this._t('imageEditFailed', 'The picture could not be edited'), 'text-danger');

            return;
        }

        await this.saveDraft(null, { force: true, allowEmpty: true });
        await this._refreshImageStrip();
        this._imageEditor?.place();
    }

    /**
     * The strip again, for the sizes an edit changed. The Image size route
     * answers with it; posting the choice already in force changes nothing
     * else.
     */
    async _refreshImageStrip() {
        const id = this._messageId();

        if (null === id || false === this.hasImageSizeTarget) {
            return;
        }

        const row = this.imageSizeTarget;
        const body = new FormData();

        body.append('size', row.dataset.size ?? 'original');

        if ('custom' === row.dataset.size) {
            body.append('edge', row.dataset.edge ?? '0');
            body.append('quality', row.dataset.quality ?? '85');
        }

        await this._renderAttachments(
            () => fetch(`/compose/image-size/${id}`, {
                method: 'POST',
                body,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': csrfToken() },
            }),
            this._t('imageEditFailed', 'The picture could not be edited'),
        );
    }

    /**
     * Ctrl+Z or Ctrl+Shift+Z brought back an <img> whose recipe is not the
     * one its part was last written with: write it again. A sealed body's
     * picture needs nothing — its bytes came back with the element — and is
     * saved by the ordinary autosave the same input event starts.
     */
    _bodyHistory(event) {
        if ('historyUndo' !== event.inputType && 'historyRedo' !== event.inputType) {
            return;
        }

        for (const image of this._bodyImages()) {
            const id = this._inlinePartId(image);

            if (null === id || false === this._appliedEdits.has(id)) {
                continue;
            }

            if (this._appliedEdits.get(id) !== editSignature(readEdits(image))) {
                this._queueImageEdit(image);
            }
        }
    }

    // ── Inline images ─────────────────────────────────────────────────

    openImagePicker() {
        if (true === this.hasImageInputTarget) {
            this.imageInputTarget.click();
        }
    }

    /** The hidden image input's own change event. */
    async uploadInlineImage(event) {
        const input = event.currentTarget;
        const files = Array.from(input.files ?? []);

        // Cleared early for the same reason uploadFiles() does it: the input
        // sits inside the form, and a file left on it rides along on every
        // later autosave.
        input.value = '';

        for (const file of files) {
            await this._placeImage(file);
        }
    }

    /**
     * A paste into the body: what the person copied, cleaned of the source
     * page's layout (see assets/compose/paste_markup.js).
     *
     * The clipboard holds the same selection several ways, and some apps add a
     * picture of it beside the HTML. That picture is not more content, it is a
     * flat rendering of the text, so it never wins over HTML that has text in
     * it (#807): pasting it turned a paragraph out of such an app into a
     * screenshot of the paragraph. The picture is used when it is all there is
     * — a screenshot, "Copy image" in a browser — and is then uploaded rather
     * than dropped in as a data: URI, which every autosave would post back as
     * base64 and turn a 2 KB draft into a 4 MB one.
     *
     * With no HTML at all the browser's own paste runs, and it already makes
     * plain text one line per line. Shift-paste is left alone too: it is the
     * browser's "paste as plain text", and the toolbar has the same for
     * phones, which have no Shift (compose--compose-toolbar#pastePlain).
     */
    _handleBodyPaste(event) {
        const html   = event.clipboardData?.getData('text/html') ?? '';
        const pasted = '' !== html ? cleanPastedMarkup(html) : null;

        if (true === pasted?.hasText) {
            event.preventDefault();
            this._insertPastedMarkup(pasted.html);

            return;
        }

        const files = Array.from(event.clipboardData?.files ?? [])
            .filter((file) => file.type.startsWith('image/'));

        if (files.length > 0) {
            event.preventDefault();
            this._placeImages(files);

            return;
        }

        if (null !== pasted) {
            event.preventDefault();
            this._insertPastedMarkup(pasted.html);
        }
    }

    /**
     * insertHTML rather than writing to the node: it keeps this a single
     * undoable step, so ctrl+z after a paste undoes the paste rather than the
     * last thing typed before it.
     */
    _insertPastedMarkup(html) {
        document.execCommand('insertHTML', false, html);
    }

    // ── Files dropped on the window (#857) ────────────────────────────

    _listenForDrops() {
        this._boundDragStart    = () => { this._ownDrag = true; };
        this._boundDragEnd      = () => { this._ownDrag = false; };
        this._boundFileDragOver = this._handleFileDragOver.bind(this);
        this._boundFileDrop     = this._handleFileDrop.bind(this);

        document.addEventListener('dragstart', this._boundDragStart);
        document.addEventListener('dragend',   this._boundDragEnd);
        // On the document, so that a pointer that has moved off the window is
        // noticed. dragleave is not used: it fires for every child crossed,
        // often without saying where the pointer went (see mail--dnd).
        document.addEventListener('dragover',  this._boundFileDragOver);
        this.element.addEventListener('drop',  this._boundFileDrop);
    }

    _stopListeningForDrops() {
        document.removeEventListener('dragstart', this._boundDragStart);
        document.removeEventListener('dragend',   this._boundDragEnd);
        document.removeEventListener('dragover',  this._boundFileDragOver);
        this.element.removeEventListener('drop',  this._boundFileDrop);
        clearTimeout(this._dropHintTimer);
    }

    _handleFileDragOver(event) {
        if (false === this.element.contains(event.target) || false === this._takesDrop(event)) {
            this._showDropHint(false);

            return;
        }

        // Without this the browser refuses the drop, or opens the file in
        // place of the page and the message being written with it.
        event.preventDefault();

        if (true === this._sending) {
            event.dataTransfer.dropEffect = 'none';
            this._showDropHint(false);

            return;
        }

        event.dataTransfer.dropEffect = 'copy';

        // Pictures over the text are about to go into the text, where the
        // caret already shows the spot; the hint would promise an attachment.
        const items = Array.from(event.dataTransfer.items ?? []).filter((item) => 'file' === item.kind);
        const allPictures = 0 < items.length && items.every((item) => item.type.startsWith('image/'));

        this._showDropHint(false === (allPictures && this._isOverText(event)));
    }

    /**
     * Pictures dropped on the text go into the text; everything else is
     * attached, pictures dropped beside the text included.
     */
    async _handleFileDrop(event) {
        this._showDropHint(false);

        if (false === this._takesDrop(event)) {
            return;
        }

        event.preventDefault();

        if (true === this._sending) {
            return;
        }

        const files    = this._droppedFiles(event.dataTransfer);
        const isInText = (file) => file.type.startsWith('image/') && this._isOverText(event);
        const pictures = files.filter(isInText);
        const others   = files.filter((file) => false === pictures.includes(file));

        if (0 === files.length) {
            this._setStatus(this._t('attachFailed', 'Could not attach'), 'text-danger');

            return;
        }

        if (0 < pictures.length) {
            // The caret follows the pointer on a drop, and the toolbar's saved
            // range is what the insertion uses — so record where this landed
            // before the upload's await gives focus away.
            this._toolbar()?._saveRange();

            await this._placeImages(pictures);
        }

        await this._attachFiles(others);
    }

    /**
     * Whether a drag carries files for this window. A picture dragged from
     * this page counts as a file to the browser too: over the text it is taken
     * as before, and beside it moving one is not asking for an attachment.
     */
    _takesDrop(event) {
        const carriesFiles = Array.from(event.dataTransfer?.types ?? []).includes('Files');

        return carriesFiles && (true !== this._ownDrag || this._isOverText(event));
    }

    _isOverText(event) {
        return this.hasBodyTarget && this.bodyTarget.contains(event.target);
    }

    /** The files of a drop, without folders: a browser lists those as files that cannot be read. */
    _droppedFiles(dataTransfer) {
        const folders = Array.from(dataTransfer.items ?? [])
            .filter((item) => 'file' === item.kind && true === item.webkitGetAsEntry?.()?.isDirectory)
            .map((item) => item.getAsFile()?.name);

        return Array.from(dataTransfer.files).filter((file) => false === folders.includes(file.name));
    }

    _showDropHint(shown) {
        clearTimeout(this._dropHintTimer);

        if (false === this.hasDropHintTarget) {
            return;
        }

        this.dropHintTarget.hidden = false === shown;

        // dragover repeats while the pointer is over the page, even at rest,
        // and simply stops when it leaves the browser. Firefox is the slowest
        // at one every 350ms.
        if (true === shown) {
            this._dropHintTimer = setTimeout(() => this._showDropHint(false), 600);
        }
    }

    async _placeImages(files) {
        for (const file of files) {
            await this._placeImage(file);
        }
    }

    /**
     * Upload one image and put it where the cursor is.
     *
     * The forced save is the same rule attachments follow: a part is a row
     * hanging off a Message, so the draft has to exist before there is
     * anything to hang it off.
     *
     * A placeholder stands at the caret from the start, with the upload's
     * progress on it, and the picture takes its place; before, nothing showed
     * until the upload was done. One from a service brings its own, already
     * half full from the download, and `from` is where the upload's share of
     * the ring starts.
     */
    async _placeImage(file, placeholder = null, from = 0) {
        if (file.size > this.maxAttachmentBytesValue) {
            this._toolbar()?.removeImagePlaceholder(placeholder);

            const limit = Math.round(this.maxAttachmentBytesValue / (1024 * 1024));

            this._setStatus(
                this._t('tooLarge', '%s is over %d MB')
                    .replace('%s', file.name)
                    .replace('%d', String(limit)),
                'text-danger',
            );

            return;
        }

        // A sealed draft keeps its pictures inside itself, as data: URIs:
        // uploaded, they would sit on the server readable. The browser turns
        // them into parts of the message when it builds it.
        if (true === this._encryption()?.isSealing()) {
            const url = await new Promise((resolve) => {
                const reader = new FileReader();

                reader.onload = () => resolve(String(reader.result));
                reader.onerror = () => resolve(null);
                reader.readAsDataURL(file);
            });

            if (null === url) {
                this._toolbar()?.removeImagePlaceholder(placeholder);
            } else {
                await this._toolbar()?.insertInlineImage({ url }, placeholder);
                this._refreshImageSize();
                await this.saveDraft(null, { force: true, allowEmpty: true });
                await this._scaleNewImages();
            }

            return;
        }

        const uploading = this._t('uploading', 'Uploading…');

        placeholder ??= this._toolbar()?.insertImagePlaceholder() ?? null;
        this._setPlaceholderProgress(placeholder, from, uploading);

        // A picture from the disk is measured here; one from a service was
        // sized by its first bytes on the way down, unless they did not say.
        if (null !== placeholder && false === ('sized' in placeholder.dataset)) {
            this._sizePlaceholder(placeholder, await this._measureImage(file));
        }

        this._toolbar()?.previewInPlaceholder(placeholder, file);

        await this.saveDraft(null, { force: true, allowEmpty: true });

        const id = this._messageId();
        const failure = this._t('imageFailed', 'Could not insert the image');

        if (null === id) {
            this._toolbar()?.removeImagePlaceholder(placeholder);
            this._setStatus(failure, 'text-danger');

            return;
        }

        const body = new FormData();
        body.append('file', file);

        this._setStatus(uploading, 'text-ink-faint');

        // XMLHttpRequest rather than fetch(): fetch cannot report how much of
        // a request body has gone out, and that is the number the placeholder
        // is there to show.
        const { status, payload } = await this._postWithProgress(
            `/compose/inline-image/${id}`,
            body,
            {
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token': csrfToken(),
                'Accept': 'application/json',
            },
            (share) => this._setPlaceholderProgress(placeholder, from + share * (1 - from), uploading),
        );

        // Anything that is not our JSON — a proxy's error page, a request PHP
        // discarded whole for exceeding post_max_size — is a failure we cannot
        // explain, and a parser's complaint is not an explanation to show
        // anybody.
        if (false === (status >= 200 && status < 300) || 'string' !== typeof payload?.url) {
            this._toolbar()?.removeImagePlaceholder(placeholder);
            this._setStatus(payload?.error ?? failure, 'text-danger');

            return;
        }

        await this._toolbar()?.insertInlineImage(payload, placeholder);

        // The strip is not rendered again for a picture in the body, so the
        // Image size row learns of the new part here (#502). Before the save
        // below, not after it: the picture is on screen from this line on,
        // and a click on it straight away is a click the picture tools
        // (#515) must know the part for.
        const scalable = true === this.hasImageSizeTarget && SCALABLE_TYPES.includes(file.type);

        if (true === scalable) {
            const parts = this._imageParts();

            parts.push({ id: payload.id, inline: true, sealed: false, scaled: false, size: file.size, type: file.type, name: file.name });
            this.imageSizeTarget.dataset.imageParts = JSON.stringify(parts);
            this._refreshImageSize();
        }

        // Saved straight away rather than left to the debounced autosave. The
        // part row already exists; if the body that references it does not, a
        // window closed in the next two seconds leaves a draft with an orphan
        // image in it and no picture.
        await this.saveDraft(null, { force: true, allowEmpty: true });

        // And scaled to the size already picked.
        if (true === scalable) {
            await this._scaleNewImages();
        }
    }

    /**
     * POST a form, reporting the share of the body sent so far.
     *
     * Resolves with the status and the JSON answer (null when it was not
     * JSON), and with status 0 when the request never got an answer, so the
     * caller has one failure path rather than a rejection besides.
     */
    _postWithProgress(url, body, headers, onProgress) {
        return new Promise((resolve) => {
            const xhr = new XMLHttpRequest();

            xhr.open('POST', url);
            Object.entries(headers).forEach(([name, value]) => xhr.setRequestHeader(name, value));

            xhr.upload.addEventListener('progress', (event) => {
                if (true === event.lengthComputable && event.total > 0) {
                    onProgress(event.loaded / event.total);
                }
            });

            xhr.addEventListener('load', () => {
                let payload = null;

                try {
                    payload = JSON.parse(xhr.responseText);
                } catch (_) {
                    payload = null;
                }

                resolve({ status: xhr.status, payload });
            });
            xhr.addEventListener('error', () => resolve({ status: 0, payload: null }));
            xhr.addEventListener('abort', () => resolve({ status: 0, payload: null }));

            xhr.send(body);
        });
    }

    /**
     * The toolbar controller on this same window — it owns the editor's saved
     * selection, so every caret operation goes through it rather than being
     * written twice.
     */
    _toolbar() {
        return this.application.getControllerForElementAndIdentifier(
            this.element,
            'compose--compose-toolbar',
        );
    }

    // ── Cc / Bcc ──────────────────────────────────────────────────────

    showCc() {
        this._revealFields();
        this.ccFieldTarget.classList.remove('hidden');
        if (this.hasCcBtnTarget) {
            this.ccBtnTarget.classList.add('hidden');
        }
    }

    showBcc() {
        this._revealFields();
        this.bccFieldTarget.classList.remove('hidden');
        if (this.hasBccBtnTarget) {
            this.bccBtnTarget.classList.add('hidden');
        }
    }

    /**
     * Open the Reply-To row (#1237) and put the cursor in it: the word on
     * the From line is only ever clicked to type an address there.
     */
    showReplyTo() {
        this._revealFields();
        this._setReplyToOpen(true);
        this._tomSelectFor(this.replyToFieldTarget.querySelector('.ts-wrapper'))?.focus();
    }
    // ── Helpers ───────────────────────────────────────────────────────

    _updateTitle(value) {
        if (this.hasTitleTarget) {
            this.titleTarget.textContent = value.trim() || this._t('newMessage', 'New Message');
        }
    }

    _ensureEntry(collection) {
        if (!collection || collection.children.length > 0) { return; }

        const index     = collection.dataset.index ?? 0;
        const prototype = collection.dataset.prototype
            .replace(/__cc__|__bcc__|__to__/g, index);

        collection.dataset.index = parseInt(index) + 1;
        collection.insertAdjacentHTML('beforeend', prototype);
        collection.querySelector('input')?.focus();
    }
}

/**
 * The formats a draft's pictures can be sent smaller in (#502): what every
 * browser decodes and encodes again as itself. The same list as
 * DraftAttachmentService::SCALABLE, which is the server's half of the rule.
 */
const SCALABLE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

const SCALABLE_DATA_URI = /^data:image\/(jpeg|png|webp)[;,]/i;

/**
 * Bits per pixel of a typical photo saved as JPEG at a quality, for the
 * Adjust panel's estimate: rule-of-thumb values for camera photos,
 * interpolated between, not a measurement of any one encoder. Used only as a
 * ceiling on the photo's own rate (see _estimate()).
 */
const BITS_PER_PIXEL = [[40, 0.85], [50, 1.0], [60, 1.2], [70, 1.5], [80, 1.9], [85, 2.2], [90, 2.6], [95, 3.2], [100, 4.5]];

function bitsPerPixel(quality) {
    for (let i = 1; i < BITS_PER_PIXEL.length; i++) {
        const [q1, b1] = BITS_PER_PIXEL[i - 1];
        const [q2, b2] = BITS_PER_PIXEL[i];

        if (quality <= q2) {
            return b1 + (b2 - b1) * (Math.max(q1, quality) - q1) / (q2 - q1);
        }
    }

    return BITS_PER_PIXEL[BITS_PER_PIXEL.length - 1][1];
}

/** The bytes a data: URI's base64 stands for. */
function dataUriBytes(src) {
    const comma = src.indexOf(',');

    return comma < 0 ? 0 : Math.floor((src.length - comma - 1) * 3 / 4);
}

/** A size the way the attachment chips print one: KB below a megabyte, MB with one decimal above. */
function formatBytes(bytes) {
    const kb = bytes / 1024;

    return kb >= 1024 ? `${(kb / 1024).toFixed(1)} MB` : `${Math.round(kb)} KB`;
}

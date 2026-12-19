/* stimulusFetch: 'lazy' */
import { Controller } from "@hotwired/stimulus";
import { keyring } from "../../crypto/keyring.js";
import { showToast } from "../../toast.js";

/**
 * A shared mailbox's key on its access page in Admin → Mailboxes (#1032).
 *
 * The admin's browser does the work: it makes or brings in a key and wraps it
 * for every holder, or hands copies it holds to whoever is still waiting. Each
 * of those first opens the admin's keyring — asking for the password once if
 * this session has not — and then reads who is waiting from the server, since
 * opening may have made the admin's own receiving key.
 *
 * After a grant (handOver value) the waiting copies are handed over at once,
 * in the same action: nothing is left for a background session, which on most
 * sessions would find the keyring locked. The same element, without a page
 * around it, follows the user and group editors' answers: there the state URL
 * covers every mailbox, and nothing is asked unless something is waiting.
 *
 * Values:
 *   stateUrl    — GET: addresses, holders with receiving keys, pending copies
 *   createUrl   — POST: a new or imported key
 *   handOverUrl — POST: copies for people waiting
 *   refreshUrl  — the access page, reloaded into the modal afterwards (optional)
 *   handOver    — hand over now (the page answers a grant)
 *   remove      — take the element away afterwards (the editors' stream)
 *   messages    — translated: locked, failed, wrongPassphrase, hardwareKey
 */
export default class extends Controller {
    static targets = ["status", "armored", "passphrase"];

    static values = {
        stateUrl: String,
        createUrl: String,
        handOverUrl: String,
        refreshUrl: String,
        handOver: Boolean,
        remove: Boolean,
        messages: Object,
    };

    connect() {
        if (true === this.handOverValue) {
            this.handOverValue = false;
            this.handOverNow().finally(() => {
                if (true === this.removeValue) {
                    this.element.remove();
                }
            });
        }
    }

    async handOverNow() {
        // Asked only when something is waiting: an editor answer with nothing
        // to hand over must not open a password dialog.
        const before = await this.#state().catch(() => null);

        if (null === before || 0 === before.pending.length) {
            return;
        }

        await this.#run(async (ring, state) => {
            if (0 < state.pending.length) {
                await ring.handOverMailboxKeys(this.handOverUrlValue, state.pending);
            }
        });
    }

    async make() {
        await this.#run((ring, state) => ring.makeMailboxKey({ url: this.createUrlValue, addresses: state.addresses, holders: state.holders }));
    }

    async import(event) {
        event.preventDefault();

        const armored = this.hasArmoredTarget ? this.armoredTarget.value.trim() : "";

        if ("" === armored) {
            return;
        }

        await this.#run((ring, state) => ring.makeMailboxKey(
            { url: this.createUrlValue, addresses: state.addresses, holders: state.holders },
            { armored, passphrase: this.hasPassphraseTarget ? this.passphraseTarget.value : "" },
        ));
    }

    // ── Private ─────────────────────────────────────────────────────────────

    async #run(work) {
        const ring = keyring({});
        const opened = await ring.requireOpen().catch(() => ({ status: "broken" }));

        if ("open" !== opened.status) {
            this.#say(this.messagesValue.locked);

            return;
        }

        this.element.setAttribute("aria-busy", "true");

        try {
            await work(ring, await this.#state());
            this.#refresh();
        } catch (error) {
            const message = {
                wrong_passphrase: this.messagesValue.wrongPassphrase,
                hardware_key: this.messagesValue.hardwareKey,
            }[error?.message] ?? this.messagesValue.failed;

            console.warn("Mailbox key:", error);
            this.#say(message);
        } finally {
            this.element.removeAttribute("aria-busy");
        }
    }

    async #state() {
        const response = await fetch(this.stateUrlValue, { headers: { Accept: "application/json" } });

        if (false === response.ok) {
            throw new Error("state");
        }

        return response.json();
    }

    #refresh() {
        const frame = this.element.closest("turbo-frame");

        if (null !== frame && "" !== this.refreshUrlValue) {
            frame.src = this.refreshUrlValue;
        }
    }

    #say(message) {
        if (false === this.hasStatusTarget) {
            showToast(message, { type: "error" });

            return;
        }

        this.statusTarget.textContent = message ?? "";
        this.statusTarget.hidden = false;
    }
}

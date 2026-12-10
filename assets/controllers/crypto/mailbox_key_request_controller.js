/* stimulusFetch: 'lazy' */
import { Controller } from "@hotwired/stimulus";
import { keyring } from "../../crypto/keyring.js";
import { showToast } from "../../toast.js";

/**
 * The owner's prompt to hand a shared mailbox's key over (#1032) — see
 * templates/crypto/_mailbox_key_request.html.twig.
 *
 * Shown when the keyring's state lists requests, unless put away in this tab.
 * The state is the one the keyring boot loads on every page (ensure() is shared,
 * so asking again costs nothing). Handing over opens the keyring (asking once
 * if the session has not) and adopts every requested mailbox's key; the
 * server re-reads who is waiting, so a request that went away meanwhile is
 * simply skipped.
 */
const LATER = "plmail.mailbox-key-request.later";

export default class extends Controller {
    static targets = ["status", "body"];

    static values = { messages: Object };

    async connect() {
        try {
            if (null !== sessionStorage.getItem(LATER)) {
                return;
            }
        } catch {
            // Without sessionStorage it shows on every page, which is still right.
        }

        const ring = keyring({});

        await ring.ensure().catch(() => null);

        const requests = ring.state?.mailboxKeyRequests ?? [];

        if (0 === requests.length || false === this.element.isConnected) {
            return;
        }

        const message = 1 === requests.length ? this.messagesValue.one : this.messagesValue.many;

        this.bodyTarget.textContent = message.replace("%mailboxes%", requests.map((request) => request.address).join(", "));
        this.element.hidden = false;
    }

    later() {
        try {
            sessionStorage.setItem(LATER, "1");
        } catch {
            // Hidden for this page only.
        }

        this.element.hidden = true;
    }

    async handOver() {
        const ring = keyring({});
        const opened = await ring.requireOpen().catch(() => ({ status: "broken" }));

        if ("open" !== opened.status) {
            this.#say(this.messagesValue.locked);

            return;
        }

        this.element.setAttribute("aria-busy", "true");

        try {
            await ring.refresh();

            for (const request of [...(ring.state.mailboxKeyRequests ?? [])]) {
                await ring.adoptMailboxKey(request);
            }

            this.element.remove();
            showToast(this.messagesValue.done, { type: "success" });
        } catch (error) {
            console.warn("Mailbox key:", error);
            this.#say(this.messagesValue.failed);
        } finally {
            this.element.removeAttribute("aria-busy");
        }
    }

    #say(message) {
        this.statusTarget.textContent = message ?? "";
        this.statusTarget.hidden = false;
    }
}

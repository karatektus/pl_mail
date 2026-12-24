import { Controller } from "@hotwired/stimulus";
import { jsonCsrfHeaders } from "../../csrf.js";

/**
 * The beat of an open shared-mailbox conversation (#1052).
 *
 * Every `interval` ms while the tab is visible it tells the server this person
 * is reading the conversation — or replying, while a composer for it is open
 * anywhere on the page. ConversationPresence keeps each beat a little longer
 * than two intervals, so a tab put away or a lid closed runs out on its own.
 * Leaving says so at once.
 *
 * The leave waits a moment: the conversation is often drawn again in place (a
 * status change, a stream), which disconnects this controller and connects a
 * new one for the same conversation, and a "left" overtaking the next beat
 * would hide this person from the others until the beat after.
 */

/** Conversations with a connected beat, by id, counted. */
const connected = new Map();

const LEAVE_GRACE_MS = 600;

export default class extends Controller {
    static values = {
        url: String,
        thread: Number,
        interval: { type: Number, default: 10000 },
    };

    connect() {
        connected.set(this.threadValue, (connected.get(this.threadValue) ?? 0) + 1);

        this.state = null;
        this.onVisibility = () => { if (!document.hidden) this.#beat(true); };
        this.onFrameLoad = () => this.#beat(false);
        this.onPageHide = () => this.#send("left", true);

        document.addEventListener("visibilitychange", this.onVisibility);
        document.addEventListener("turbo:frame-load", this.onFrameLoad);
        window.addEventListener("pagehide", this.onPageHide);

        this.timer = setInterval(() => this.#beat(true), this.intervalValue);
        this.#beat(true);
    }

    disconnect() {
        clearInterval(this.timer);
        document.removeEventListener("visibilitychange", this.onVisibility);
        document.removeEventListener("turbo:frame-load", this.onFrameLoad);
        window.removeEventListener("pagehide", this.onPageHide);

        const thread = this.threadValue;
        const left = (connected.get(thread) ?? 1) - 1;

        if (left > 0) {
            connected.set(thread, left);
        } else {
            connected.delete(thread);
        }

        setTimeout(() => {
            if (!connected.has(thread)) this.#send("left", true);
        }, LEAVE_GRACE_MS);
    }

    /** `always`: beat even if nothing changed, to keep the entry alive. */
    #beat(always) {
        if (document.hidden) return;

        const state = document.querySelector(`[data-compose--compose-thread-value="${this.threadValue}"]`) ? "replying" : "reading";

        if (!always && state === this.state) return;

        this.state = state;
        this.#send(state, false);
    }

    #send(state, keepalive) {
        fetch(this.urlValue, {
            method: "POST",
            headers: jsonCsrfHeaders(),
            body: JSON.stringify({ state }),
            keepalive,
            credentials: "same-origin",
        }).catch(() => {});
    }
}

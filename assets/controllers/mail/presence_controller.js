import { Controller } from "@hotwired/stimulus";

/**
 * Who else is reading or replying to a shared mailbox's conversation (#1052),
 * kept current on the page: the chips on list rows
 * (`[data-row-presence-slot]`) and the bar in an open conversation
 * (`[data-thread-presence-slot]`).
 *
 * The server draws what it knew when it rendered; Mercure says when that
 * changes (`presence.changed`, from ConversationPresence), and an entry that
 * is not beaten again runs out at its `until`. Every few seconds the slots on
 * the page are read back — rows redrawn by a stream or a list change carry the
 * server's newer view — and drawn again from what is known.
 *
 * Names reach the DOM as text only.
 */

const SWEEP_MS = 5000;
/** How long a "left" outweighs an older drawing of the same person. */
const GONE_MS = 30000;

const CHIP_CLASS = "shrink-0 inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full text-[11px] font-medium whitespace-nowrap bg-success/10 text-success";
const CHIP_DOT = "w-1.5 h-1.5 rounded-full bg-current motion-safe:animate-pulse";
const BAR_CLASS = "flex items-center gap-2.5 mb-5 px-3 py-2.5 rounded-lg bg-success/10 text-sm text-success";
const BAR_DOT = "w-2 h-2 rounded-full bg-current motion-safe:animate-pulse";

export default class extends Controller {
    connect() {
        /** @type {Map<string, {thread: number, user: number, state: string, name: string, until: number}>} */
        this.entries = new Map();
        /** @type {Map<string, number>} key => when it was left */
        this.gone = new Map();

        this.onChanged = (event) => this.#apply(event.detail ?? {});
        document.addEventListener("core--mercure:presence-changed", this.onChanged);
        this.timer = setInterval(() => this.#sweep(), SWEEP_MS);
    }

    disconnect() {
        document.removeEventListener("core--mercure:presence-changed", this.onChanged);
        clearInterval(this.timer);
    }

    #apply(detail) {
        const thread = Number(detail.thread);
        const user = Number(detail.user);

        if (!thread || !user) return;

        const key = `${thread}:${user}`;

        this.#absorb(thread);

        if (detail.state === "left") {
            this.entries.delete(key);
            this.gone.set(key, Date.now());
        } else {
            this.gone.delete(key);
            this.entries.set(key, { thread, user, state: String(detail.state), name: String(detail.name ?? ""), until: Number(detail.until) });
        }

        this.#render(thread);
    }

    #sweep() {
        const now = Date.now();

        for (const [key, at] of this.gone) {
            if (now - at > GONE_MS) this.gone.delete(key);
        }

        const threads = new Set();

        document.querySelectorAll("[data-row-presence-slot], [data-thread-presence-slot]").forEach((slot) => {
            threads.add(Number(slot.dataset.rowPresenceSlot ?? slot.dataset.threadPresenceSlot));
        });

        for (const entry of this.entries.values()) threads.add(entry.thread);

        for (const thread of threads) {
            this.#absorb(thread);
            this.#render(thread);
        }
    }

    /** Take in what the server drew for this conversation and is not known here. */
    #absorb(thread) {
        document.querySelectorAll(`[data-row-presence-slot="${thread}"] [data-presence], [data-thread-presence-slot="${thread}"] [data-presence]`).forEach((el) => {
            const user = Number(el.dataset.presence);
            const key = `${thread}:${user}`;

            if (this.entries.has(key) || this.gone.has(key)) return;

            this.entries.set(key, { thread, user, state: el.dataset.presenceState, name: el.dataset.presenceName ?? "", until: Number(el.dataset.presenceUntil) });
        });
    }

    #render(thread) {
        const now = Date.now();
        const present = [];

        for (const [key, entry] of this.entries) {
            if (entry.until <= now) {
                this.entries.delete(key);
                continue;
            }

            if (entry.thread === thread) present.push(entry);
        }

        const signature = present.map((e) => `${e.user}:${e.state}:${e.name}`).sort().join("|");

        document.querySelectorAll(`[data-row-presence-slot="${thread}"]`).forEach((slot) => {
            this.#fill(slot, present, signature, "chip");
        });
        document.querySelectorAll(`[data-thread-presence-slot="${thread}"]`).forEach((slot) => {
            this.#fill(slot, present, signature, "bar");
        });
    }

    #fill(slot, present, signature, kind) {
        if (slot.dataset.presenceSignature === signature) {
            // Same people in the same state: leave the nodes alone.
            return;
        }

        slot.dataset.presenceSignature = signature;
        slot.replaceChildren(...present.map((entry) => this.#element(entry, kind)));
    }

    #element(entry, kind) {
        const el = document.createElement(kind === "chip" ? "span" : "div");
        el.className = kind === "chip" ? CHIP_CLASS : BAR_CLASS;
        el.dataset.presence = String(entry.user);
        el.dataset.presenceState = entry.state;
        el.dataset.presenceName = entry.name;
        el.dataset.presenceUntil = String(entry.until);

        const dot = document.createElement("span");
        dot.className = kind === "chip" ? CHIP_DOT : BAR_DOT;
        dot.setAttribute("aria-hidden", "true");

        const text = document.createElement("span");
        text.textContent = this.#words(`${entry.state}${kind === "chip" ? "Chip" : "Bar"}`).replace("%name%", entry.name);

        el.append(dot, text);

        return el;
    }

    #words(name) {
        const strings = document.getElementById("presence-strings")?.dataset ?? {};

        return strings[name] ?? "%name%";
    }
}

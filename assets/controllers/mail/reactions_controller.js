import { Controller } from "@hotwired/stimulus";
import { jsonCsrfHeaders } from "../../csrf.js";
import { requestFailed } from "../../request_errors.js";

/**
 * Sending a reaction from under a message (#1151).
 *
 * Only on the page for somebody who switched sending reactions on, and only
 * under a message the server said may be reacted to — see
 * mail/reaction/_reactions.html.twig, which leaves this controller off
 * otherwise. The server decides everything else: it refuses what the policy
 * refuses and answers with the message's chips redrawn.
 *
 * Values:
 *   url         — POST /message/{id}/react
 *   locale      — the emoji picker's locale  ┐ from _partials/_emoji_picker,
 *   dataSource  — its vendored emoji data    │ the same values the composer's
 *   i18n        — its labels, translated     ┘ picker is given
 *
 * Targets:
 *   quick  — the row of six common emoji and the "more" button
 *   panel  — where the full picker is built on first use
 *
 * Routes used:
 *   POST url  {"emoji": "❤️"} → a Turbo Stream replacing #message_reactions_{id}
 */
export default class extends Controller {
    static targets = ["quick", "panel"];

    static values = {
        url:        String,
        locale:     { type: String, default: "en" },
        dataSource: String,
        i18n:       { type: Object, default: {} },
    };

    connect() {
        this._sending = false;
        this._picker  = null;
    }

    /** A chip or a quick emoji: `data-mail--reactions-emoji-param`. */
    pick(event) {
        const { emoji } = event.params;

        if (typeof emoji === "string" && emoji !== "") {
            this.#send(emoji);
        }
    }

    /**
     * The full set, in place of the quick row. Imported here rather than at
     * the top of the file: the component and its data are only fetched by
     * somebody who wanted more than the six.
     */
    async more() {
        if (false === this.hasPanelTarget) {
            return;
        }

        if (null === this._picker) {
            await import("emoji-picker-element");

            const picker = document.createElement("emoji-picker");

            picker.setAttribute("locale", this.localeValue);

            if (this.dataSourceValue !== "") {
                picker.setAttribute("data-source", this.dataSourceValue);
            }

            if (Object.keys(this.i18nValue).length > 0) {
                picker.i18n = this.i18nValue;
            }

            // `unicode` carries the skin tone that was picked; the base
            // emoji's own field would drop it.
            picker.addEventListener("emoji-click", (event) => {
                const emoji = event.detail?.unicode;

                if (undefined !== emoji) {
                    this.#send(emoji);
                }
            });

            this.panelTarget.appendChild(picker);
            this._picker = picker;
        }

        this.quickTarget.hidden = true;
        this.panelTarget.hidden = false;
    }

    /** Back to the quick row when the menu closes, so it opens on it next time. */
    reset() {
        if (this.hasQuickTarget) {
            this.quickTarget.hidden = false;
        }

        if (this.hasPanelTarget) {
            this.panelTarget.hidden = true;
        }
    }

    // ── Private ───────────────────────────────────────────────────────────

    /**
     * One at a time: a double click would otherwise send two reactions, and
     * each is a mail in everybody's inbox.
     */
    async #send(emoji) {
        if (this._sending) {
            return;
        }

        this._sending = true;

        let response;

        try {
            response = await fetch(this.urlValue, {
                method:  "POST",
                headers: jsonCsrfHeaders({ Accept: "text/vnd.turbo-stream.html" }),
                body:    JSON.stringify({ emoji }),
            });
        } catch {
            requestFailed(null);
            this._sending = false;

            return;
        }

        if (requestFailed(response)) {
            this._sending = false;

            return;
        }

        // Replaces this element, and this controller with it.
        Turbo.renderStreamMessage(await response.text());
    }
}

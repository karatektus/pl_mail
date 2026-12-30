/* stimulusFetch: 'lazy' */
import { Controller } from "@hotwired/stimulus";
import * as Turbo from "@hotwired/turbo";
import { cssBrief } from "../../css_brief.js";
import { jsonCsrfHeaders } from "../../csrf.js";
import { requestFailed } from "../../request_errors.js";
import { showToast } from "../../toast.js";

/**
 * Settings → Custom CSS (#1304): saves the field, and copies what an AI needs
 * to write it.
 */
export default class extends Controller {
    static targets = ["css", "error", "fallback", "brief"];

    static values = {
        saveUrl: String,
        inboxUrl: String,
        rowsUrl: String,
        version: String,
        look: Object,
        default: String,
        savedText: String,
        copiedText: String,
    };

    async save() {
        this.#problem("");

        let response;

        try {
            response = await fetch(this.saveUrlValue, {
                method: "POST",
                headers: jsonCsrfHeaders(),
                body: JSON.stringify({ css: this.cssTarget.value }),
            });
        } catch {
            requestFailed(null);

            return;
        }

        // 422 is about the CSS, so it is said beside the CSS.
        if (response.status === 422) {
            this.#problem((await response.json()).error);

            return;
        }

        if (requestFailed(response)) {
            return;
        }

        // Pages kept from before would show the old CSS for a moment.
        Turbo.cache.clear();
        showToast(this.savedTextValue, { type: "success" });
    }

    /** Into the field only: nothing changes until it is saved. */
    insertDefault() {
        this.cssTarget.value = this.defaultValue;
        this.cssTarget.focus();
    }

    async copyForAi() {
        const brief = this.#brief();

        try {
            // The promise goes INTO the clipboard item: Safari only allows a
            // write that starts inside the click, before the pages are here.
            await navigator.clipboard.write([
                new ClipboardItem({ "text/plain": brief.then((text) => new Blob([text], { type: "text/plain" })) }),
            ]);
            showToast(this.copiedTextValue, { type: "success" });
        } catch {
            try {
                this.briefTarget.value = await brief;
            } catch {
                requestFailed(null);

                return;
            }

            this.fallbackTarget.hidden = false;
            this.briefTarget.select();
        }
    }

    async #brief() {
        const [inbox, rows] = await Promise.all([this.#page(this.inboxUrlValue), this.#page(this.rowsUrlValue)]);

        return cssBrief({
            version: this.versionValue,
            look: this.lookValue,
            css: this.cssTarget.value,
            inbox,
            rows,
        });
    }

    async #page(url) {
        const response = await fetch(url, { headers: { Accept: "text/html" } });

        if (!response.ok) {
            throw new Error(`${url} answered ${response.status}`);
        }

        return new DOMParser().parseFromString(await response.text(), "text/html");
    }

    #problem(text) {
        this.errorTarget.textContent = text;
        this.errorTarget.hidden = text === "";
    }
}

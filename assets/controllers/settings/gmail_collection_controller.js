/* stimulusFetch: 'lazy' */
import { Controller } from "@hotwired/stimulus";

/**
 * Words the Gmail question on the account form (#842) to fit the address typed
 * above it: at a connected Gmail account's address, whether this account gets
 * its mail; at any other, whether Gmail gets this one's. The answers follow.
 *
 * Addresses are compared as GmailAddressFilter::normalise() does.
 *
 * Values:
 *   addresses — the connected Gmail accounts' addresses
 *   words     — the questions and answers, with {address} and {account} where
 *               those are named, and the accounts' names by "id" and their id
 */
export default class extends Controller {
    static values = { addresses: Array, words: Object };

    #form = null;
    #onInput = () => this.#word();

    connect() {
        this.#form = this.element.closest("form");
        this.#form?.addEventListener("input", this.#onInput);
        this.#word();
    }

    disconnect() {
        this.#form?.removeEventListener("input", this.#onInput);
    }

    // ── Private ───────────────────────────────────────────────────────────

    #word() {
        const words = this.wordsValue;
        const typed = (this.#form?.querySelector('input[name$="[email]"]')?.value ?? "").trim();
        const same = this.addressesValue.some((known) => this.#normalise(known) === this.#normalise(typed));
        const question = same ? words.questionSame : typed === "" ? words.questionBlank : words.questionOther;

        this.element.querySelector("label").textContent = question.replace("{address}", typed);

        for (const option of this.element.querySelector("select").options) {
            this.#answer(option, option.value === ""
                ? (same ? words.noSame : words.noOther)
                : (same ? words.yesSame : words.yesOther).replace("{account}", words.accounts[`id${option.value}`] ?? ""));
        }
    }

    /** Tom Select draws from its own copy of the options once it has taken the select over. */
    #answer(option, text) {
        if (option.textContent === text) {
            return;
        }

        const value = option.value;
        const enhanced = option.closest("select").tomselect;

        option.textContent = text;

        if (enhanced?.options[value]) {
            enhanced.updateOption(value, { ...enhanced.options[value], text });
        }
    }

    #normalise(address) {
        const [local, domain = ""] = address.trim().toLowerCase().split("@");
        const host = domain === "googlemail.com" ? "gmail.com" : domain;

        return `${local.replace(/\+.*$/, "").replaceAll(".", "")}@${host}`;
    }
}

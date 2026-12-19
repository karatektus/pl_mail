import { Controller } from "@hotwired/stimulus"
import TomSelect from "tom-select"

/**
 * A <select multiple> as a search field that turns each pick into a chip
 * (#979): a group's members, a person's groups.
 *
 * The choices are all in the page, as <option>s, so nothing is fetched: the
 * install this is for has a few dozen people, and a request per keystroke would
 * be slower than filtering the list it already has. An option may carry
 * `data-data='{"email": "…"}'`, which Tom Select reads into the option, and a
 * person's row then shows their address under their name, as compose's
 * suggestions do.
 *
 * The native select stays the source of truth and submits with the form, as
 * with ui--select; with JS off it is an ordinary list box. The rows and chips
 * borrow compose's classes (ts-option-row, ts-item-label), so every chip field
 * looks the same, and the panel is anchored to <body> with ui--select's
 * floating class, because the modal it opens in clips.
 */
export default class extends Controller {
    static values = {
        /** {noResults} — translated in Twig. */
        i18n: { type: Object, default: {} },
    }

    connect() {
        if (!(this.element instanceof HTMLSelectElement) || !this.element.multiple) return

        this.element.tomselect?.destroy()

        this.tom = new TomSelect(this.element, {
            plugins: this.element.disabled ? [] : ["remove_button"],
            create: false,
            persist: false,
            hideSelected: true,
            closeAfterSelect: true,
            openOnFocus: true,
            maxOptions: null,
            // The dataset key of `data-data`, which Tom Select ignores unless
            // it is named.
            dataAttr: "data",
            searchField: ["text", "email"],
            dropdownParent: "body",
            render: {
                option: (data, escape) => {
                    if (!data.email) {
                        return `<div>${escape(data.text)}</div>`
                    }

                    const initials = String(data.text).split(/\s+/).map((word) => word[0] ?? "").slice(0, 2).join("")

                    return '<div><div class="ts-option-row">'
                        + `<span class="ts-option-avatar">${escape(initials.toUpperCase())}</span>`
                        + '<span class="ts-option-text">'
                        + `<span class="ts-option-name">${escape(data.text)}</span>`
                        + `<span class="ts-option-email">${escape(data.email)}</span>`
                        + "</span></div></div>"
                },
                item: (data, escape) => `<div${data.email ? ` title="${escape(data.email)}"` : ""}><span class="ts-item-label">${escape(data.text)}</span></div>`,
                no_results: () => {
                    const div = document.createElement("div")
                    div.className = "ts-no-results"
                    div.textContent = this.i18nValue.noResults ?? ""

                    return div
                },
            },
            onInitialize() {
                this.dropdown.classList.add("ts-dropdown-floating")
            },
            onDropdownOpen: () => this.#place(),
            onType: () => this.#place(),
            onItemAdd: () => {
                this.tom.setTextboxValue("")
                this.tom.refreshOptions(false)
            },
        })

        this.teardown = this.teardown.bind(this)
        document.addEventListener("turbo:before-cache", this.teardown)
    }

    disconnect() {
        document.removeEventListener("turbo:before-cache", this.teardown)
        this.teardown()
    }

    teardown() {
        this.tom?.destroy()
        this.tom = null
    }

    /** Below the control, or above it when there is more room there. */
    #place() {
        if (!this.tom?.isOpen) return

        const panel = this.tom.dropdown
        const content = panel.querySelector(".ts-dropdown-content")
        const rect = this.tom.control.getBoundingClientRect()
        const gap = 4
        const margin = 8
        const below = window.innerHeight - rect.bottom - gap - margin
        const above = rect.top - gap - margin

        content.style.maxHeight = ""
        const flip = panel.offsetHeight > below && above > below

        content.style.maxHeight = `${Math.max(96, Math.floor(flip ? above : below))}px`
        panel.style.left = `${rect.left + window.scrollX}px`
        panel.style.width = `${Math.round(rect.width)}px`
        panel.style.top = flip
            ? `${rect.top + window.scrollY - panel.offsetHeight - gap}px`
            : `${rect.bottom + window.scrollY + gap}px`
    }
}

import { Controller } from "@hotwired/stimulus";

/**
 * contacts--results: the address book's results frame takes the address-bar
 * behaviour of the pane frame around it (#1312).
 *
 * The search answers as it is typed by reloading only this frame, so the box
 * keeps its focus and caret. Turbo reads `data-turbo-action` from the form and
 * from the frame being navigated, never from a frame around it, so without
 * this a search on the full contacts page would leave the address where it
 * was and a reload would lose it. Copied rather than written into the
 * template: the template cannot tell the two places apart. The full page and
 * the pane docked beside the mail both render it from a request for the pane's
 * frame, and only the full page's frame advances — the docked pane shares the
 * mail's address, which a search must not take over.
 *
 * Not lazy: a search typed before a lazy controller arrived would be answered
 * without it.
 */
export default class extends Controller {
    connect() {
        const action = this.element.parentElement?.closest("turbo-frame")?.getAttribute("data-turbo-action");

        if (action) {
            this.element.setAttribute("data-turbo-action", action);
        }
    }
}

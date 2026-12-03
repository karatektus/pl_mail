import { Controller } from "@hotwired/stimulus";

/**
 * The fold in a long conversation (#896): opening it puts the folded messages
 * where the card was, as ordinary collapsed rows.
 *
 * Moved out rather than shown inside the card, so every message is a direct
 * child of .thread-messages again: the stylesheet's rules for the row above a
 * fold stop matching, and a Turbo Stream that appends after the last message
 * finds the same structure it always did. Their own controllers reconnect on
 * the move.
 */
export default class extends Controller {
    static targets = ["messages"];

    open() {
        this.element.replaceWith(...this.messagesTarget.children);
    }
}

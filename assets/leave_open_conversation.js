/**
 * A write that takes the open conversation out of the list it was opened from
 * — archive, delete, move, snooze, spam — run so that the reading pane decides
 * what follows (#856): the list again, or the conversation below or above the
 * one that left. See mail--mail-pane#leaveAfter and App\Domain\Enum\Mail\AutoAdvance.
 *
 * One function rather than the copy of "find the pane, close it" that each of
 * the three controllers carried: the choice of what comes next is the pane's,
 * and a fourth caller with its own copy would be a fourth place to forget it.
 *
 * Without a pane on the page (a page with no mailbox layout) the write runs
 * on its own, which is what the old copies did when they found nothing.
 *
 * @param {import("@hotwired/stimulus").Application} application
 * @param {() => Promise<boolean>} write  answers false when it failed
 * @param {?string} advance  "next" or "previous" to go that way this once, for
 *                           the keymap's "Archive and open …" (#1146); null
 *                           for what the reader chose
 */
export async function leaveOpenConversation(application, write, advance = null) {
    const element = document.querySelector('[data-controller~="mail--mail-pane"]');
    const pane = null === element
        ? null
        : application.getControllerForElementAndIdentifier(element, "mail--mail-pane");

    if (null === pane) {
        await write();

        return;
    }

    await pane.leaveAfter(write, advance);
}

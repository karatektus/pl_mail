import { test, expect } from "./support/test";
import { INBOX_SUBJECTS, bulkMore, mailRow, seed } from "./support/config";

/**
 * A bulk action whose toolbar is gone by the time it answers still lets the
 * list refresh again (#924).
 *
 * The toolbar holds the mail pane's list refresh while a bulk action is out
 * (`mail--list-toolbar:writing`) and releases it when the answer is in
 * (`:written`); the layout listens for both on <body>. The toolbar lives inside
 * the list frame, so switching folder or page while the request is slow
 * replaces it, and the release used to be dispatched on the detached toolbar,
 * where nothing hears it. The hold then never ended: no sync, no Mercure event
 * and no later write refreshed the list again until a reload.
 *
 * The frame replacement is stood in for by taking the toolbar out of the page
 * while the request is held at the network: what matters is only that the
 * element is detached when the answer arrives, and a real navigation would make
 * the timing a race.
 */
test.beforeEach(() => {
    seed("seed-mail");
});

test("the list refreshes after a bulk action whose toolbar was replaced meanwhile", async ({ page }) => {
    await page.goto("/mail/inbox");
    await expect(mailRow(page, INBOX_SUBJECTS.read)).toBeVisible();

    let answer: () => void = () => {};
    const held = new Promise<void>((resolve) => {
        answer = resolve;
    });

    await page.route(/\/bulk\/read$/, async (route) => {
        await held;
        await route.continue();
    });

    await mailRow(page, INBOX_SUBJECTS.read).locator("label:has(input[data-thread-select])").click();
    await bulkMore(page, "Mark as read");

    await page.evaluate(() => {
        document.querySelector('[data-controller="mail--list-toolbar"]')?.remove();
    });

    // The release is what re-reads the list; it is the only thing that asks
    // for the inbox page itself while the hold is on.
    const reread = page.waitForRequest(
        (request) => "GET" === request.method() && "/mail/inbox" === new URL(request.url()).pathname,
        { timeout: 10_000 },
    );

    answer();

    await reread;
});

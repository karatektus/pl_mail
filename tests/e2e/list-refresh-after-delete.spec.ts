import { test, expect } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * A list refresh that was already on its way when a row was deleted does not
 * put the row back (#986).
 *
 * hold() keeps a refresh from STARTING while a write is out, but one that had
 * already left came back with the list as it was before the delete and was
 * drawn over it. Deleting five conversations quickly brought two of them back
 * for a moment. Here the timing is made to fall that way every time: the first
 * refresh is answered by the server and then held at the network while the
 * delete goes through, and the refresh after it is held too, so a row put back
 * would stay on screen long enough to be seen.
 */
test.beforeEach(() => {
    seed("seed-mail");
});

// The worker's user is shared with the next file, and this one trashed mail.
test.afterAll(() => {
    seed("seed-mail");
});

test("a refresh already in flight does not bring a deleted row back", async ({ page }) => {
    await page.goto("/mail/inbox");

    const row = mailRow(page, INBOX_SUBJECTS.trash);
    await expect(row).toHaveCount(1);

    let fetches = 0;
    let firstAnswered = false;
    let releaseFirst: () => void = () => {};
    let releaseSecond: () => void = () => {};
    const firstHeld = new Promise<void>((resolve) => {
        releaseFirst = resolve;
    });
    const secondHeld = new Promise<void>((resolve) => {
        releaseSecond = resolve;
    });

    await page.route("**/mail/inbox**", async (route) => {
        if (undefined === route.request().headers()["x-list-fragment"]) {
            await route.continue();

            return;
        }

        fetches += 1;

        if (1 === fetches) {
            // Rendered now, before the delete: the row is in this answer.
            const response = await route.fetch();
            firstAnswered = true;
            await firstHeld;
            await route.fulfill({ response });

            return;
        }

        if (2 === fetches) {
            await secondHeld;
        }

        await route.continue();
    });

    // A refresh leaves, and its answer is rendered with the row still in it…
    await page.evaluate(() => {
        document.body.dispatchEvent(new CustomEvent("core--mercure:jobs-changed", { detail: { state: "done" }, bubbles: true }));
    });
    await expect.poll(() => firstAnswered).toBe(true);

    // …the row is deleted while that answer is on its way…
    const trashed = page.waitForResponse((response) => response.url().includes("/trash") && "POST" === response.request().method());
    await row.hover();
    await row.getByRole("button", { name: "Delete", exact: true }).click();
    expect((await trashed).ok(), "the delete itself failed").toBe(true);
    await expect(row).toHaveCount(0);

    // …and the answer lands. The refresh after it is held, so a row this
    // answer put back would still be on screen when it is looked for.
    releaseFirst();
    await expect.poll(() => fetches, { timeout: 5_000 }).toBe(2);
    await expect(row, "the stale refresh put the deleted row back").toHaveCount(0);

    releaseSecond();
    await expect(row).toHaveCount(0);
});

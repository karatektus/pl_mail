import { test, expect } from "./support/test";
import { bulkMore, seed } from "./support/config";

/**
 * "Select all" means all of them, and one action is one request.
 *
 * The checkbox selected the rows on screen, which is the only thing a checkbox
 * over a paginated list can mean on its own — and not what anybody wants it to
 * mean in a bin holding a hundred and ninety-five messages. It now offers to
 * extend to the whole view, and the same gesture works for "every starred mail".
 *
 * Two other reported faults are fixed by the same change:
 *
 *   • The toolbar posted once per conversation, in parallel. Fine for fifty
 *     rows, impossible for a whole folder.
 *   • Every one of those responses redrew its own row and knew nothing else, so
 *     an emptied list still said "1–5 of 5" and never showed its empty state.
 *     The pager and the placeholder belong to the LIST; no row-shaped response
 *     carries them.
 */
/**
 * More than one page of conversations, which is the only state where "select
 * all" and "select all in this view" differ — and therefore the only state this
 * feature exists for. 200 messages lands around 67 threads against a page size
 * of 50, and seeds in under ten seconds; the command's own default is 200,000,
 * which is for query measurement and times out a browser context.
 */
test.beforeEach(() => {
    seed("seed-bulk --messages=200");
});

// Its own account, so it has to be taken away again or every later spec in this
// worker inherits a mailbox with sixty-seven extra conversations in it — and,
// worse, a second account that changes what "the first account" means on the
// settings page, which is how a signature written by another spec ended up on
// an account its composer never opened.
//
// Cleared before as well as after: an interrupted run leaves the account
// behind, and the next run would then inherit exactly the state this is here to
// prevent. `--clear` is a no-op when there is nothing to clear.
test.beforeAll(() => {
    seed("seed-bulk --clear");
});

// And the worker's own mail put back. Two tests below select the whole
// unified Inbox and archive it, which takes this worker's seeded conversations
// ("E2E Read Me" and the rest) with the bulk ones; clearing the bulk account
// leaves those archived, and the next spec on this worker that opens one from
// the Inbox found "No messages in this tab" (calendar-invite.spec.ts did).
test.afterAll(() => {
    seed("seed-bulk --clear", "seed-mail");
});

const TOOLBAR = '[data-controller="mail--list-toolbar"]';
const BANNER = '[data-mail--list-toolbar-target="viewBanner"]';

async function selectEveryRowOnScreen(page: import("@playwright/test").Page) {
    await page.locator(`${TOOLBAR} [role="checkbox"]`).first().click();
}

test.describe("selecting past the page", () => {
    test("offers the whole view once the page is selected, and acts on it in one request", async ({ page }) => {
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        const banner = page.locator(BANNER);
        await expect(banner, "the offer is showing before anything is selected").toBeHidden();

        await selectEveryRowOnScreen(page);
        await expect(banner, "selecting the page did not offer the rest of the view").toBeVisible();

        // The offer names the real total, not the page size.
        const total = Number(await page.locator(TOOLBAR).getAttribute("data-mail--list-toolbar-total-value"));
        const rows = await page.locator("#message-list li").count();

        expect(total, "this fixture does not span more than one page").toBeGreaterThan(rows);
        await expect(banner).toContainText(String(total));

        // Including the BUTTON, which is the control the banner exists to
        // offer. Its label carries the count too — "Select all 18354" — and
        // only the sentence was being substituted, so the button read "Select
        // all %count%" on every mailbox big enough to raise this banner.
        //
        // Asserted as "no placeholder anywhere in it" rather than on the
        // wording: it is the same fault whichever of these strings grows a
        // second placeholder, and the wording is the translators' to change.
        await expect(banner).not.toContainText("%count%");

        // And it sits ABOVE what follows the toolbar rather than on top of it.
        // The banner used to be `absolute top-full`, which put it over whatever
        // came next in the frame: the category tabs on an inbox that has them —
        // Primary, Social, Promotions and Updates all hidden behind the offer,
        // at the exact moment somebody is deciding what to act on — and the
        // first rows of the list everywhere else.
        //
        // Measured against the ROW LIST rather than the tabs, because the tabs
        // render only on an inbox where more than one category has mail and
        // this fixture has one. An assertion that skips itself on the fixture
        // it runs against is not an assertion; the rows are always there, and
        // the overlap is the same overlap.
        //
        // Compared as boxes rather than by asserting a CSS property: `absolute`
        // is not the bug, covering what is underneath is, and this stays true
        // however a future layout achieves it.
        const rowList = page.locator('[data-list-region="rows"]').first();
        const bannerBox = (await banner.boundingBox())!;
        const rowsBox = (await rowList.boundingBox())!;

        expect(
            Math.round(bannerBox.y + bannerBox.height),
            "the select-all banner is drawn over the list below it",
        ).toBeLessThanOrEqual(Math.round(rowsBox.y) + 1);

        let bulkRequests = 0;
        page.on("request", (request) => {
            if (request.url().includes("/status/bulk/")) {
                bulkRequests++;
            }
        });

        await banner.getByRole("button").click();
        await page.locator(TOOLBAR).getByRole("button", { name: /archive/i }).click();

        // The whole view went, not the page: what is left is whatever else this
        // worker's mailbox holds, and it has to be less than a full page.
        await expect
            .poll(() => page.locator("#message-list li").count(), { timeout: 15_000 })
            .toBeLessThan(rows);

        // One request for all of it — the thing that makes this safe to offer.
        // Per conversation it would have been seventy.
        expect(bulkRequests, "the toolbar posted per conversation again").toBe(1);
    });

    /**
     * The whole view is in the select menu, not only behind a ticked page.
     *
     * Reported as a missing feature (#37): "selecting all emails within a
     * folder should be possible". It was — through a banner that appears only
     * after every row on the page is ticked, which nobody finds by looking for
     * it. And once the view is selected, unticking a row has to mean something:
     * the selection is the page again, not "all 67" with one row visibly out.
     */
    test("the select menu reaches the whole view, and unticking a row leaves it", async ({ page }) => {
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        const toolbar = page.locator(TOOLBAR);
        const total = Number(await toolbar.getAttribute("data-mail--list-toolbar-total-value"));
        const rows = await page.locator("#message-list li").count();
        const count = page.locator('[data-mail--list-toolbar-target="selectionCount"]');

        await page.locator('[data-mail--list-toolbar-target="selectMenuBtn"]').click();

        const entry = page.locator('[data-mail--list-toolbar-target="wholeView"]');
        await expect(entry).toBeVisible();
        await expect(entry).toContainText(String(total));
        await expect(entry).not.toContainText("%count%");

        await entry.click();

        await expect(count).toHaveText(String(total));
        await expect(page.locator(BANNER)).toBeVisible();

        // One row out, and the selection is what is ticked: the page less one.
        // Through the avatar, which is the checkbox's label and what a person
        // clicks: the input itself is sr-only underneath it.
        await page.locator("#message-list li label:has([data-thread-select])").first().click();

        await expect(count).toHaveText(String(rows - 1));
    });

    /**
     * "All N in this view" survives the pager (#804).
     *
     * The flag lived on the toolbar, which is a new one on every page, so
     * page two showed its rows unticked and page one, on the way back, its
     * fifty ticks and no word of the rest.
     */
    test("the whole view stays selected across pages", async ({ page }) => {
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        const total = Number(await page.locator(TOOLBAR).getAttribute("data-mail--list-toolbar-total-value"));
        const count = page.locator('[data-mail--list-toolbar-target="selectionCount"]');
        const unticked = page.locator("#message-list li [data-thread-select]:not(:checked)");

        await page.locator('[data-mail--list-toolbar-target="selectMenuBtn"]').click();
        await page.locator('[data-mail--list-toolbar-target="wholeView"]').click();
        await expect(count).toHaveText(String(total));

        await page.getByRole("link", { name: "Older" }).click();
        await expect(page.locator("#message-list li").first()).toBeVisible();
        await expect(unticked, "a row on the next page is not part of the whole view").toHaveCount(0);
        await expect(count).toHaveText(String(total));
        await expect(page.locator(BANNER)).toContainText(String(total));

        await page.getByRole("link", { name: "Newer" }).click();
        await expect(page.locator("#message-list li").first()).toBeVisible();
        await expect(unticked).toHaveCount(0);
        await expect(count).toHaveText(String(total));
    });

    /**
     * "Label as" takes the whole view, and Star and Pin say they do not (#804).
     *
     * The label menu posted the ticked rows whatever the banner said, so the
     * label went on the fifty on screen. The request is answered here rather
     * than by the server: a whole view spans every account, and labelling it
     * for real would reach every other spec's mail (see BulkStatusOffloadTest
     * for the job the server starts).
     */
    test("Label as reaches the whole view, and Star and Pin are greyed out", async ({ page }) => {
        // A label of the user's own for the menu to offer; nothing is labelled
        // with it, so there is nothing to take away again.
        seed("seed-label");

        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        await page.locator('[data-mail--list-toolbar-target="selectMenuBtn"]').click();
        await page.locator('[data-mail--list-toolbar-target="wholeView"]').click();

        const actions = page.locator('[data-mail--list-toolbar-target="actions"]');

        await actions.getByRole("button", { name: "More", exact: true }).click();
        await expect(actions.getByRole("menuitem", { name: "Star", exact: true })).toBeDisabled();
        await expect(actions.getByRole("menuitem", { name: "Pin", exact: true })).toBeDisabled();
        await page.keyboard.press("Escape");

        let body: Record<string, unknown> | null = null;

        await page.route("**/status/bulk/label", async (route) => {
            body = route.request().postDataJSON();
            await route.fulfill({ status: 200, contentType: "text/vnd.turbo-stream.html", body: "" });
        });

        await bulkMore(page, "Label as");

        const option = page.locator(`${TOOLBAR} [data-controller~="mail--label-menu"] [data-label-id]`).first();
        await expect(option, "the fixture user has no label to offer").toBeVisible();
        await option.click();

        await expect.poll(() => body, { timeout: 10_000 }).not.toBeNull();
        expect(body!.all, "Label as posted the ticked rows instead of the whole view").toBe(true);
        expect(body!.ids).toEqual([]);
        expect(body!.scope).toBe("inbox");
    });

    /**
     * A selection is not a property of the page it was made on (#37).
     *
     * It was nothing but the ticked checkboxes, so "next page" replaced the
     * rows and the selection with them: three conversations ticked on page one
     * and two on page two came to two.
     */
    test("a selection survives the pager, in both directions", async ({ page }) => {
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        const count = page.locator('[data-mail--list-toolbar-target="selectionCount"]');
        const tick = (index: number) =>
            page.locator("#message-list li label:has([data-thread-select])").nth(index).click();
        const firstId = await page.locator("#message-list li [data-thread-select]").first().getAttribute("value");

        await tick(0);
        await tick(1);
        await expect(count).toHaveText("2");

        await page.getByRole("link", { name: "Older" }).click();
        await expect(page.locator(`#message-list li [data-thread-select][value="${firstId}"]`)).toHaveCount(0);

        // Nothing on this page is ticked, and the two from the last one still
        // count — with the actions there to use on them.
        await expect(count).toHaveText("2");
        await expect(page.locator(TOOLBAR).getByRole("button", { name: /archive/i })).toBeVisible();

        await tick(0);
        await expect(count).toHaveText("3");

        // Back, and the rows say what the number says.
        await page.getByRole("link", { name: "Newer" }).click();
        await expect(page.locator(`#message-list li [data-thread-select][value="${firstId}"]`)).toBeChecked();
        await expect(page.locator("#message-list li [data-thread-select]:checked")).toHaveCount(2);
        await expect(count).toHaveText("3");

        // One request, carrying all three.
        const posted = page.waitForRequest((request) => request.url().includes("/status/bulk/read"));
        await bulkMore(page, "Mark as read");
        expect((await posted).postDataJSON().ids).toHaveLength(3);

        // And a different list starts with nothing selected.
        await expect(count).toHaveText("");
        await tick(0);
        await page.goto("/mail/sent");
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();
        await expect(count).toHaveText("");
    });

    /**
     * The pager and the empty state follow the rows.
     *
     * Reported separately: after archiving, the list lost its rows and kept
     * saying "1–5 of 5"; after deleting the last draft the list was blank with
     * no empty state at all. Both are the same cause — a per-row response
     * cannot speak for the list.
     */
    test("the pager agrees with the rows after a bulk action", async ({ page }) => {
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        await selectEveryRowOnScreen(page);
        await page.locator(BANNER).getByRole("button").click();
        await page.locator(TOOLBAR).getByRole("button", { name: /archive/i }).click();

        const pager = page.locator('[data-list-region="pagination"]');

        // The reported symptom: rows went and the pager did not. It is a
        // refreshable region of the frame, so what this really asserts is that
        // a bulk action triggers the list refresh at all — per-conversation
        // responses never did, because none of them knew anything about the
        // list as a whole.
        await expect
            .poll(async () => {
                const rows = await page.locator("#message-list li").count();
                const text = await pager.innerText();

                return text.includes(`of ${rows}`);
            }, { timeout: 15_000 })
            .toBe(true);
    });

    /**
     * The toolbar's own total is deliberately NOT part of that.
     *
     * The pane's background refresh replaces marked regions of the frame and
     * leaves the toolbar alone, because rebuilding it would come back from the
     * server with nothing selected and silently throw away a selection the user
     * had made — which mail.spec.ts pins in "a second bulk action survives the
     * first one's refresh landing on it". Asserted here so the next person to
     * notice the stale number reads this instead of "fixing" it.
     */
    test("a refresh does not rebuild the toolbar and lose the selection", async ({ page }) => {
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        await selectEveryRowOnScreen(page);

        const selected = await page.locator('[data-mail--list-toolbar-target="selectionCount"]').innerText();
        expect(selected, "nothing was selected to begin with").not.toBe("");

        await page.locator(BANNER).getByRole("button").click();
        await expect(page.locator(BANNER)).toContainText(/selected/i);
    });
});

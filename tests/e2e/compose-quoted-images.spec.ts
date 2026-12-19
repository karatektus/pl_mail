import { test, expect, type Locator, type Page } from "./support/test";
import { seed } from "./support/config";
import { deleteDraft } from "./support/compose";

/**
 * A forward or a reply shows the picture the quoted mail showed (#1206).
 *
 * The quote used to drop every `cid:` image's src, and nothing copied the part
 * the reference named: the window showed nothing where the screenshot was, not
 * even a broken icon. QuotedInlineImagesTest pins what the server hands the
 * window. This is what only a browser can prove: that the editor keeps the
 * image through its own handling of the quote — folding it behind "show quoted
 * text" moves it into a wrapper — and that the URL it carries actually loads,
 * from the draft's own copy, with the reader's session.
 */
const SUBJECT = "E2E Inline Image";
const INLINE = "#compose_inline";
const EDITOR = `${INLINE} [data-compose--compose-toolbar-target="editor"]`;

test.beforeAll(() => {
    seed("seed-inline-image");
});

test.beforeEach(() => {
    seed("clear-drafts");
});

async function openWindow(page: Page, action: "Forward" | "Reply"): Promise<void> {
    await page.goto("/mail/inbox");
    await page.locator("#message-list li").filter({ hasText: SUBJECT }).first().click();
    await page.getByRole("link", { name: action, exact: true }).first().click();
    await expect(page.locator(EDITOR)).toBeVisible({ timeout: 10_000 });
}

async function open(page: Page, action: "Forward" | "Reply"): Promise<Locator> {
    await openWindow(page, action);

    // The quote opens folded; the picture is inside it.
    await page.locator(INLINE).getByRole("button", { name: /show quoted text/i }).click();

    return page.locator(`${EDITOR} [data-quoted] img`);
}

/** Loaded, not merely present: a src the browser cannot fetch is the bug. */
async function expectLoaded(image: Locator): Promise<void> {
    await expect(image).toBeVisible();
    await expect(image).toHaveAttribute("src", /\/mail\/attachment\/\d+/);
    await expect
        .poll(() => image.evaluate((img: HTMLImageElement) => (img.complete ? img.naturalWidth : 0)), { timeout: 15_000 })
        .toBeGreaterThan(0);
}

test("a forward shows the quoted mail's picture", async ({ page }) => {
    const image = await open(page, "Forward");

    await expectLoaded(image);

    // The forward was saved to hold its copy of the picture.
    await deleteDraft(page.locator(INLINE));
});

test("a reply shows the quoted mail's picture", async ({ page }) => {
    const image = await open(page, "Reply");

    await expectLoaded(image);

    await deleteDraft(page.locator(INLINE));
});

/** The conversation's draft rows in Drafts. */
function draftRows(page: Page): Locator {
    return page.locator("#message-list li").filter({ hasText: SUBJECT });
}

/**
 * Regression guard: copying the picture means saving the draft as the window
 * opens, and an untouched window with a saved draft kept it on close — the
 * "Re: …" draft #1216 took away came back for every mail with a picture in
 * it. The window now deletes a draft the server saved for it when nothing was
 * done in it.
 */
for (const action of ["Reply", "Forward"] as const) {
    test(`closing an untouched ${action.toLowerCase()} of a mail with a picture leaves no draft`, async ({ page }) => {
        await openWindow(page, action);

        const deleted = page.waitForResponse((r) => r.url().includes("/compose/discard/") && r.ok());
        await page.locator(INLINE).getByRole("button", { name: "Save draft and close" }).click();
        await deleted;
        await expect(page.locator(`${INLINE} .compose-window`)).toHaveCount(0);

        await page.goto("/mail/drafts");
        await expect(draftRows(page)).toHaveCount(0);
    });
}

test("a reply with a picture and a line written is kept on close", async ({ page }) => {
    await openWindow(page, "Reply");

    await page.locator(EDITOR).click();
    await page.keyboard.type("Thanks, that is the error.");

    const saved = page.waitForResponse((r) =>
        r.url().includes("/compose/draft") && r.request().method() === "POST" && r.ok()
    );
    await page.locator(INLINE).getByRole("button", { name: "Save draft and close" }).click();
    await saved;

    await page.goto("/mail/drafts");
    await expect(draftRows(page)).toHaveCount(1);
});

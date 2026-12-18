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

async function open(page: Page, action: "Forward" | "Reply"): Promise<Locator> {
    await page.goto("/mail/inbox");
    await page.locator("#message-list li").filter({ hasText: SUBJECT }).first().click();
    await page.getByRole("link", { name: action, exact: true }).first().click();
    await expect(page.locator(EDITOR)).toBeVisible({ timeout: 10_000 });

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

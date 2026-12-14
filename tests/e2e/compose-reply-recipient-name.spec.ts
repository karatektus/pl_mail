import { test, expect, type Page, type Response } from "./support/test";
import { seed } from "./support/config";
import { deleteDraft } from "./support/compose";

/**
 * A reply names its recipient as the message did.
 *
 * The seeded mail's Reply-To is `Example Desk <desk@e2e.test>`, and the
 * contact row for that address carries another name, left by someone else
 * who wrote from the same desk. A contact holds one name per address, so the
 * chip and the saved draft used to take that one.
 *
 * Checked twice: when the window opens, and on the draft its first autosave
 * wrote, which binds to a new message and so has to carry the name over.
 */
const SUBJECT = "E2E Shared Desk";
const INLINE = "#compose_inline";

test.beforeAll(() => {
    seed("seed-header-cases");
});

test.beforeEach(() => {
    seed("clear-drafts");
});

function chips(page: Page, scope: string) {
    return page.locator(`${scope} [data-compose--compose-target="toField"] .ts-control .item`);
}

test("a reply to a shared address keeps the name its Reply-To gave", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.locator("#message-list li").filter({ hasText: SUBJECT }).first().click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();

    await expect(chips(page, INLINE)).toHaveCount(1);
    await expect(chips(page, INLINE).first()).toContainText("Example Desk");
    await expect(chips(page, INLINE).first()).not.toContainText("Alex");

    // Listened for before typing: an autosave that answers quickly would
    // otherwise be over before anything waits for it.
    const saved = page.waitForResponse((r: Response) =>
        r.url().includes("/compose/draft") && r.request().method() === "POST"
    );
    await page.locator(`${INLINE} [data-compose--compose-toolbar-target="editor"]`).fill("Reply to the desk");
    expect((await saved).ok(), "the autosave failed").toBe(true);

    await page.goto("/mail/drafts");
    await page.locator("#message-list li").filter({ hasText: SUBJECT }).first().click();

    const dock = page.locator("#compose_dock");
    await expect(chips(page, "#compose_dock").first()).toContainText("Example Desk");
    await expect(chips(page, "#compose_dock").first()).not.toContainText("Alex");

    await deleteDraft(dock);
});

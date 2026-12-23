import { test, expect, type Page, type Response } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * The Reply-To row of the compose window (#1237), from the browser's side.
 *
 * What PHPUnit cannot see: the word at the end of the From line opening the
 * row with the caret in it and its field in line with To's, the row taking
 * addresses as To does, and a saved draft opening again with the row shown —
 * a Reply-To that will be sent is never folded out of sight.
 */

const DOCK = "#compose_dock";
const ROW = `${DOCK} [data-compose--compose-target="replyToField"]`;
const TO = `${DOCK} [data-compose--compose-target='toField']`;
const FROM = `${DOCK} [data-compose--compose-target='fromBtn']`;

test.beforeAll(() => {
    seed("seed-mail");
});

test.beforeEach(() => {
    seed("clear-drafts");
});

async function openCompose(page: Page): Promise<void> {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();
    await expect(page.locator(`${TO} .ts-control`).first()).toBeVisible();
}

/** Where an element's edges are, in whole pixels. */
function edges(page: Page, selector: string): Promise<{ left: number; right: number }> {
    return page.locator(selector).first().evaluate((node) => {
        const rect = node.getBoundingClientRect();

        return { left: Math.round(rect.left), right: Math.round(rect.right) };
    });
}

function saved(page: Page): Promise<Response> {
    return page.waitForResponse((r) => r.url().includes("/compose/draft") && "POST" === r.request().method());
}

test.describe("Reply-To", () => {
    test("the word on the From line opens the row, and a saved draft keeps it", async ({ page }) => {
        await openCompose(page);

        const dock = page.locator(DOCK);
        const word = dock.locator("[data-compose--compose-target='fromRow']").getByRole("button", { name: "Reply-To" });

        await expect(page.locator(ROW)).toBeHidden();
        await word.click();

        // Open, the word gone, and the caret already where the address goes.
        await expect(page.locator(ROW)).toBeVisible();
        await expect(word).toBeHidden();

        const input = page.locator(`${ROW} .ts-control input`);
        await expect(input).toBeFocused();

        // "Reply-To" is wider than the other labels; they share its width.
        expect((await edges(page, `${ROW} .ts-control`)).left).toBe((await edges(page, `${TO} .ts-control`)).left);

        // The word gone, From reaches the edge again, as To does.
        expect((await edges(page, FROM)).right).toBe((await edges(page, TO)).right);

        await input.fill("replies@example.test");
        await input.press("Enter");
        await expect(page.locator(`${ROW} .ts-control .item`)).toContainText("replies@example.test");

        await dock.locator('input[name="compose[subject]"]').fill("Reply-To draft");
        const save = saved(page);
        await dock.locator('[data-compose--compose-toolbar-target="editor"]').fill("Answers go elsewhere");
        await save;

        await page.goto("/mail/drafts");
        await page.locator("#message-list li").filter({ hasText: "Reply-To draft" }).click();

        await expect(page.locator(ROW)).toBeVisible();
        await expect(page.locator(`${ROW} .ts-control .item`)).toContainText("replies@example.test");
    });
});

test("a reply inside a conversation opens without a script error", async ({ page }) => {
    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(String(error)));

    await page.goto("/mail/inbox");
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();

    const window_ = page.locator("#compose_inline .compose-window");
    await expect(window_).toBeVisible();
    // The row the hint is for exists, folded away with the rest of the header.
    await expect(window_.locator('[data-compose--compose-target="replyToField"] .ts-control input')).toHaveCount(1);

    expect(errors).toEqual([]);
});

import type { Page } from "@playwright/test";
import { test, expect } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * Indented text is the writer's own.
 *
 * Chromium and Safari indent with a <blockquote>, which the composer took for
 * the message being answered: Send said there was no text, the draft was not
 * saved, and a reopened one had the text folded away.
 */

const DOCK = "#compose_inline";
const EDITOR = `${DOCK} [data-compose--compose-toolbar-target="editor"]`;

test.beforeEach(() => {
    seed("seed-mail", "clear-drafts");
});

async function openReply(page: Page): Promise<void> {
    await page.goto("/mail/inbox");
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();
    await expect(page.locator(EDITOR)).toBeVisible({ timeout: 10_000 });
    await expect(page.locator(`${EDITOR} [data-quote-wrapped]`)).toBeAttached();
    await page.locator(`${EDITOR} > :first-child`).click();
}

test.describe("indented text", () => {
    test("is saved, reopens unfolded and counts as text", async ({ page }) => {
        await openReply(page);
        await page.keyboard.type("only indented");
        await page.locator(`${DOCK} button[title="Indent"]`).click();
        await expect(page.locator(DOCK).getByText("Draft saved")).toBeVisible({ timeout: 10_000 });

        await page.goto("/mail/drafts");
        await mailRow(page, INBOX_SUBJECTS.read).click();

        const dock = page.locator("#compose_dock");
        const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');

        await expect(editor.getByText("only indented")).toBeVisible({ timeout: 10_000 });
        await expect(editor.locator("[data-quote-wrapped]")).toHaveCount(1);

        const sent = page.waitForRequest((request) => "POST" === request.method() && /\/compose\/send/.test(request.url()));
        await dock.getByRole("button", { name: "Send", exact: true }).click();
        await sent;
        await expect(page.getByText("This message has no text")).toHaveCount(0);
    });

    test("outdent takes it back", async ({ page }) => {
        await openReply(page);
        await page.keyboard.type("in and out");

        const line = page.locator(EDITOR).getByText("in and out");
        const before = (await line.boundingBox())!.x;

        await page.locator(`${DOCK} button[title="Indent"]`).click();
        expect((await line.boundingBox())!.x).toBeGreaterThan(before + 30);

        await page.locator(`${DOCK} button[title="Outdent"]`).click();
        await expect(page.locator(EDITOR)).toContainText("in and out");
        await expect(page.locator(`${EDITOR} > blockquote`)).toHaveCount(0);
    });
});

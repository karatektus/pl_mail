import type { Page } from "@playwright/test";
import { test, expect } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * The Quote button: lines the writer sets off with a bar.
 *
 * It writes a <blockquote>, which is also what the answered message is in, and
 * the composer folds that one, leaves it out of Send's "no text" check and cuts
 * it from the text part. So most of this is about the two staying apart.
 */

const DOCK = "#compose_inline";
const EDITOR = `${DOCK} [data-compose--compose-toolbar-target="editor"]`;
const HIDDEN = `${DOCK} [data-compose--compose-toolbar-target="hiddenInput"]`;
const BUTTON = `${DOCK} [data-compose--compose-toolbar-target="quoteBtn"]`;
const OWN = `${EDITOR} blockquote[data-pl-quote]`;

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

async function insert(page: Page, html: string): Promise<void> {
    await page.locator(EDITOR).evaluate((_, markup) => document.execCommand("insertHTML", false, markup), html);
}

/** Select from the start of one text to the end of another. */
async function select(page: Page, from: string, to: string): Promise<void> {
    await page.locator(EDITOR).evaluate((editor, [first, last]) => {
        const walker = document.createTreeWalker(editor, NodeFilter.SHOW_TEXT);
        const texts: Text[] = [];

        while (walker.nextNode()) { texts.push(walker.currentNode as Text); }

        const start = texts.find((node) => node.data.includes(first))!;
        const end = texts.find((node) => node.data.includes(last))!;

        window.getSelection()!.setBaseAndExtent(start, 0, end, end.length);
    }, [from, to]);
}

test.describe("a quote the writer makes", () => {
    test("takes the chosen lines and their list, and undo takes it back", async ({ page }) => {
        await openReply(page);
        await page.keyboard.type("Send them this:");
        await page.keyboard.press("Enter");
        await insert(page, "<p>Hello Dana,</p><ol><li>red paint</li><li>blue paint</li></ol><p>Thank you</p>");

        const before = await page.locator(EDITOR).innerHTML();

        await select(page, "Hello Dana", "Thank you");
        await page.locator(BUTTON).click();

        await expect(page.locator(OWN)).toHaveCount(1);
        await expect(page.locator(`${OWN} ol > li`)).toHaveText(["red paint", "blue paint"]);
        await expect(page.locator(OWN)).toContainText("Thank you");
        await expect(page.locator(OWN)).not.toContainText("Send them this");
        await expect(page.locator(`${OWN} [data-quoted]`)).toHaveCount(0);
        await expect(page.locator(BUTTON)).toHaveClass(/bg-raised/);
        expect(await page.locator(OWN).evaluate((node) => getComputedStyle(node).borderLeftWidth)).toBe("3px");

        // The recipient has none of our stylesheet.
        expect(await page.locator(HIDDEN).inputValue()).toMatch(/<blockquote data-pl-quote="1" style="border-left:\s*3px solid/);

        await page.keyboard.press("ControlOrMeta+z");
        expect(await page.locator(EDITOR).innerHTML(), "undo did not take the quote back").toBe(before);
    });

    test("the button takes it off again and leaves the lines and their list", async ({ page }) => {
        await openReply(page);
        await insert(page, "<p>Hello Dana,</p><ol><li>red paint</li><li>blue paint</li></ol><p>Thank you</p><p>Below</p>");
        await select(page, "Hello Dana", "Thank you");
        await page.locator(BUTTON).click();
        await expect(page.locator(OWN)).toHaveCount(1);

        await page.locator(BUTTON).click();

        await expect(page.locator(OWN)).toHaveCount(0);
        await expect(page.locator(`${EDITOR} ol > li`).first()).toHaveText("red paint");
        await expect(page.locator(EDITOR)).toContainText("Below");
        await expect(page.locator(`${EDITOR} [data-quote-wrapped] [data-quoted]`)).toBeAttached();
    });

    test("the key starts one, and Enter on an empty line leaves it", async ({ page }) => {
        await openReply(page);
        await page.keyboard.press("ControlOrMeta+Shift+Digit9");
        await page.keyboard.type("quoted words");
        await page.keyboard.press("Enter");
        await page.keyboard.press("Enter");
        await page.keyboard.type("my words");

        await expect(page.locator(OWN)).toHaveText("quoted words");
        await expect(page.locator(EDITOR)).toContainText("my words");
    });

    test("Send counts it as text, and a reopened draft does not fold it", async ({ page }) => {
        await openReply(page);
        await page.keyboard.type("only a quote");
        const saved = page.waitForResponse((response) => "POST" === response.request().method() && /draft/.test(response.url()));
        await page.locator(BUTTON).click();
        expect((await saved).ok()).toBe(true);
        await expect(page.locator(DOCK).getByText("Draft saved")).toBeVisible();

        await page.goto("/mail/drafts");
        await mailRow(page, INBOX_SUBJECTS.read).click();

        const dock = page.locator("#compose_dock");
        const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');

        await expect(editor.locator("blockquote[data-pl-quote]")).toBeVisible({ timeout: 10_000 });
        await expect(editor.locator("[data-quote-wrapped]")).toHaveCount(1);
        await expect(editor.locator("[data-quote-wrapped] blockquote[data-pl-quote]")).toHaveCount(0);

        const sent = page.waitForRequest((request) => "POST" === request.method() && /\/compose\/send/.test(request.url()));
        await dock.getByRole("button", { name: "Send", exact: true }).click();
        await sent;
        await expect(page.getByText("This message has no text")).toHaveCount(0);
    });
});

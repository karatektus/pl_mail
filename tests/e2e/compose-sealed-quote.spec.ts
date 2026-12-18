import { test, expect } from "./support/test";
import type { Page } from "@playwright/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * The folded quote under a reply is one sealed block (#1210).
 *
 * The fold is a box holding the "show quoted text" button and the hidden
 * quote. Only the button used to be non-editable, so the caret could stand in
 * the box in front of it, and what was typed or pasted there went into the
 * box. Send's emptiness check takes the whole box out before counting, so it
 * asked "This message has no text" about two lines on screen. Both ways in
 * below were met on prod: deleting the quote, which takes the line above it
 * and leaves the box, and pasting into a fresh reply.
 *
 * What is asserted is where the text ends up — outside the box — and what
 * Send says about it, because that is what the writer met.
 */

// A reply opens inline under the message, not in the dock.
const DOCK = "#compose_inline";
const EDITOR = `${DOCK} [data-compose--compose-toolbar-target="editor"]`;
const BOX = `${EDITOR} [data-quote-wrapped]`;

test.beforeEach(() => {
    seed("seed-mail", "clear-drafts");
});

async function openReply(page: Page): Promise<void> {
    await page.goto("/mail/inbox");
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();
    await expect(page.locator(EDITOR)).toBeVisible({ timeout: 10_000 });
    await expect(page.locator(BOX)).toBeAttached();
}

/** The text inside the box, button and quote left out: what Send miscounted. */
async function textInBox(page: Page): Promise<string> {
    return page.locator(BOX).evaluate((box) => {
        const clone = box.cloneNode(true) as HTMLElement;

        clone.querySelectorAll("[data-quote-toggle], [data-quote-remove], [data-quoted]").forEach((node) => node.remove());

        return (clone.textContent ?? "").trim();
    });
}

async function pressSendAndExpectNoEmptyWarning(page: Page): Promise<void> {
    const sends: string[] = [];

    page.on("request", (request) => {
        if ("POST" === request.method() && /\/compose\/send/.test(request.url())) {
            sends.push(request.url());
        }
    });

    await page.locator(DOCK).getByRole("button", { name: "Send", exact: true }).click();

    await expect.poll(() => sends.length, { timeout: 10_000 }).toBeGreaterThan(0);
    await expect(page.getByText("This message has no text")).toHaveCount(0);
}

test.describe("the folded quote in a reply", () => {
    test("is not editable while it is folded", async ({ page }) => {
        await openReply(page);

        await expect(page.locator(BOX)).toHaveAttribute("contenteditable", "false");
    });

    // Regression guard: the first way in from #1210. Forward-deleting the
    // empty line above the box pulled the caret into the box, in front of its
    // button, and every word typed after that went in with it.
    test("text typed after deleting the line above it stays outside it", async ({ page }) => {
        await openReply(page);

        await page.locator(`${EDITOR} > :first-child`).click();
        await page.keyboard.press("Delete");
        await page.keyboard.type("so dann hier?");

        await expect(page.locator(EDITOR)).toContainText("so dann hier?");
        expect(await textInBox(page)).toBe("");

        await pressSendAndExpectNoEmptyWarning(page);
    });

    // Sealed, the quote is out of reach of select-all and of a caret's
    // Backspace and Delete, so deleting it on purpose has a control of its
    // own. Through the editor's delete, so it is one undo step.
    test("the × removes the quote, and undo brings it back", async ({ page }) => {
        await openReply(page);

        await page.locator(`${EDITOR} > :first-child`).click();
        await page.keyboard.type("so dann hier?");
        await page.locator(BOX).getByRole("button", { name: "remove quoted text" }).click();

        await expect(page.locator(BOX)).toHaveCount(0);
        await expect(page.locator(EDITOR)).toContainText("so dann hier?");

        await page.keyboard.press("ControlOrMeta+z");

        await expect(page.locator(BOX)).toHaveCount(1);
        await page.locator(`${BOX} [data-quote-toggle]`).click();
        await expect(page.locator(`${BOX} [data-quoted]`)).toBeVisible();
    });

    // The other way to delete it on purpose: unfold it and delete what is
    // in it. The box goes with the last of it rather than staying behind as
    // a pill over nothing.
    test("an unfolded quote deleted down to nothing takes its box", async ({ page }) => {
        await openReply(page);

        await page.locator(`${BOX} [data-quote-toggle]`).click();

        const quote = page.locator(`${BOX} [data-quoted]`);

        await expect(quote).toBeVisible();
        await quote.evaluate((node) => {
            const range = document.createRange();

            range.selectNodeContents(node);
            window.getSelection()!.removeAllRanges();
            window.getSelection()!.addRange(range);
            (node as HTMLElement).focus();
        });
        await page.keyboard.press("Backspace");

        await expect(page.locator(BOX)).toHaveCount(0);
    });

    // Select-all is the writer's text only: it stops at the sealed box, so
    // it cannot take the quote by accident.
    test("select-all and delete clears the writing and keeps the quote", async ({ page }) => {
        await openReply(page);

        await page.locator(`${EDITOR} > :first-child`).click();
        await page.keyboard.type("draft text");
        await page.keyboard.press("ControlOrMeta+a");
        await page.keyboard.press("Backspace");

        await expect(page.locator(EDITOR)).not.toContainText("draft text");
        await expect(page.locator(BOX)).toHaveCount(1);
    });

    // Regression guard: the second way in from #1210. The lines were copied
    // out of the broken draft and pasted into a fresh reply, and landed in
    // that reply's box too.
    test("pasted text lands above it, not in it", async ({ page }) => {
        await openReply(page);

        await page.locator(`${EDITOR} > :first-child`).click();
        await page.evaluate(() => {
            const editor = document.querySelector(
                '#compose_inline [data-compose--compose-toolbar-target="editor"]',
            ) as HTMLElement;
            const data = new DataTransfer();

            data.setData("text/html", "so dann hier?<br><br>Für ne Rechnungsstellungen müsst ihr euch noch entscheiden.<br><br>");
            data.setData("text/plain", "so dann hier?\n\nFür ne Rechnungsstellungen müsst ihr euch noch entscheiden.\n\n");

            editor.dispatchEvent(new ClipboardEvent("paste", { clipboardData: data, bubbles: true, cancelable: true }));
        });

        await expect(page.locator(EDITOR)).toContainText("Rechnungsstellungen");
        expect(await textInBox(page)).toBe("");

        await pressSendAndExpectNoEmptyWarning(page);
    });

    // Chrome has no caret position in front of a sealed first block: with
    // the line above it gone, a click there lands nowhere and keys do
    // nothing. So however hard the writer deletes, a line stays in front of
    // the box, outside it, and that is where the writing goes.
    //
    // Regression guard for the seal itself: Backspace in the empty first
    // line used to take that line and the whole quote with it.
    test("deleting everything above it keeps the quote and a line in front of it", async ({ page }) => {
        await openReply(page);

        await page.locator(`${EDITOR} > :first-child`).click();
        await page.keyboard.type("x");
        await page.keyboard.press("Backspace");
        await page.keyboard.press("Backspace");
        await page.keyboard.press("Backspace");
        await page.keyboard.press("Delete");
        await page.keyboard.press("Delete");

        await expect(page.locator(BOX)).toHaveCount(1);

        const first = page.locator(`${EDITOR} > :first-child`);

        await expect(first).not.toHaveAttribute("data-quote-wrapped", "1");

        await page.keyboard.type("in front");

        await expect(first).toHaveText("in front");
        expect(await textInBox(page)).toBe("");
    });

    // Unfolding hands the quote back for trimming; the box around it stays
    // sealed, so the button's side of it is still not somewhere to write.
    test("unfolded, the quote can be edited and the box still cannot", async ({ page }) => {
        await openReply(page);

        await page.locator(`${BOX} [data-quote-toggle]`).click();

        const quote = page.locator(`${BOX} [data-quoted]`);

        await expect(quote).toBeVisible();
        await expect(quote).toHaveAttribute("contenteditable", "true");
        await expect(page.locator(BOX)).toHaveAttribute("contenteditable", "false");

        await quote.click();
        await page.keyboard.press("ControlOrMeta+End");
        await page.keyboard.type(" trimmed");

        await expect(quote).toContainText("trimmed");

        // Folded again, it is sealed again.
        await page.locator(`${BOX} [data-quote-toggle]`).click();
        await expect(quote).toBeHidden();
        await expect(quote).not.toHaveAttribute("contenteditable", "true");
    });
});

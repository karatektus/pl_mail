import { test, expect, type Page } from "./support/test";
import { seed } from "./support/config";

/**
 * Ctrl+Z after the toolbar.
 *
 * The browser's undo stack only knows the browser's own edits. The toolbar
 * used to wrap the selection by script, which undo could not take back, and
 * which left the steps before it pointing at nodes that were gone.
 */

const DOCK = "#compose_dock";
const EDITOR = `${DOCK} [data-compose--compose-toolbar-target="editor"]`;
const HIDDEN = `${DOCK} [data-compose--compose-toolbar-target="hiddenInput"]`;
const SIZE = `${DOCK} [data-compose--compose-toolbar-target="fontSize"]`;
const FAMILY = `${DOCK} [data-compose--compose-toolbar-target="fontFamily"]`;

test.beforeEach(() => {
    seed("seed-mail", "clear-drafts");
});

async function write(page: Page, text: string): Promise<void> {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();
    await page.locator(EDITOR).click();
    await page.keyboard.type(text);
}

async function pickColour(page: Page, ...shades: string[]): Promise<void> {
    await page.locator(`${DOCK} input[type="color"]`).evaluate((input: HTMLInputElement, values) => {
        input.focus();

        for (const value of values) {
            input.value = value;
            input.dispatchEvent(new Event("input", { bubbles: true }));
        }

        input.dispatchEvent(new Event("change", { bubbles: true }));
    }, shades);
}

const edits: Record<string, { make: (page: Page) => Promise<unknown>; sent: RegExp }> = {
    "a typeface": {
        make: (page) => page.locator(FAMILY).selectOption("serif"),
        sent: /<span style="font-family: Georgia, serif;">red paint<\/span>/,
    },
    "a size": {
        make: (page) => page.locator(SIZE).selectOption("large"),
        sent: /<span style="font-size: 1\.3em;">red paint<\/span>/,
    },
    "a colour, however far the picker was dragged": {
        make: (page) => pickColour(page, "#00ff00", "#0000ff", "#ff0000"),
        sent: /<span style="color: rgb\(255, 0, 0\);">red paint<\/span>/,
    },
};

for (const [name, { make, sent }] of Object.entries(edits)) {
    test(`undo takes back ${name}, and then the typing`, async ({ page }) => {
        await write(page, "red paint");

        const editor = page.locator(EDITOR);
        const typed = await editor.innerHTML();

        await page.keyboard.press("Shift+Home");
        await make(page);
        await expect(page.locator(HIDDEN)).toHaveValue(sent);

        await editor.focus();
        await page.keyboard.press("ControlOrMeta+z");
        expect(await editor.innerHTML()).toBe(typed);

        await page.keyboard.press("ControlOrMeta+z");
        await expect(editor).not.toContainText("red paint");
    });
}

test("undo takes back an emoji", async ({ page }) => {
    await write(page, "red paint");

    const editor = page.locator(EDITOR);
    const typed = await editor.innerText();

    await page.locator(`${DOCK} button[title="Insert emoji"]`).click();
    await page.locator(`${DOCK} emoji-picker .emoji-menu [role="menuitem"]`).first().click();
    await expect.poll(() => editor.innerText()).not.toBe(typed);

    await editor.focus();
    await page.keyboard.press("ControlOrMeta+z");
    expect(await editor.innerText()).toBe(typed);
});

test("a size picked before typing is drawn and sent at that size", async ({ page }) => {
    await write(page, "red ");
    await page.locator(SIZE).selectOption("huge");
    await page.keyboard.type("paint");
    await page.locator(SIZE).selectOption("normal");
    await page.keyboard.type(" dries");

    await expect(page.locator(HIDDEN)).toHaveValue(/<span style="font-size: 1\.8em;">paint/);
    await expect(page.locator(HIDDEN)).not.toHaveValue(/<font|font-size: (medium|xx-large)/);

    const size = (text: string) => page.locator(EDITOR).evaluate((editor, wanted) => {
        const walker = document.createTreeWalker(editor, NodeFilter.SHOW_TEXT);

        while (walker.nextNode()) {
            if (walker.currentNode.textContent!.includes(wanted)) {
                return getComputedStyle(walker.currentNode.parentElement!).fontSize;
            }
        }
    }, text);

    expect(await size("paint")).toBe("25.2px");
    expect(await size("dries")).toBe("14px");
});

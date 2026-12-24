import { readFileSync } from "node:fs";
import type { Locator } from "@playwright/test";
import { test, expect } from "./support/test";
import { seed } from "./support/config";
import { deleteDraft } from "./support/compose";

/**
 * The attachment chip's download half, end to end: a click produces a file.
 *
 * Worth a spec of its own because the failure it guards against is invisible
 * from the server's side. Turbo Drive intercepts a same-origin link, fetches
 * it itself, and discards a response that is not HTML — so the request went
 * out, the app answered 200 with the bytes, the access log looked perfect and
 * the browser saved nothing. Nothing was logged and nothing was thrown; the
 * click simply did nothing. Asserting on the response would have passed
 * throughout. Only the download event proves a file arrived.
 */

const FILENAME = "e2e-attachment.txt";
const CONTENTS = "Seeded attachment body.\n";

test.beforeAll(() => {
    seed("seed-attachment");
});

/**
 * An image in the body is not an attachment, and the compose window must not
 * say it is.
 *
 * The paperclip and the attachment strip are both a promise about something
 * the reader has to go and open. A picture they can already see in the message
 * is not one — a signature logo would otherwise put a paperclip on every mail
 * the account ever sends.
 */
test("an inline image is not counted as an attachment", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');

    await expect(editor).toBeVisible();
    await editor.click();
    await editor.fill("a picture, in the body");

    await dock.locator('input[data-compose--compose-target="imageInput"]').setInputFiles({
        name: "e2e-inline.png",
        mimeType: "image/png",
        buffer: Buffer.from(
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
            "base64",
        ),
    });

    // It is in the body…
    await expect(editor.locator("img[data-cid]")).toBeVisible();

    // …and nowhere in the strip beside it.
    await expect(dock.getByRole("link", { name: "e2e-inline.png" })).toHaveCount(0);
    await expect(
        dock.locator('[data-compose--compose-target="attachments"]'),
    ).not.toContainText("e2e-inline.png");

    // The upload forced a save, so this spec owns a draft now. Take it away
    // again rather than leaving it for the next run to find.
    await deleteDraft(dock);
});

/**
 * In the compose window a picture's chip opens the viewer, as it does in the
 * reading pane (#502): in a draft the question is whether it is the right
 * file and how it looks, not saving it a second time.
 */
test("clicking a picture attached to a draft previews it instead of downloading", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');

    await expect(editor).toBeVisible();
    await editor.click();
    await editor.fill("a picture, attached");

    await dock.locator('input[data-compose--compose-target="fileInput"]').setInputFiles({
        name: "e2e-preview.png",
        mimeType: "image/png",
        buffer: Buffer.from(
            "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
            "base64",
        ),
    });

    let downloaded = false;
    page.on("download", () => { downloaded = true; });

    await dock.getByRole("button", { name: "e2e-preview.png" }).click();

    await expect(page.locator("#modal img")).toBeVisible();
    expect(downloaded).toBe(false);

    await page.keyboard.press("Escape");
    await expect(page.locator("#modal img")).toHaveCount(0);

    await deleteDraft(dock);
});

/**
 * Drags files over an element, or drops them on it. The events are made by hand, because Playwright
 * cannot drag a file in from outside the browser; the DataTransfer is a real one.
 */
async function dragFiles(on: Locator, type: "dragover" | "drop", files: { name: string; type: string }[]): Promise<void> {
    await on.evaluate((element, { type, files }) => {
        const dataTransfer = new DataTransfer();

        for (const file of files) {
            // A picture that decodes, whatever it is called: the text shows it.
            const png = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==";
            const body = file.type.startsWith("image/") ? Uint8Array.from(atob(png), (c) => c.charCodeAt(0)) : "dropped";

            dataTransfer.items.add(new File([body], file.name, { type: file.type }));
        }

        element.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, dataTransfer }));
    }, { type, files });
}

test("files dropped on the compose window are attached, and a picture dropped on the text goes into it", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock    = page.locator("#compose_dock");
    const editor  = dock.locator('[data-compose--compose-toolbar-target="editor"]');
    const subject = dock.locator('[data-compose--compose-target="subject"]');
    const strip   = dock.locator('[data-compose--compose-target="attachments"]');
    const hint    = dock.getByText("Drop files to attach");

    await expect(editor).toBeVisible();
    await editor.click();
    await editor.fill("files, dropped");

    // The window says it takes them, and stops once the pointer has gone.
    await dragFiles(subject, "dragover", [{ name: "a.pdf", type: "application/pdf" }]);
    await expect(hint).toBeVisible();
    await dragFiles(page.locator("body"), "dragover", [{ name: "a.pdf", type: "application/pdf" }]);
    await expect(hint).toBeHidden();

    // A picture over the text is going into the text, so nothing promises an attachment.
    await dragFiles(editor, "dragover", [{ name: "a.png", type: "image/png" }]);
    await expect(hint).toBeHidden();

    // On the text: the picture into it, the other file attached.
    await dragFiles(editor, "drop", [
        { name: "e2e-in-text.png", type: "image/png" },
        { name: "e2e-dropped.pdf", type: "application/pdf" },
    ]);
    await expect(editor.locator("img[data-cid]")).toHaveCount(1);
    await expect(strip).toContainText("e2e-dropped.pdf");
    await expect(strip).not.toContainText("e2e-in-text.png");

    // Beside the text: a picture is an attachment like any other.
    await dragFiles(subject, "drop", [{ name: "e2e-beside.png", type: "image/png" }]);
    await expect(strip).toContainText("e2e-beside.png");
    await expect(editor.locator("img[data-cid]")).toHaveCount(1);

    await deleteDraft(dock);
});

test("downloading an attachment produces the file", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page
        .locator("#message-list li")
        .filter({ hasText: "E2E Attachment" })
        .first()
        .click();

    const chip = page.getByRole("link", { name: FILENAME });
    await expect(chip).toBeVisible();

    const downloadPromise = page.waitForEvent("download");
    await chip.click();
    const download = await downloadPromise;

    expect(download.suggestedFilename()).toBe(FILENAME);

    const path = await download.path();
    expect(readFileSync(path, "utf8")).toBe(CONTENTS);
});

import { test, expect, type Page } from "./support/test";
import { deleteDraft } from "./support/compose";

/**
 * Sending a draft's images smaller (#502), end to end.
 *
 * The scaling happens in the browser, so only a browser can show it works:
 * the row appears when an image is attached, a size makes the stored file
 * smaller, and Original brings back the very file that was uploaded. The
 * server's half — what it accepts, and that it keeps the original — is in
 * DraftAttachmentServiceTest.
 */

/** A noisy JPEG, so a smaller copy really is fewer bytes. */
async function photo(page: Page, width: number, height: number): Promise<Buffer> {
    const base64 = await page.evaluate(async ([w, h]) => {
        const canvas = new OffscreenCanvas(w, h);
        const context = canvas.getContext("2d")!;
        const pixels = context.createImageData(w, h);

        for (let i = 0; i < pixels.data.length; i += 4) {
            pixels.data[i] = (i * 7) % 251;
            pixels.data[i + 1] = (i * 13) % 241;
            pixels.data[i + 2] = (i * 31) % 239;
            pixels.data[i + 3] = 255;
        }

        context.putImageData(pixels, 0, 0);

        const blob = await canvas.convertToBlob({ type: "image/jpeg", quality: 0.92 });
        const bytes = new Uint8Array(await blob.arrayBuffer());
        let binary = "";

        for (let i = 0; i < bytes.length; i += 0x8000) {
            binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
        }

        return btoa(binary);
    }, [width, height]);

    return Buffer.from(base64, "base64");
}

/**
 * How long a picture may take to come back from the server at its new size:
 * every change is fetch the original, encode, upload, save, one after the
 * other, and with four workers on one machine that is more than the default
 * five seconds.
 */
const SLOW = { timeout: 15_000 };

/** The width and height of what the server now serves for a part. */
async function servedSize(page: Page, partId: string): Promise<[number, number]> {
    return page.evaluate(async (id) => {
        const response = await fetch(`/mail/attachment/${id}`, { cache: "no-store" });
        const bitmap = await createImageBitmap(await response.blob());

        return [bitmap.width, bitmap.height] as [number, number];
    }, partId);
}

test("an attached photo can be sent smaller and back at full size", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');
    const row = dock.locator('[data-compose--compose-target="imageSize"]');

    await expect(editor).toBeVisible();
    await editor.click();
    await editor.fill("photos from the lake");

    // Nothing to make smaller yet.
    await expect(row).toBeHidden();

    await dock.locator('input[data-compose--compose-target="fileInput"]').setInputFiles({
        name: "e2e-lake.jpg",
        mimeType: "image/jpeg",
        buffer: await photo(page, 2400, 1600),
    });

    const chip = dock.locator("[data-compose-part]").filter({ hasText: "e2e-lake.jpg" });

    await expect(chip).toBeVisible();
    await expect(row).toBeVisible();
    await expect(row.getByRole("radio", { name: "Original" })).toHaveAttribute("aria-checked", "true");

    const partId = (await chip.getAttribute("data-compose-part"))!;
    const fullSize = Number(await chip.getAttribute("data-part-size"));

    expect(await servedSize(page, partId)).toEqual([2400, 1600]);

    // Medium: 1280 on the longest side, fewer bytes, and the choice is kept.
    await row.getByRole("radio", { name: "Medium" }).click();

    await expect(dock.locator('[data-compose--compose-target="imageSize"]').getByRole("radio", { name: "Medium" }))
        .toHaveAttribute("aria-checked", "true");
    await expect.poll(async () => Number(await chip.getAttribute("data-part-size"))).toBeLessThan(fullSize);
    expect(await servedSize(page, partId)).toEqual([1280, 853]);

    // Original: the upload itself, byte for byte the size it was.
    await dock.locator('[data-compose--compose-target="imageSize"]').getByRole("radio", { name: "Original" }).click();

    await expect.poll(async () => Number(await chip.getAttribute("data-part-size"))).toBe(fullSize);
    expect(await servedSize(page, partId)).toEqual([2400, 1600]);

    await deleteDraft(dock);
});

/** A picture placed in the body follows the size too, and so does one added after the size was picked. */
test("an image in the body is scaled to the size already picked", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');
    const row = dock.locator('[data-compose--compose-target="imageSize"]');

    await expect(editor).toBeVisible();
    await editor.click();
    await editor.fill("a picture, in the body");

    await dock.locator('input[data-compose--compose-target="imageInput"]').setInputFiles({
        name: "e2e-first.jpg",
        mimeType: "image/jpeg",
        buffer: await photo(page, 1800, 1200),
    });

    await expect(editor.locator("img[data-cid]")).toHaveCount(1);
    await expect(row).toBeVisible();

    await row.getByRole("radio", { name: "Small" }).click();
    await expect(dock.locator('[data-compose--compose-target="imageSize"]').getByRole("radio", { name: "Small" }))
        .toHaveAttribute("aria-checked", "true");

    await editor.click();
    await dock.locator('input[data-compose--compose-target="imageInput"]').setInputFiles({
        name: "e2e-second.jpg",
        mimeType: "image/jpeg",
        buffer: await photo(page, 1200, 1800),
    });

    await expect(editor.locator("img[data-cid]")).toHaveCount(2);

    const ids = await editor.locator("img[data-cid]").evaluateAll((images) =>
        images.map((image) => (image.getAttribute("src") ?? "").match(/\/mail\/attachment\/(\d+)/)?.[1] ?? ""),
    );

    await expect.poll(() => servedSize(page, ids[0]), SLOW).toEqual([800, 533]);
    await expect.poll(() => servedSize(page, ids[1]), SLOW).toEqual([533, 800]);

    await deleteDraft(dock);
});

/**
 * The Adjust panel (B+): longest side and quality set apart, a Custom
 * segment for what is neither a preset nor Original, and the row's
 * before → after once anything is smaller.
 */
test("the Adjust panel sets size and quality apart", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');
    const row = () => dock.locator('[data-compose--compose-target="imageSize"]');

    await expect(editor).toBeVisible();
    await editor.click();
    await editor.fill("photos, tuned by hand");

    await dock.locator('input[data-compose--compose-target="fileInput"]').setInputFiles({
        name: "e2e-tuned.jpg",
        mimeType: "image/jpeg",
        buffer: await photo(page, 2400, 1600),
    });

    const chip = dock.locator("[data-compose-part]").filter({ hasText: "e2e-tuned.jpg" });
    await expect(chip).toBeVisible();

    const partId = (await chip.getAttribute("data-compose-part"))!;
    const fullSize = Number(await chip.getAttribute("data-part-size"));

    // Nothing smaller yet: a plain total, no arrow.
    await expect(row().locator("[data-image-size-total]")).toContainText("in all");

    // Adjust is a popover: it opens over the body, and the attachments
    // below the row stay where they were. Escape closes it again.
    const adjust = row().getByRole("button", { name: "Adjust size and quality" });
    const panel = row().locator("[data-image-size-panel]");
    const chipTop = (await chip.boundingBox())!.y;

    await adjust.click();
    await expect(panel).toBeVisible();
    await expect(adjust).toHaveAttribute("aria-expanded", "true");
    // Within a pixel: the window's height comes from a custom property now
    // (#507), and the popover's top-layer entry can round a box by a
    // fraction. A popover that pushed the chips moved them by a whole row.
    expect(Math.abs((await chip.boundingBox())!.y - chipTop)).toBeLessThan(2);
    expect((await panel.boundingBox())!.y + (await panel.boundingBox())!.height)
        .toBeLessThanOrEqual((await row().boundingBox())!.y + 1);

    await page.keyboard.press("Escape");
    await expect(panel).toBeHidden();
    await expect(adjust).toHaveAttribute("aria-expanded", "false");

    // Adjust opens on Original: own size, full quality.
    await adjust.click();
    await expect(panel).toBeVisible();
    await expect(panel.getByLabel("Keep each photo’s own size, only compress it")).toBeChecked();

    await panel.getByLabel("Keep each photo’s own size, only compress it").uncheck();
    await panel.getByLabel("Longest side").fill("1600");
    await panel.getByLabel("Quality").fill("60");

    await expect(panel.locator("[data-image-size-edge-label]")).toHaveText("1600 px");
    await expect(panel.locator("[data-image-size-quality-label]")).toHaveText("60 %");
    await expect(panel.locator("[data-image-size-estimate]")).toContainText("→ ≈");

    await panel.getByRole("button", { name: "Apply to all images" }).click();

    // A Custom segment, chosen, with its numbers; the photo is 1600 wide.
    await expect(row().getByRole("radio", { name: "Custom" })).toHaveAttribute("aria-checked", "true");
    await expect(row().locator("[data-image-size-custom]")).toHaveText("1600 px · 60 %");
    await expect.poll(() => servedSize(page, partId), SLOW).toEqual([1600, 1067]);
    await expect(row().locator("[data-image-size-total]")).toContainText("→");
    const customSize = Number(await chip.getAttribute("data-part-size"));
    expect(customSize).toBeLessThan(fullSize);

    // A preset's numbers select the preset.
    await row().getByRole("button", { name: "Adjust size and quality" }).click();
    await row().locator("[data-image-size-panel]").getByRole("button", { name: "Back to Medium" }).click();
    await row().locator("[data-image-size-panel]").getByRole("button", { name: "Apply to all images" }).click();

    await expect(row().getByRole("radio", { name: "Medium" })).toHaveAttribute("aria-checked", "true");
    await expect(row().getByRole("radio", { name: /^Custom/ })).toHaveCount(0);
    await expect.poll(() => servedSize(page, partId), SLOW).toEqual([1280, 853]);

    // Own size, only compressed: same pixels, fewer bytes.
    await row().getByRole("button", { name: "Adjust size and quality" }).click();
    await row().locator("[data-image-size-panel]").getByLabel("Keep each photo’s own size, only compress it").check();
    await row().locator("[data-image-size-panel]").getByLabel("Quality").fill("50");
    await row().locator("[data-image-size-panel]").getByRole("button", { name: "Apply to all images" }).click();

    await expect(row().getByRole("radio", { name: "Custom" })).toHaveAttribute("aria-checked", "true");
    await expect(row().locator("[data-image-size-custom]")).toHaveText("Own size · 50 %");
    await expect.poll(() => servedSize(page, partId), SLOW).toEqual([2400, 1600]);
    await expect.poll(async () => Number(await chip.getAttribute("data-part-size"))).toBeLessThan(fullSize);

    await deleteDraft(dock);
});

/**
 * Writing gets the room: clicking into the text folds the attachments and the
 * Image size row to one line with the count, the size and the image size in
 * force. A click on that line brings the strip back, and so does adding a
 * file.
 */
test("the attachment strip folds to one line while writing", async ({ page }) => {
    // Fifteen uploads, each with its image-size answer held back below.
    test.slow();

    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');
    const strip = dock.locator('[data-compose--compose-target="attachments"]');
    const summary = strip.locator("[data-attachments-summary]");
    const fileInput = dock.locator('input[data-compose--compose-target="fileInput"]');

    await expect(editor).toBeVisible();
    await editor.click();
    await editor.fill("photos, and room to write about them");

    await fileInput.setInputFiles({ name: "e2e-fold-1.jpg", mimeType: "image/jpeg", buffer: await photo(page, 2400, 1600) });
    await expect(dock.locator("[data-compose-part]")).toHaveCount(1);
    await fileInput.setInputFiles({ name: "e2e-fold-2.jpg", mimeType: "image/jpeg", buffer: await photo(page, 1600, 2400) });
    await expect(dock.locator("[data-compose-part]")).toHaveCount(2);

    await strip.getByRole("radio", { name: "Medium" }).click();
    await expect(strip.getByRole("radio", { name: "Medium" })).toHaveAttribute("aria-checked", "true");

    // Into the text: one line, the chips and the row out of the way.
    await expect(summary).toBeHidden();
    await editor.click();

    await expect(summary).toBeVisible();
    await expect(summary).toContainText("2 files");
    await expect(summary).toContainText("→");
    await expect(summary).toContainText("Medium");
    await expect(dock.locator("[data-compose-part]").first()).toBeHidden();
    await expect(strip.locator('[data-compose--compose-target="imageSize"]')).toBeHidden();
    expect((await summary.boundingBox())!.height).toBeLessThanOrEqual(40);

    // Back: the whole strip.
    await summary.click();
    await expect(summary).toBeHidden();
    await expect(dock.locator("[data-compose-part]").first()).toBeVisible();

    // Adding a file while folded shows the strip with it.
    await editor.click();
    await expect(summary).toBeVisible();
    await fileInput.setInputFiles({ name: "e2e-fold.txt", mimeType: "text/plain", buffer: Buffer.from("notes") });
    await expect(dock.locator("[data-compose-part]")).toHaveCount(3);
    await expect(summary).toBeHidden();
    await expect(dock.locator("[data-compose-part]").filter({ hasText: "e2e-fold.txt" })).toBeVisible();

    // A dozen files: the chips scroll inside a strip of capped height, and
    // there is still text to click into. Hide folds it by hand.
    //
    // Every upload is followed by an image-size request that redraws the strip
    // too, and added one after another their answers overlap. The answers are
    // held back here, so an older one lands after a newer one every time: it
    // used to put back a strip without the file just added. The number of
    // chips after each redraw may only grow.
    let sizing = 0;
    let lastSizing = Date.now();

    await page.route("**/compose/image-size/*", async (route) => {
        sizing++;
        lastSizing = Date.now();

        try {
            const response = await route.fetch();

            await new Promise((resolve) => setTimeout(resolve, 400));
            await route.fulfill({ response });
        } finally {
            sizing--;
            lastSizing = Date.now();
        }
    });
    await strip.evaluate((element) => {
        const counts: number[] = [];

        new MutationObserver(() => counts.push(element.querySelectorAll("[data-compose-part]").length))
            .observe(element, { childList: true });
        (window as unknown as { chipCounts: number[] }).chipCounts = counts;
    });

    for (let i = 0; i < 12; i++) {
        await fileInput.setInputFiles({ name: `e2e-many-${i}.txt`, mimeType: "text/plain", buffer: Buffer.from(`file ${i}`) });
        await expect(dock.locator("[data-compose-part]")).toHaveCount(4 + i);
    }

    // Settled: no image-size request for a second. The strip's requests go
    // one after another, so the gaps between them are far shorter than that.
    await expect.poll(() => 0 === sizing && Date.now() - lastSizing > 1000, { timeout: 30_000 }).toBe(true);
    await page.unroute("**/compose/image-size/*");

    const counts = await page.evaluate(() => (window as unknown as { chipCounts: number[] }).chipCounts);

    expect(counts, "no redraw puts back a strip with fewer files").toEqual([...counts].sort((a, b) => a - b));
    await expect(dock.locator("[data-compose-part]")).toHaveCount(15);

    const chips = strip.locator("[data-attachments-chips]");
    expect((await chips.boundingBox())!.height).toBeLessThanOrEqual(152);
    expect(await chips.evaluate((el) => el.scrollHeight > el.clientHeight)).toBe(true);
    expect((await dock.locator('[data-compose--compose-target="scroller"]').boundingBox())!.height).toBeGreaterThan(100);

    await strip.getByRole("button", { name: "Hide the attachments" }).click();
    await expect(summary).toBeVisible();
    await expect(summary).toBeFocused();
    await expect(summary).toContainText("15 files");

    await deleteDraft(dock);
});

/**
 * A draft whose first attachment is not a picture opens like any other.
 *
 * It did not: the row's list of pictures was encoded as an object when the
 * pictures were not the draft's first parts, the row threw while connecting,
 * and the window's setup stopped there — To came up as a bare multi-select
 * with the recipient highlighted in it, found on prod with a PDF ahead of a
 * dozen photos.
 */
test("a draft with a file before its photos reopens with a working To field", async ({ page }) => {
    const subject = `e2e pdf first ${Date.now()}`;

    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const editor = dock.locator('[data-compose--compose-toolbar-target="editor"]');
    const fileInput = dock.locator('input[data-compose--compose-target="fileInput"]');

    await expect(editor).toBeVisible();
    await dock.locator("[data-compose--compose-target='toField'] .ts-control input").first().fill("pdf-first@example.test");
    await dock.locator("[data-compose--compose-target='toField'] .ts-control input").first().press("Enter");
    await dock.getByPlaceholder("Subject").fill(subject);
    await editor.click();
    await editor.fill("a letter, then the photos");

    await fileInput.setInputFiles({ name: "CoverLetter.txt", mimeType: "text/plain", buffer: Buffer.from("Dear …") });
    await expect(dock.locator("[data-compose-part]")).toHaveCount(1);
    await fileInput.setInputFiles({ name: "e2e-after.jpg", mimeType: "image/jpeg", buffer: await photo(page, 1200, 800) });
    await expect(dock.locator("[data-compose-part]")).toHaveCount(2);

    const errors: string[] = [];
    page.on("pageerror", (error) => errors.push(error.message));

    // Reopened from Drafts: the window is rendered with both parts in it.
    await page.goto("/mail/drafts");
    await page.locator("#message-list li").filter({ hasText: subject }).first().click();

    await expect(dock.locator("[data-compose--compose-target='toField'] .ts-control").first()).toBeVisible();
    await expect(dock.locator("[data-compose--compose-target='toField'] .ts-control").first().locator(".item")).toContainText("pdf-first@example.test");
    // A list, whatever came first. Read from the row's data rather than
    // from what it draws, which depends on the size picked.
    expect(await dock.locator('[data-compose--compose-target="imageSize"]').getAttribute("data-image-parts")).toMatch(/^\[/);
    expect(errors).toEqual([]);

    await deleteDraft(dock);
});

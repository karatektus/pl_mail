import type { Locator, Page } from "@playwright/test";
import { test, expect } from "./support/test";
import { consoleCommand, consoleOutput, login, seedUser } from "./support/config";

/**
 * Pictures in a signature (#1354), from the browser's side.
 *
 * The work happens in the browser, as in the compose window (#515,
 * compose-image-edit.spec.ts): the editor writes a recipe on the <img> and
 * makes the picture's bytes from the original. Here the bytes live in the
 * signature itself, as data:, so the checks are on the picture in the editor —
 * its attributes and its pixels — and, at the far end, on the mail that goes
 * out, where it has to be an inline part with a Content-ID.
 *
 * A person of its own per test: the signature is in every compose window the
 * worker's shared user opens.
 */
test.use({ storageState: { cookies: [], origins: [] } });

test.setTimeout(120_000);

const DOCK = "#compose_dock";
const EDITOR = '[data-compose--compose-toolbar-target="editor"]';

test("a picture added with the button is kept in the signature at twice its width, and goes out as an inline part", async ({ page }) => {
    const email = await person(page);
    const { form, editor } = await signatureEditor(page);

    await editor.click();
    await editor.pressSequentially("Ada Lovelace");
    await addPicture(page, form, 1200, 800);

    const image = editor.locator("img");

    // Shown 240 wide, written with twice the pixels, the JPEG still a JPEG.
    await expect(image).toHaveAttribute("width", "240");
    await expect(image).toHaveAttribute("src", /^data:image\/jpeg;base64,/);
    expect(await natural(image)).toEqual([480, 320]);
    await expect(form.locator('input[name="signature"]')).toHaveValue(/data:image\/jpeg;base64,/);

    await form.getByRole("button", { name: "Save signature" }).click();
    await expect(page.getByText("Saved.")).toBeVisible();

    // Stored: back after a reload, at the same width, with nothing of the
    // recipe left on it.
    await page.reload();

    const stored = (await signatureEditor(page)).editor.locator("img");

    await expect(stored).toHaveAttribute("width", "240");
    await expect(stored).toHaveAttribute("src", /^data:image\/jpeg;base64,/);
    expect(await natural(stored)).toEqual([480, 320]);

    // And in the mail: a related part with a Content-ID, referenced by cid:.
    const subject = `Signed with a picture ${Date.now()}`;

    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const to = page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();

    await to.fill("friend@example.test");
    await to.press("Enter");
    await page.locator(`${DOCK} [data-compose--compose-target="subject"]`).fill(subject);
    await expect(page.locator(`${DOCK} ${EDITOR} [data-pl-signature] img`)).toBeAttached();
    await page.locator(`${DOCK} ${EDITOR}`).press("Control+Home");
    await page.locator(`${DOCK} ${EDITOR}`).pressSequentially("The engine works.");
    await page.locator(`${DOCK} [data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]`).click();
    await expect(page.locator(`${DOCK} .compose-window`)).toHaveCount(0, { timeout: 15000 });
    await page.waitForTimeout(9000);

    const wire = consoleOutput(`app:test:finish-send --email=${email} --subject="${subject}"`);

    expect(wire).toMatch(/Content-Type: image\/jpeg/i);
    expect(wire).toMatch(/Content-ID: <[^>]+>/i);
    expect(wire).not.toContain("data:image/jpeg");
    expect(decoded(wire)).toMatch(/<img[^>]+src=3D"cid:|<img[^>]+src="cid:/);
});

test("turn, crop and a dragged corner work as in the compose window, from the original", async ({ page }) => {
    await person(page);

    const { form, editor } = await signatureEditor(page);

    await editor.click();
    await addPicture(page, form, 1200, 800);

    const image = editor.locator("img");
    const bar = form.locator("[data-image-bar]");

    await image.click();
    await expect(bar).toBeVisible();
    // The bytes follow the width here: no Small … Full size.
    await expect(bar.getByRole("button", { name: "Small" })).toHaveCount(0);

    await bar.getByRole("button", { name: "Rotate right" }).click();
    await expect(editor.locator("img")).toHaveAttribute("data-pl-rotate", "90");
    // A turn keeps the height it is shown at, as in the compose window: 160
    // wide and 240 high, so 320 × 480 pixels.
    await expect(editor.locator("img")).toHaveAttribute("width", "160");
    await expect.poll(() => natural(editor.locator("img"))).toEqual([320, 480]);

    // Crop the top-left quarter of the turned picture (800 × 1200).
    await editor.locator("img").click();
    await bar.getByRole("button", { name: "Crop" }).click();

    const dialog = page.locator("[data-image-crop-dialog]");

    await expect(dialog).toBeVisible();
    await expect.poll(() => dialog.locator("[data-crop-image]").evaluate((img: HTMLImageElement) => img.naturalWidth)).toBeGreaterThan(0);

    const stage = (await dialog.locator("[data-crop-stage]").boundingBox())!;
    const corner = (await dialog.locator('[data-crop-handle="se"]').boundingBox())!;

    await page.mouse.move(corner.x + corner.width / 2, corner.y + corner.height / 2);
    await page.mouse.down();
    await page.mouse.move(stage.x + stage.width / 2 - corner.width / 2, stage.y + stage.height / 2 - corner.height / 2, { steps: 5 });
    await page.mouse.up();
    await dialog.getByRole("button", { name: "Crop" }).click();
    await expect(dialog).toBeHidden();
    await expect(editor.locator("img")).toHaveAttribute("data-pl-crop", /^0,0,0\.\d+,0\.\d+$/);

    // Cropping keeps the scale: about 80 wide now, so about 160 × 240 pixels.
    const cropped = Number(await editor.locator("img").getAttribute("width"));

    expect(Math.abs(cropped - 80)).toBeLessThan(6);
    await expect.poll(async () => {
        const [w, h] = await natural(editor.locator("img"));

        return Math.abs(w - cropped * 2) <= 2 && Math.abs(h - 240) < 15;
    }).toBe(true);

    // Dragged wider: the bytes follow, made again from the original rather
    // than blown up from the small copy.
    await editor.locator("img").click();

    const handle = form.locator('[data-image-handle="se"]');
    const box = (await handle.boundingBox())!;

    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2 + 60, box.y + 10, { steps: 5 });
    await page.mouse.up();

    const width = Number(await editor.locator("img").getAttribute("width"));

    expect(width).toBeGreaterThan(cropped + 40);
    await expect.poll(async () => Math.abs((await natural(editor.locator("img")))[0] - width * 2)).toBeLessThanOrEqual(2);

    // Undo takes the drag back, pixels and all.
    await editor.focus();
    await page.keyboard.press("ControlOrMeta+z");
    await expect(editor.locator("img")).toHaveAttribute("width", String(cropped));
    await expect.poll(async () => Math.abs((await natural(editor.locator("img")))[0] - cropped * 2)).toBeLessThanOrEqual(2);

    await expect(form.locator('input[name="signature"]')).toHaveValue(/data-pl-crop/);
});

test("a picture a signature cannot carry is refused, and says so", async ({ page }) => {
    await person(page);

    const { form, editor } = await signatureEditor(page);

    await editor.click();
    await form.locator('input[type="file"]').setInputFiles({
        name: "logo.svg",
        mimeType: "image/svg+xml",
        buffer: Buffer.from('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>'),
    });

    await expect(page.getByText("Only PNG, JPEG, GIF and WebP pictures can go in a signature.")).toBeVisible();
    await expect(editor.locator("img")).toHaveCount(0);
});

/** A signed-in person of this test's own, with an account to sign. */
async function person(page: Page): Promise<string> {
    const email = `sigpic-${Date.now()}-${Math.floor(Math.random() * 1e6)}@plmail.test`;

    seedUser({ email, password: email });
    consoleCommand(`app:test:seed-mail --email=${email} --sendable`);
    await login(page, email, email);

    return email;
}

async function signatureEditor(page: Page): Promise<{ form: Locator; editor: Locator }> {
    await page.goto("/settings/signature");

    const form = page.locator('form[action$="/signature"]').first();
    const editor = form.locator(EDITOR);

    await expect(editor).toBeVisible();

    return { form, editor };
}

async function addPicture(page: Page, form: Locator, width: number, height: number): Promise<void> {
    await form.locator('input[type="file"]').setInputFiles({
        name: "photo.jpg",
        mimeType: "image/jpeg",
        buffer: await photo(page, width, height),
    });

    const image = form.locator(`${EDITOR} img`);

    await expect(image).toHaveCount(1, { timeout: 15_000 });
    await expect.poll(() => image.evaluate((img: HTMLImageElement) => (img.complete ? img.naturalWidth : 0))).toBeGreaterThan(0);
}

/** The pixels the picture now holds, once they have loaded. */
async function natural(image: Locator): Promise<[number, number]> {
    return image.evaluate(async (img: HTMLImageElement) => {
        await img.decode().catch(() => {});

        return [img.naturalWidth, img.naturalHeight] as [number, number];
    });
}

/** A noisy JPEG, as compose-image-edit.spec.ts makes one. */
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

/** The mail with quoted-printable soft breaks joined, so a tag reads in one piece. */
function decoded(wire: string): string {
    return wire.replace(/=\r?\n/g, "");
}

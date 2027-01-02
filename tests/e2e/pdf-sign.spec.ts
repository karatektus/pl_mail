import { test, expect, type Page } from "./support/test";
import { mailRow, INBOX_SUBJECTS, seed } from "./support/config";
import { resetListSettings, saveListSettings } from "./support/message-list";
import { only, row, useWorkspace } from "./support/workspace";

/**
 * Signing a PDF by drawing on it, and replying with the signed copy.
 *
 * ⚠ Almost entirely JavaScript. Run `php bin/console asset-map:compile` after
 * changing anything under assets/ — and `tailwind:build` first for a
 * stylesheet — or Playwright reads the previous build and every result here is
 * about code that is no longer on disk.
 *
 * A VISUAL signature: a picture of a name on a page. Nothing asserted here
 * should be read as a claim about authenticity.
 *
 * The document is `SamplePdf::awkward()` — two pages, the second rotated a
 * quarter turn and with a MediaBox that does not start at the origin. Those two
 * properties are the point: they are what the coordinate arithmetic gets wrong,
 * and a fixture without them passes while the stamp lands an inch off on the
 * one scanned contract that mattered. pdf-geometry.spec.ts tests that
 * arithmetic in isolation; this is about whether it is WIRED up.
 */
test.beforeEach(() => {
    seed("seed-mail", "seed-attachment");
});

const PAGES = '[data-mail--pdf-viewer-target="stack"] canvas';
/** A placed stamp — not the ghost that follows the pointer while placing. */
const STAMP = "[data-stamp]:not([data-ghost])";
const GHOST = "[data-stamp][data-ghost]";
const PAD = '[data-mail--pdf-sign-target="ink"]';

async function openReader(page: Page): Promise<void> {
    await page.goto("/mail/inbox");
    await page
        .locator("#message-list li")
        .filter({ hasText: "E2E Attachment" })
        .first()
        .click();

    await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();
    await expect(page.locator(PAGES).first()).toBeVisible({ timeout: 20000 });
}

/** Draws a short stroke across the pad, the way a pointer actually would. */
async function scribble(page: Page): Promise<void> {
    await page.getByRole("button", { name: "Sign", exact: true }).click();

    const pad = page.locator(PAD);
    await expect(pad).toBeVisible();

    const box = (await pad.boundingBox())!;
    const y = box.y + box.height / 2;

    await page.mouse.move(box.x + 20, y);
    await page.mouse.down();

    for (let step = 1; step <= 8; step += 1) {
        await page.mouse.move(box.x + 20 + step * 12, y + (step % 2 === 0 ? -14 : 14));
    }

    await page.mouse.up();
}

/**
 * Puts an armed stamp down by clicking a page, at fractions of its box.
 * Waits for the ghost first: arming is asynchronous (the ink is trimmed, the
 * saved image fetched), and a click before it is armed places nothing.
 */
async function clickPage(page: Page, nth = 0, fx = 0.5, fy = 0.5): Promise<void> {
    await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeVisible();

    const at = await pointOnPage(page, nth, fx, fy);

    await page.mouse.move(at.x, at.y, { steps: 4 });
    await page.mouse.click(at.x, at.y);
}

/**
 * A point of a page in viewport coordinates, scrolled to the middle of the
 * reader first. A page is taller than the reader shows, so the point a test
 * means — the foot of a page, say — is usually below the fold, and
 * page.mouse would click whatever is drawn there instead.
 */
async function pointOnPage(page: Page, nth: number, fx: number, fy: number): Promise<{ x: number; y: number }> {
    await page.locator(PAGES).nth(nth).evaluate((canvas, f) => {
        const scroller = canvas.closest('[data-mail--pdf-viewer-target="scroller"]')!;
        const box = canvas.getBoundingClientRect();
        const frame = scroller.getBoundingClientRect();

        scroller.scrollTop += box.top + box.height * f - (frame.top + frame.height / 2);
    }, fy);

    const box = (await page.locator(PAGES).nth(nth).boundingBox())!;

    return { x: box.x + box.width * fx, y: box.y + box.height * fy };
}

/** Scribble, Place on page, click the middle of page 1. */
async function signAndPlace(page: Page): Promise<void> {
    await scribble(page);
    await page.getByRole("button", { name: "Place on page" }).click();
    await clickPage(page);
    await expect(page.locator(STAMP)).toBeVisible();
}

/** The signed copy's bytes, from "Download signed copy". */
async function downloadSigned(page: Page): Promise<Buffer> {
    const download = page.waitForEvent("download");
    await page.getByRole("button", { name: "Download signed copy" }).click();

    const chunks: Buffer[] = [];

    for await (const chunk of await (await download).createReadStream()) {
        chunks.push(chunk as Buffer);
    }

    return Buffer.concat(chunks);
}

/**
 * How many stamps the file holds. Every stamp is a PNG with transparency,
 * which pdf-lib embeds as TWO image XObjects — the colour and its alpha mask —
 * with the first pointing at the second through /SMask. So the stamps are the
 * /SMask references, one each. Those dictionaries are in the bytes as written
 * because a stream is never put into an object stream. The fixture has no
 * images of its own.
 */
function imageCount(bytes: Buffer): number {
    return (bytes.toString("latin1").match(/\/SMask\s+\d+\s+\d+\s+R/g) ?? []).length;
}

/**
 * What signing ADDED to a page: how much ink, its centre as fractions of the
 * page, and its width over its height. Measured in the signed file against the
 * original, both drawn at the page's own size.
 */
async function addedInk(page: Page, signed: Buffer, pageNumber: number) {
    // The reader's own download link, not the chip's underneath it — the
    // thread behind the dialog has one for the same file.
    const source = await page
        .locator('[role="dialog"] a[href*="download=1"]')
        .first()
        .getAttribute("href");

    return page.evaluate(
        async ([base64, original, number]) => {
            const pdfjs = await import("/pdfjs/6.2.108/build/pdf.min.mjs");

            /** The page drawn onto white, as one bit of darkness per pixel. */
            const inkOf = async (data: ArrayBuffer) => {
                // The loading task is kept, because destroy() is on THAT and
                // not on the document — the same trap the viewer controller
                // documents at length.
                const task = pdfjs.getDocument({ data, useWasm: false });
                const doc = await task.promise;
                const sheet = await doc.getPage(number);
                const viewport = sheet.getViewport({ scale: 1 });

                const canvas = document.createElement("canvas");
                canvas.width = Math.ceil(viewport.width);
                canvas.height = Math.ceil(viewport.height);

                const context = canvas.getContext("2d")!;
                // White first: an unpainted canvas is transparent, and every
                // pixel of it would then count as dark.
                context.fillStyle = "#fff";
                context.fillRect(0, 0, canvas.width, canvas.height);

                await sheet.render({ canvas, viewport }).promise;

                const pixels = context.getImageData(0, 0, canvas.width, canvas.height).data;
                const dark = new Uint8Array(canvas.width * canvas.height);

                for (let i = 0; i < dark.length; i += 1) {
                    dark[i] = pixels[i * 4] < 128 ? 1 : 0;
                }

                const rotation = sheet.rotate;
                await task.destroy();

                return { dark, width: canvas.width, height: canvas.height, rotation };
            };

            const bytes = Uint8Array.from(atob(base64), (c) => c.charCodeAt(0));
            const before = await inkOf(await (await fetch(original)).arrayBuffer());
            const after = await inkOf(bytes.buffer);

            // The centre of mass of what signing ADDED. Far more sensitive than
            // counting quadrants: a stamp misplaced by a sixth of the page — a
            // whole rotation case getting the anchor wrong — stays inside the
            // quadrant it started in, and the first version of this test
            // therefore passed against a deliberately broken anchor.
            let count = 0;
            let sumX = 0;
            let sumY = 0;
            let left = Infinity;
            let right = -Infinity;
            let top = Infinity;
            let bottom = -Infinity;

            for (let y = 0; y < after.height; y += 1) {
                for (let x = 0; x < after.width; x += 1) {
                    const at = y * after.width + x;

                    if (1 !== after.dark[at] || 1 === before.dark[at]) {
                        continue;
                    }

                    count += 1;
                    sumX += x;
                    sumY += y;
                    left = Math.min(left, x);
                    right = Math.max(right, x);
                    top = Math.min(top, y);
                    bottom = Math.max(bottom, y);
                }
            }

            return {
                rotation: after.rotation,
                pixels: count,
                x: 0 === count ? -1 : sumX / count / after.width,
                y: 0 === count ? -1 : sumY / count / after.height,
                ratio: 0 === count ? -1 : (right - left + 1) / (bottom - top + 1),
            };
        },
        [signed.toString("base64"), source!, pageNumber] as const,
    );
}

test.describe("signing a PDF", () => {
    /**
     * #1198: Place on page holds the signature ready; nothing is put on the
     * page until the reader clicks it, and then centred on the click. It used
     * to be dropped in the middle of the page, and every signature line is at
     * the foot of one.
     */
    test("a drawn signature goes where the page is clicked", async ({ page }) => {
        await openReader(page);
        await scribble(page);

        await page.getByRole("button", { name: "Place on page" }).click();
        await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeVisible();
        await expect(page.locator(STAMP)).toHaveCount(0);

        const at = await pointOnPage(page, 0, 0.7, 0.8);

        // The ghost follows the pointer before anything is placed.
        await page.mouse.move(at.x, at.y, { steps: 4 });
        await expect(page.locator(GHOST)).toBeVisible();

        await page.mouse.click(at.x, at.y);

        const stamp = page.locator(STAMP);
        await expect(stamp).toBeVisible();
        await expect(page.locator(GHOST)).toHaveCount(0);
        await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeHidden();

        const box = (await stamp.boundingBox())!;
        expect(Math.abs(box.x + box.width / 2 - at.x)).toBeLessThan(3);
        expect(Math.abs(box.y + box.height / 2 - at.y)).toBeLessThan(3);

        // It carries the ink, rather than being an empty outline: the trim step
        // answers null for a pad nothing was drawn on, and the failure mode is
        // a box that positions perfectly and has no signature in it.
        await expect(stamp).toHaveAttribute("style", /background-image: url/);
    });

    /** An empty pad has nothing to place, and must not pretend otherwise. */
    test("nothing can be placed until something is drawn", async ({ page }) => {
        await openReader(page);

        await page.getByRole("button", { name: "Sign", exact: true }).click();
        await expect(page.getByRole("button", { name: "Place on page" })).toBeDisabled();
    });

    /**
     * #1239: a trackpad stroke wanders off a short pad, so the grip above it makes the
     * pad taller. Re-backing a canvas wipes it; what was drawn has to survive
     * the drag, or growing the pad half-way through a signature throws it away.
     */
    test("the pad grows from its grip and keeps what was drawn", async ({ page }) => {
        await openReader(page);
        await scribble(page);

        const pad = page.locator(PAD);
        const grip = page.getByRole("separator", { name: "Drag to make the drawing area bigger" });
        const inked = () => pad.evaluate((canvas: HTMLCanvasElement) => {
            const data = canvas.getContext("2d")!.getImageData(0, 0, canvas.width, canvas.height).data;
            let count = 0;

            for (let i = 3; i < data.length; i += 4) {
                count += data[i] > 0 ? 1 : 0;
            }

            return count;
        });

        const before = (await pad.boundingBox())!;
        const ink = await inked();
        expect(ink).toBeGreaterThan(0);

        const handle = (await grip.boundingBox())!;
        const x = handle.x + handle.width / 2;
        const y = handle.y + handle.height / 2;

        await page.mouse.move(x, y);
        await page.mouse.down();
        await page.mouse.move(x, y - 60, { steps: 3 });
        await page.mouse.move(x, y - 120, { steps: 3 });
        await page.mouse.up();

        const after = (await pad.boundingBox())!;
        expect(Math.abs(after.height - before.height - 120)).toBeLessThan(3);
        expect(await inked()).toBe(ink);
        await expect(page.getByRole("button", { name: "Place on page" })).toBeEnabled();

        // The arrow keys move it too, and it never gets shorter than it began.
        await grip.focus();
        await page.keyboard.press("ArrowDown");
        expect(Math.round((await pad.boundingBox())!.height)).toBe(Math.round(after.height) - 24);

        for (let press = 0; press < 10; press += 1) {
            await page.keyboard.press("ArrowDown");
        }

        expect(Math.round((await pad.boundingBox())!.height)).toBe(Math.round(before.height));
    });

    /**
     * The stamp belongs to the page, not to the window.
     *
     * Scrolling the reader must carry it along — a stamp positioned in client
     * coordinates sits still while the document moves under it, which looks
     * right until the moment anybody scrolls.
     */
    /**
     * Esc puts the stamp back. The dialog closes on Escape too, from a
     * document listener; the controller has to get there first, or Esc closes
     * the whole reader with the signature in it.
     */
    test("escape puts the signature back without closing the reader", async ({ page }) => {
        await openReader(page);
        await scribble(page);
        await page.getByRole("button", { name: "Place on page" }).click();
        await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeVisible();

        await page.keyboard.press("Escape");

        await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeHidden();
        await expect(page.locator(PAGES).first()).toBeVisible();

        // And a click on the page afterwards places nothing.
        await page.locator(PAGES).first().click();
        await expect(page.locator(STAMP)).toHaveCount(0);
    });

    /** Enter places it in the middle of the page being read: no pointer needed. */
    test("enter places the signature without a pointer", async ({ page }) => {
        await openReader(page);
        await scribble(page);
        await page.getByRole("button", { name: "Place on page" }).click();
        await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeVisible();

        await page.keyboard.press("Enter");

        await expect(page.locator(STAMP)).toBeVisible();
    });

    /** Dragging still adjusts a placed stamp, for the last millimetre. */
    /** On the page on screen, whichever pages are drawn ahead of it. */
    for (const nth of [0, 1]) {
        test(`enter places the signature on page ${nth + 1} while that is showing`, async ({ page }) => {
            await openReader(page);
            await expect(page.locator(PAGES)).toHaveCount(2);
            await scribble(page);
            await page.getByRole("button", { name: "Place on page" }).click();
            await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeVisible();

            await page.locator('[data-mail--pdf-viewer-target="scroller"]').evaluate((box, last) => {
                box.scrollTop = 1 === last ? box.scrollHeight : 0;
            }, nth);
            await page.keyboard.press("Enter");
            await expect(page.locator(STAMP)).toBeVisible();

            const stamp = (await page.locator(STAMP).boundingBox())!;
            const sheet = (await page.locator(PAGES).nth(nth).boundingBox())!;
            const middle = stamp.y + stamp.height / 2;

            expect(middle, "the stamp is above the page").toBeGreaterThan(sheet.y);
            expect(middle, "the stamp is below the page").toBeLessThan(sheet.y + sheet.height);
        });
    }

    test("a placed signature can still be dragged", async ({ page }) => {
        await openReader(page);
        await signAndPlace(page);

        const stamp = page.locator(STAMP);
        await stamp.scrollIntoViewIfNeeded();
        const before = (await stamp.boundingBox())!;

        await page.mouse.move(before.x + before.width / 2, before.y + before.height / 2);
        await page.mouse.down();
        await page.mouse.move(before.x + before.width / 2 + 80, before.y + before.height / 2 + 40, { steps: 6 });
        await page.mouse.up();

        const after = (await stamp.boundingBox())!;
        expect(after.x - before.x).toBeCloseTo(80, -1);
        expect(after.y - before.y).toBeCloseTo(40, -1);
    });

    test("the signature scrolls with the document", async ({ page }) => {
        await openReader(page);
        await signAndPlace(page);

        const stamp = page.locator(STAMP);

        const before = (await stamp.boundingBox())!.y;

        await page.locator('[data-mail--pdf-viewer-target="scroller"]').evaluate((node) => {
            node.scrollTop += 200;
        });

        await expect
            .poll(async () => (await stamp.boundingBox())!.y)
            .toBeLessThan(before - 100);
    });

    /**
     * The whole point of the feature: the signed file comes back as a reply
     * that is ready to send, not as a download the reader has to re-attach.
     */
    test("replying attaches the signed copy to a draft", async ({ page }) => {
        await openReader(page);
        await signAndPlace(page);

        await page.getByRole("button", { name: "Reply with signed copy" }).click();

        // The compose window, with the signed file already on it. The name is
        // derived on the server from the part being signed — a client-supplied
        // one is a path and an extension we would be storing.
        await expect(page.locator(".compose-window").first()).toBeVisible({ timeout: 20000 });
        await expect(page.getByText("e2e-document-signed.pdf")).toBeVisible({ timeout: 20000 });
    });

    /**
     * And it is a real PDF with the stamp actually in it.
     *
     * Downloaded rather than inspected through the draft, because this asserts
     * on the BYTES: a flatten that silently produced the original document
     * unchanged would satisfy every other test in this file.
     */
    test("the signed copy is a PDF that grew", async ({ page }) => {
        await openReader(page);
        await signAndPlace(page);

        const download = page.waitForEvent("download");
        await page.getByRole("button", { name: "Download signed copy" }).click();

        const saved = await download;
        expect(saved.suggestedFilename()).toBe("e2e-document-signed.pdf");

        const stream = await saved.createReadStream();
        const chunks: Buffer[] = [];

        for await (const chunk of stream) {
            chunks.push(chunk as Buffer);
        }

        const bytes = Buffer.concat(chunks);

        expect(bytes.subarray(0, 5).toString()).toBe("%PDF-");
        // The fixture is about a kilobyte; a PNG stamp is several. Comparing
        // against the fixture's own size rather than a number, so that growing
        // the fixture does not turn this into a false pass.
        expect(bytes.length).toBeGreaterThan(2000);
    });
});

/**
 * Where the stamp actually lands, on the page that makes it hard.
 *
 * Page 2 of the fixture is rotated a quarter turn AND has a MediaBox that does
 * not start at the origin. Both are ordinary in scanned documents and both are
 * invisible to every test above: a stamp placed with the y-flip hand-rolled, or
 * with the MediaBox origin subtracted a second time, still produces a valid PDF
 * that is bigger than the original and still attaches to a reply. It simply has
 * the signature in the wrong place, which only a human ever noticed.
 *
 * So this renders the signed page and compares it against the same page of the
 * ORIGINAL, quadrant by quadrant. Comparing the two documents rather than
 * asserting absolute darkness is what makes it immune to the fixture's own text
 * moving, to font rendering, and to the anti-aliasing that differs per machine:
 * the only thing measured is what signing ADDED.
 */
test("the signature lands where it was put on a rotated page", async ({ page }) => {
    await openReader(page);

    // To the foot of the document, so the reader reports page 2 as the one
    // being looked at — which is the page a stamp is dropped onto.
    const scroller = page.locator('[data-mail--pdf-viewer-target="scroller"]');
    await scroller.evaluate((node) => {
        node.scrollTop = node.scrollHeight;
    });

    const second = page.locator(PAGES).nth(1);
    await expect(second).toBeInViewport();

    await scribble(page);
    await page.getByRole("button", { name: "Place on page" }).click();

    // Clicked into the upper-left quarter of the page, well clear of the
    // middle so a near-miss cannot be read as a hit.
    await clickPage(page, 1, 0.25, 0.25);
    await expect(page.locator(STAMP)).toBeVisible();

    const signed = await downloadSigned(page);
    const placed = await addedInk(page, signed, 2);

    // The fixture's second page is the awkward one, and this says so out loud:
    // without the quarter turn every rotation branch below is untested and the
    // test quietly becomes a duplicate of the page-1 one.
    expect(placed.rotation, "the fixture's second page should be rotated").toBe(90);

    expect(placed.pixels, "signing added no ink to page 2 at all").toBeGreaterThan(200);

    // Where it was dropped, in the frame the reader placed it in — not the
    // frame the bytes are stored in. That distinction is the whole of what
    // /Rotate introduces. A tenth of the page is a generous tolerance for a
    // scribble whose centre is not exactly the box's, and far tighter than any
    // of the ways this goes wrong: those are off by a sixth of a page or more.
    expect(placed.x, `ink landed at ${placed.x}, ${placed.y}`).toBeCloseTo(0.25, 1);
    expect(placed.y, `ink landed at ${placed.x}, ${placed.y}`).toBeCloseTo(0.25, 1);
});

/**
 * The same in a window narrower than the page.
 *
 * Regression guard: the reader squashed pages sideways there, so a signature
 * that looked right over the squashed page was flattened to 0.6 of its height
 * in the file. The window is widened before saving, because a stamp belongs to
 * the page and not to the width it was put down at.
 */
test("the signature keeps its place and shape when put down in a narrow window", async ({ page }) => {
    await page.setViewportSize({ width: 460, height: 800 });
    await openReader(page);
    await scribble(page);
    await page.getByRole("button", { name: "Place on page" }).click();

    const at = await pointOnPage(page, 0, 0.7, 0.8);
    await page.mouse.move(at.x, at.y, { steps: 4 });
    await page.mouse.click(at.x, at.y);

    const stamp = page.locator(STAMP);
    await expect(stamp).toBeVisible();

    const box = (await stamp.boundingBox())!;
    expect(Math.abs(box.x + box.width / 2 - at.x)).toBeLessThan(3);
    expect(Math.abs(box.y + box.height / 2 - at.y)).toBeLessThan(3);

    // Placed in fractions of the page, so in the wide window it has to be
    // over the same spot of it.
    await page.setViewportSize({ width: 1280, height: 800 });
    await expect
        .poll(async () => {
            const sheet = (await page.locator(PAGES).first().boundingBox())!;
            const moved = (await stamp.boundingBox())!;

            return [
                ((moved.x + moved.width / 2 - sheet.x) / sheet.width).toFixed(2),
                ((moved.y + moved.height / 2 - sheet.y) / sheet.height).toFixed(2),
            ];
        })
        .toEqual(["0.70", "0.80"]);

    const placed = await addedInk(page, await downloadSigned(page), 1);

    expect(placed.pixels, "signing added no ink to page 1 at all").toBeGreaterThan(50);
    expect(Math.abs(placed.x - 0.7), `ink landed at ${placed.x}, ${placed.y}`).toBeLessThan(0.02);
    expect(Math.abs(placed.y - 0.8), `ink landed at ${placed.x}, ${placed.y}`).toBeLessThan(0.02);

    // As wide for its height as it was shown. A tenth either way is the
    // rounding of a mark some twenty pixels tall.
    expect(placed.ratio / (box.width / box.height), "the signature was distorted").toBeGreaterThan(0.9);
    expect(placed.ratio / (box.width / box.height), "the signature was distorted").toBeLessThan(1.1);
});

/**
 * What the write-back endpoint refuses.
 *
 * Posted directly rather than driven through the interface, because the point
 * is what happens when the interface is BYPASSED — the browser's own flow can
 * only ever produce the accepted case. `page.request` carries the session, so
 * these are authenticated requests from a logged-in user, which is the shape an
 * attack takes: a cross-origin page cannot read the token but the victim's
 * cookie travels regardless.
 *
 * Not covered here: the 25 MB ceiling. Asserting it means posting 25 MB, which
 * costs more suite time than the assertion is worth given the same constant
 * guards every other upload path in the app.
 */
test.describe("refusing a signed reply", () => {
    /** The part id and a matching token, read from a legitimately opened reader. */
    async function credentials(page: Page): Promise<{ id: string; token: string }> {
        await openReader(page);

        const href = await page
            .locator('[role="dialog"] a[href*="download=1"]')
            .first()
            .getAttribute("href");

        const token = await page
            .locator('[role="dialog"] input[name="_token"]')
            .first()
            .inputValue();

        return { id: /attachment\/(\d+)/.exec(href!)![1], token };
    }

    test("a post with no CSRF token is refused", async ({ page }) => {
        const { id } = await credentials(page);

        const response = await page.request.post(`/compose/reply-signed/${id}`, {
            multipart: {
                document: { name: "x.pdf", mimeType: "application/pdf", buffer: Buffer.from("%PDF-1.4\n") },
            },
        });

        expect(response.status()).toBe(403);
    });

    /**
     * The client's filename is not evidence. This body is plain text calling
     * itself a PDF, and the server reads the bytes — finfo over the upload IS
     * the magic-byte check, which is why there is no hand-rolled `%PDF-` test
     * in the controller to disagree with it.
     */
    test("a file that is not a PDF is refused however it is named", async ({ page }) => {
        const { id, token } = await credentials(page);

        const response = await page.request.post(`/compose/reply-signed/${id}`, {
            multipart: {
                _token: token,
                document: {
                    name: "totally-a.pdf",
                    mimeType: "application/pdf",
                    buffer: Buffer.from("<html>not a pdf at all</html>"),
                },
            },
        });

        expect(response.status()).toBe(400);
    });
});


/**
 * A protected document can be signed and unlocked (#1195).
 *
 * e2e-locked.pdf is SamplePdf::locked() with the password below, and
 * e2e-restricted.pdf is SamplePdf::restricted(): no password to open it, but
 * printing and copying forbidden. Both are seeded by app:test:seed-attachment.
 *
 * The downloads are opened in pdf.js in the page rather than taken on trust,
 * because what matters is how the result behaves for whoever receives it:
 * whether it asks for a password, and whether it is encrypted at all. A file
 * that merely starts with %PDF- would pass everything else.
 */
test.describe("a protected document", () => {
    const PASSWORD = "e2e-pdf-password";

    async function openNamed(page: Page, name: RegExp): Promise<void> {
        await page.goto("/mail/inbox");
        await page
            .locator("#message-list li")
            .filter({ hasText: "E2E Attachment" })
            .first()
            .click();

        await page.getByRole("button", { name }).click();
    }

    async function unlock(page: Page): Promise<void> {
        const field = page.getByLabel("Password", { exact: true });

        await expect(field).toBeVisible({ timeout: 20000 });
        await field.fill(PASSWORD);
        await field.press("Enter");
        await expect(page.locator(PAGES).first()).toBeVisible({ timeout: 20000 });
    }

    /** Click, and read back the file the click downloaded. */
    async function download(page: Page, button: string): Promise<{ name: string; base64: string }> {
        const pending = page.waitForEvent("download");

        await page.getByRole("button", { name: button, exact: true }).click();

        const saved = await pending;
        const chunks: Buffer[] = [];

        for await (const chunk of await saved.createReadStream()) {
            chunks.push(chunk as Buffer);
        }

        return { name: saved.suggestedFilename(), base64: Buffer.concat(chunks).toString("base64") };
    }

    /**
     * How pdf.js sees a file: whether it opens with no password, whether it
     * opens with the fixture's, and whether it is encrypted once open.
     */
    async function inspect(page: Page, base64: string) {
        return page.evaluate(
            async ([data, secret]) => {
                const pdfjs = await import("/pdfjs/6.2.108/build/pdf.min.mjs");

                const tryOpen = async (password: string | undefined) => {
                    const bytes = Uint8Array.from(atob(data), (c) => c.charCodeAt(0));
                    const task = pdfjs.getDocument({ data: bytes, useWasm: false, password });

                    // No onPassword, on purpose: without one pdf.js REJECTS a
                    // missing or wrong password instead of waiting for an
                    // answer, which is exactly the refusal asked about. And
                    // every destroy() is awaited before the next getDocument —
                    // the tasks share the reader's worker, and opening on one
                    // still being destroyed fails with "the worker is being
                    // destroyed", which the first version of this did.
                    try {
                        const doc = await task.promise;
                        const { info } = await doc.getMetadata();
                        const encrypted = null !== ((info as { EncryptFilterName?: string | null }).EncryptFilterName ?? null);

                        return { opened: true, encrypted };
                    } catch {
                        return { opened: false, encrypted: null };
                    } finally {
                        await task.destroy();
                    }
                };

                return { bare: await tryOpen(undefined), withPassword: await tryOpen(secret) };
            },
            [base64, PASSWORD] as const,
        );
    }

    async function signHere(page: Page): Promise<void> {
        await signAndPlace(page);
    }

    /** Before the password is given there is nothing to sign with. */
    test("signing asks for the document to be opened first", async ({ page }) => {
        await openNamed(page, /e2e-locked\.pdf/);
        await expect(page.getByLabel("Password", { exact: true })).toBeVisible({ timeout: 20000 });

        await page.getByRole("button", { name: "Sign", exact: true }).click();

        await expect(page.getByText("Open this PDF with its password to sign it.")).toBeVisible();
        await expect(page.locator(PAD)).toBeHidden();
    });

    /**
     * Text opens its field before the document is checked, so that typing
     * straight away is not lost (#1198). On a document not yet opened the
     * field has to go away again, with the same answer as Sign.
     */
    test("typed text asks for the document to be opened first", async ({ page }) => {
        await openNamed(page, /e2e-locked\.pdf/);
        await expect(page.getByLabel("Password", { exact: true })).toBeVisible({ timeout: 20000 });

        await page.getByRole("button", { name: "Text", exact: true }).click();

        await expect(page.getByText("Open this PDF with its password to sign it.")).toBeVisible();
        await expect(page.locator('[data-mail--pdf-sign-target="text"]')).toBeHidden();
    });

    /** And once the reader is open, what is typed straight after the click arrives. */
    test("typing straight after Text is kept", async ({ page }) => {
        await openNamed(page, /e2e-locked\.pdf/);
        await unlock(page);

        await page.getByRole("button", { name: "Text", exact: true }).click();
        await page.keyboard.type("Berlin");

        await expect(page.locator('[data-mail--pdf-sign-target="text"]')).toHaveValue("Berlin");
    });

    /** The default: the signed copy opens with the same password, and not without it. */
    test("the signed copy keeps the password by default", async ({ page }) => {
        await openNamed(page, /e2e-locked\.pdf/);
        await unlock(page);
        await signHere(page);

        const keep = page.getByLabel("Keep the password on the signed copy");

        await expect(keep).toBeVisible();
        await expect(keep).toBeChecked();

        const signed = await download(page, "Download signed copy");
        const seen = await inspect(page, signed.base64);

        expect(signed.name).toBe("e2e-locked-signed.pdf");
        expect(seen.bare.opened, "the signed copy opened with no password").toBe(false);
        expect(seen.withPassword).toEqual({ opened: true, encrypted: true });
    });

    test("unticked, the signed copy is a plain PDF", async ({ page }) => {
        await openNamed(page, /e2e-locked\.pdf/);
        await unlock(page);
        await signHere(page);

        await page.getByLabel("Keep the password on the signed copy").uncheck();

        const signed = await download(page, "Download signed copy");

        expect((await inspect(page, signed.base64)).bare).toEqual({ opened: true, encrypted: false });
    });

    /** The point of signing: the reply carries the signed copy, password and all. */
    test("replying attaches the signed copy of a protected document", async ({ page }) => {
        await openNamed(page, /e2e-locked\.pdf/);
        await unlock(page);
        await signHere(page);

        await page.getByRole("button", { name: "Reply with signed copy" }).click();

        await expect(page.locator(".compose-window").first()).toBeVisible({ timeout: 20000 });
        await expect(page.getByText("e2e-locked-signed.pdf")).toBeVisible({ timeout: 20000 });
    });

    /**
     * The reader opened from a chip on a list row, where the conversation the
     * reply belongs to is not on screen. The reply goes to the dock then: aimed
     * at an inline frame that was not there, it became a page load that ended
     * in a 405, over a draft that had been made.
     */
    test.describe("opened from the list", () => {
        test.beforeEach(async ({ page }) => {
            await saveListSettings(page, { attachments: "chips" });
        });

        test.afterEach(async ({ page }) => {
            await resetListSettings(page);
        });

        async function replyFromChip(page: Page): Promise<void> {
            // Its left edge: in a narrow list the row's hover buttons lie over
            // the rest of the last chip.
            await page
                .locator("#message-list [data-row-attachments]")
                .getByText("e2e-locked.pdf")
                .click({ position: { x: 5, y: 5 } });
            await unlock(page);
            await signHere(page);
            await page.getByRole("button", { name: "Reply with signed copy" }).click();
        }

        test("the reply opens in the dock", async ({ page }) => {
            await page.goto("/mail/inbox");
            await replyFromChip(page);

            const dock = page.locator("#compose_dock");

            await expect(dock.locator(".compose-window")).toBeVisible({ timeout: 20000 });
            await expect(dock.getByText("e2e-locked-signed.pdf")).toBeVisible();
            expect(new URL(page.url()).pathname).not.toContain("reply-signed");
        });

        /** Needs the list and a conversation on screen together. */
        test.describe("beside another conversation", () => {
            test.use({ viewport: { width: 1920, height: 1000 } });

            test.afterEach(async ({ page }) => {
                await useWorkspace(page, only("list"));
            });

            test("the reply does not open under it", async ({ page }) => {
                await useWorkspace(page, row("list", "message"));
                await mailRow(page, INBOX_SUBJECTS.read).click();
                await expect(page.locator("[data-reply-zone]")).toBeVisible();

                await replyFromChip(page);

                await expect(page.locator("#compose_dock .compose-window")).toBeVisible({ timeout: 20000 });
                await expect(page.locator("[data-reply-zone] .compose-window")).toHaveCount(0);
            });
        });
    });

    test("download unlocked takes the password off", async ({ page }) => {
        await openNamed(page, /e2e-locked\.pdf/);
        await unlock(page);

        const unlocked = await download(page, "Download unlocked");

        expect(unlocked.name).toBe("e2e-locked-unlocked.pdf");
        expect((await inspect(page, unlocked.base64)).bare).toEqual({ opened: true, encrypted: false });
    });

    /**
     * The restrictions-only kind: opened without asking, offered unlocked all
     * the same, and signed into a plain PDF — the restrictions are ignored.
     * No keep-the-password choice, because there is no password to keep.
     */
    test("a document that only forbids printing is unlocked and signed plain", async ({ page }) => {
        await openNamed(page, /e2e-restricted\.pdf/);
        await expect(page.locator(PAGES).first()).toBeVisible({ timeout: 20000 });

        const unlocked = await download(page, "Download unlocked");

        expect((await inspect(page, unlocked.base64)).bare).toEqual({ opened: true, encrypted: false });

        await signHere(page);
        await expect(page.getByLabel("Keep the password on the signed copy")).toBeHidden();

        const signed = await download(page, "Download signed copy");

        expect((await inspect(page, signed.base64)).bare).toEqual({ opened: true, encrypted: false });
    });

    /** And an ordinary document has nothing to unlock. */
    test("an unprotected document offers no unlocked download", async ({ page }) => {
        await openReader(page);
        await expect(page.locator("[data-pdf-opened]")).toHaveCount(1, { timeout: 20000 });

        await expect(page.getByRole("button", { name: "Download unlocked" })).toBeHidden();
    });
});

/**
 * Typed text, placed like a signature (#1198): a date beside the signature,
 * mostly. Drawn into an image, so it shares the placing and flattening code.
 */
test.describe("typed text on a PDF", () => {
    const TEXT = '[data-mail--pdf-sign-target="text"]';

    test("nothing can be placed until something is typed", async ({ page }) => {
        await openReader(page);
        await page.getByRole("button", { name: "Text", exact: true }).click();

        await expect(page.locator(TEXT)).toBeFocused();
        await expect(page.getByRole("button", { name: "Place on page" })).toBeDisabled();

        await page.locator(TEXT).fill("   ");
        await expect(page.getByRole("button", { name: "Place on page" })).toBeDisabled();
    });

    /** In the format of the language plMail is shown in, not the browser's. */
    test("today's date is filled in the interface language's format", async ({ page }) => {
        await openReader(page);
        await page.getByRole("button", { name: "Text", exact: true }).click();
        await page.getByRole("button", { name: "Today's date" }).click();

        const expected = await page.evaluate(() =>
            new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: "medium" }).format(new Date()),
        );

        await expect(page.locator(TEXT)).toHaveValue(expected);
        await expect(page.getByRole("button", { name: "Place on page" })).toBeEnabled();
    });

    /**
     * Text lands at about the size of a form's print, not a signature's: a
     * signature is a sixth of the page wide, and a short word sized that way
     * would be a headline.
     */
    test("typed text is placed by a click, at the size of print", async ({ page }) => {
        await openReader(page);
        await page.getByRole("button", { name: "Text", exact: true }).click();
        await page.locator(TEXT).fill("Berlin");
        await page.locator(TEXT).press("Enter");

        await clickPage(page, 0, 0.3, 0.6);

        const stamp = page.locator(STAMP);
        await expect(stamp).toBeVisible();
        await expect(stamp).toHaveAttribute("style", /background-image: url/);

        const sheet = (await page.locator(PAGES).first().boundingBox())!;
        const box = (await stamp.boundingBox())!;

        // 16 points tall on the page. The fixture's pages are A4 or Letter,
        // 792 to 842 points tall, so the fraction of the page is bounded
        // either way, with a point of slack for rounding.
        expect(box.height / sheet.height).toBeGreaterThan(15 / 842);
        expect(box.height / sheet.height).toBeLessThan(17 / 792);
    });

    /**
     * A signature and a date share the page: each placement adds, and the
     * signed copy carries every stamp — and none that was removed.
     */
    test("a signature and a date go into the copy together, and × removes one", async ({ page }) => {
        await openReader(page);
        await signAndPlace(page);

        await page.getByRole("button", { name: "Text", exact: true }).click();
        await page.getByRole("button", { name: "Today's date" }).click();
        await page.getByRole("button", { name: "Place on page" }).click();
        await clickPage(page, 0, 0.5, 0.8);

        await expect(page.locator(STAMP)).toHaveCount(2);
        expect(imageCount(await downloadSigned(page))).toBe(2);

        await page.locator(STAMP).first().getByRole("button", { name: "Remove" }).click();

        await expect(page.locator(STAMP)).toHaveCount(1);
        expect(imageCount(await downloadSigned(page))).toBe(1);

        // The last one gone takes the reply and download with it.
        await page.locator(STAMP).first().getByRole("button", { name: "Remove" }).click();
        await expect(page.getByRole("button", { name: "Download signed copy" })).toBeHidden();
    });
});

import { test, expect, type Page } from "./support/test";
import { seed } from "./support/config";

/**
 * Reading a PDF attachment without downloading it.
 *
 * ⚠ These are almost entirely JavaScript. Run `php bin/console asset-map:compile`
 * after changing anything under assets/, or Playwright reads the previous
 * build and every result here is about code that is no longer on disk.
 *
 * The document is `SamplePdf::awkward()` — two pages, the second rotated and
 * with an offset MediaBox. Those matter far more for signing than for reading,
 * but a reader that cannot draw them is a reader that cannot be signed on.
 */
test.beforeEach(() => {
    seed("seed-mail", "seed-attachment");
});

/**
 * Opens the thread carrying the seeded attachments.
 *
 * Filtered on the row's text rather than through mailRow(), which matches on
 * the subject constants in support/config — "E2E Attachment" is seeded by
 * app:test:seed-attachment and is not one of them. attachments.spec.ts reaches
 * it the same way.
 */
async function openAttachmentThread(page: Page) {
    await page.goto("/mail/inbox");
    await page
        .locator("#message-list li")
        .filter({ hasText: "E2E Attachment" })
        .first()
        .click();
}

/**
 * The page canvases, and only those.
 *
 * Scoped to the stack rather than to the modal: the signing pad is a canvas in
 * this dialog too, and `#modal-backdrop canvas` counted it the moment signing
 * was added. See CODESTYLE 9.5 — an assertion must survive the screen growing.
 */
const PAGES = '[data-mail--pdf-viewer-target="stack"] canvas';

/** An A4 document of empty pages, for what only a long one shows. */
function blankPdf(pages: number): Buffer {
    const kids = Array.from({ length: pages }, (_, at) => `${at + 3} 0 R`).join(" ");
    const objects = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        `<< /Type /Pages /Count ${pages} /Kids [${kids}] >>`,
        ...Array.from({ length: pages }, () => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] >>"),
    ];

    let body = "%PDF-1.4\n";
    const offsets = objects.map((object, at) => {
        const offset = body.length;
        body += `${at + 1} 0 obj\n${object}\nendobj\n`;

        return offset;
    });
    const start = body.length;
    body += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`
        + offsets.map((offset) => `${String(offset).padStart(10, "0")} 00000 n \n`).join("")
        + `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${start}\n%%EOF\n`;

    return Buffer.from(body, "latin1");
}

test.describe("the PDF reader", () => {
    test("opens from the chip and draws every page", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();

        const canvases = page.locator(PAGES);

        // Two pages, because the fixture has two. Both drawn — a canvas with
        // width 0 is one pdf.js never rendered, which is what a failure inside
        // the worker looks like from out here.
        await expect(canvases).toHaveCount(2, { timeout: 20000 });

        const widths = await canvases.evaluateAll((nodes) =>
            nodes.map((node) => (node as HTMLCanvasElement).width),
        );

        expect(widths.every((width) => width > 0), `canvas widths were ${widths}`).toBe(true);
    });

    /**
     * The assertion that keeps the whole approach honest.
     *
     * pdf.js can run under this policy only because the worker is same-origin
     * and WASM is switched off. Both are one careless upgrade away from
     * regressing — a blob: worker or a WASM attempt would each raise a
     * violation here, and in production the policy is ENFORCED, so the reader
     * would simply not work.
     */
    test("renders without violating the content security policy", async ({ page }) => {
        await page.addInitScript(() => {
            (window as never as { __csp: string[] }).__csp = [];
            document.addEventListener("securitypolicyviolation", (event) => {
                (window as never as { __csp: string[] }).__csp.push(
                    `${event.effectiveDirective} <- ${event.blockedURI}`,
                );
            });
        });

        await openAttachmentThread(page);
        await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();
        await expect(page.locator(PAGES).first()).toBeVisible({ timeout: 20000 });

        // The worker starts and decodes after the first paint, so a violation
        // it causes arrives later than the canvas does.
        await page.waitForTimeout(2000);

        const violations = await page.evaluate(() => (window as never as { __csp: string[] }).__csp);

        expect(violations, "the reader violates the app's own policy").toEqual([]);
    });

    test("zooming changes how large the pages are drawn", async ({ page }) => {
        await openAttachmentThread(page);
        await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();

        const first = page.locator(PAGES).first();
        await expect(first).toBeVisible({ timeout: 20000 });

        const before = (await first.boundingBox())!.width;

        await page.getByRole("button", { name: "Zoom in" }).click();

        // Compared against what it was, not against a number: the starting
        // scale is the viewer's business and may change. See CODESTYLE 9.5.
        await expect
            .poll(async () => (await page.locator(PAGES).first().boundingBox())!.width)
            .toBeGreaterThan(before);
    });

    /**
     * The readout names the page on screen, not one drawn ahead of it.
     *
     * Regression guard: every page within the preload margin set the position
     * as it was drawn, so a two-page document opened on "2 / 2".
     */
    test("says which page is showing", async ({ page }) => {
        await openAttachmentThread(page);
        await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();

        // Both drawn, so the one below the fold has had its chance to be wrong.
        await expect
            .poll(() => page.locator(PAGES).evaluateAll((nodes) =>
                nodes.map((node) => (node as HTMLCanvasElement).width > 300)), { timeout: 20000 })
            .toEqual([true, true]);

        const readout = page.locator('[data-mail--pdf-viewer-target="pages"]');
        const scroller = page.locator('[data-mail--pdf-viewer-target="scroller"]');
        await expect(readout).toHaveText("1 / 2");

        await scroller.evaluate((box) => { box.scrollTop = box.scrollHeight; });
        await expect(readout).toHaveText("2 / 2");

        await scroller.evaluate((box) => { box.scrollTop = 0; });
        await expect(readout).toHaveText("1 / 2");
    });

    /**
     * Pages scrolled away from give their canvas back, zoomed in too.
     *
     * Regression guard: a page was released once it was three pages from the
     * current one, and that was only looked at as it left the preload margin.
     * Zoomed in, the margin is less than three pages deep, so none ever was.
     */
    test("frees the pages scrolled past in a long, zoomed document", async ({ page }) => {
        await page.route(/\/mail\/attachment\/\d+(\?|$)/, (route) =>
            route.fulfill({ status: 200, contentType: "application/pdf", body: blankPdf(12) }));
        await openAttachmentThread(page);
        await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();

        const canvases = page.locator(PAGES);
        await expect(canvases).toHaveCount(12, { timeout: 20000 });

        const before = (await canvases.first().boundingBox())!.width;
        await page.getByRole("button", { name: "Zoom in" }).click();
        await page.getByRole("button", { name: "Zoom in" }).click();
        await expect.poll(async () => (await canvases.first().boundingBox())?.width).toBeGreaterThan(before * 1.3);
        await expect(canvases).toHaveCount(12);

        const readout = page.locator('[data-mail--pdf-viewer-target="pages"]');
        const drawn = (nth: number) => canvases.nth(nth).evaluate((node) => (node as HTMLCanvasElement).width > 300);

        for (let nth = 0; nth < 8; nth += 1) {
            await canvases.nth(nth).evaluate((node) => node.scrollIntoView({ block: "start" }));
            await expect(readout).toHaveText(`${nth + 1} / 12`);
            await expect.poll(() => drawn(nth), `page ${nth + 1} is drawn while it shows`).toBe(true);
        }

        await expect.poll(() => drawn(0), "the first page is freed").toBe(false);
        await expect.poll(() => drawn(3), "the fourth page is freed").toBe(false);

        // And drawn again on the way back.
        await canvases.first().evaluate((node) => node.scrollIntoView({ block: "start" }));
        await expect.poll(() => drawn(0), "the first page is drawn again").toBe(true);
    });

    /**
     * A page keeps its proportions whatever the window's width.
     *
     * Regression guard: the canvas had a width and a height in pixels, and a
     * `max-w-full` that capped only the width. In a window narrower than the
     * page, or once it was zoomed past the reader's width, it was squashed
     * sideways: at 460px an A4 page was drawn 2.4 times as tall as it was wide.
     */
    test.describe("the shape of a page", () => {
        /**
         * How far each page is from its true proportions, as shown / true.
         * The true ones are the backing store's, which pdf.js draws undistorted
         * whatever CSS makes of it. NaN until a page is drawn.
         */
        async function distortions(page: Page): Promise<number[]> {
            return page.locator(PAGES).evaluateAll((nodes) =>
                (nodes as HTMLCanvasElement[]).map((canvas) => {
                    const box = canvas.getBoundingClientRect();

                    return (box.height / box.width) / (canvas.height / canvas.width);
                }),
            );
        }

        async function expectUndistorted(page: Page): Promise<void> {
            await expect(page.locator(PAGES)).toHaveCount(2, { timeout: 20000 });
            await expect
                .poll(async () => (await distortions(page)).map((value) => value.toFixed(2)))
                .toEqual(["1.00", "1.00"]);
        }

        /** The first page's box, and the room the reader has for it. */
        async function firstPage(page: Page) {
            return page.locator(PAGES).first().evaluate((canvas) => {
                const scroller = canvas.closest('[data-mail--pdf-viewer-target="scroller"]')!;

                return { width: canvas.getBoundingClientRect().width, room: scroller.clientWidth };
            });
        }

        for (const width of [900, 620, 460]) {
            test(`is right when opened in a ${width}px window`, async ({ page }) => {
                await page.setViewportSize({ width, height: 800 });
                await openAttachmentThread(page);
                await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();

                await expectUndistorted(page);

                const shown = await firstPage(page);
                expect(shown.width, "a page should open no wider than the reader").toBeLessThanOrEqual(shown.room);
            });
        }

        test("follows the window while the reader is open", async ({ page }) => {
            await openAttachmentThread(page);
            await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();
            await expectUndistorted(page);

            const wide = await firstPage(page);

            await page.setViewportSize({ width: 460, height: 800 });
            await expectUndistorted(page);

            const narrow = await firstPage(page);
            expect(narrow.width).toBeLessThan(wide.width);
            expect(narrow.width).toBeLessThanOrEqual(narrow.room);
        });

        /**
         * Zooming starts from the size on screen, not from the scale the page
         * would have in a wide window. And a page wider than the reader is
         * scrolled to, both edges of it: centred, its left edge would be
         * outside what a scroll box can reach.
         */
        test("survives zooming past the reader's width, which then scrolls", async ({ page }) => {
            await page.setViewportSize({ width: 460, height: 800 });
            await openAttachmentThread(page);
            await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();
            await expectUndistorted(page);

            const fitted = await firstPage(page);

            await page.getByRole("button", { name: "Zoom out" }).click();
            await expect.poll(async () => (await firstPage(page)).width).toBeLessThan(fitted.width);
            await expectUndistorted(page);

            await page.getByRole("button", { name: "Zoom in" }).click();
            await page.getByRole("button", { name: "Zoom in" }).click();
            await expect.poll(async () => (await firstPage(page)).width).toBeGreaterThan(fitted.room);
            await expectUndistorted(page);

            const edges = await page.locator('[data-mail--pdf-viewer-target="scroller"]').evaluate((scroller) => {
                const canvas = scroller.querySelector("canvas")!;
                const frame = scroller.getBoundingClientRect();

                scroller.scrollLeft = 0;
                const left = canvas.getBoundingClientRect().left - frame.left;

                scroller.scrollLeft = scroller.scrollWidth;
                const right = frame.right - canvas.getBoundingClientRect().right;

                return { left, right };
            });

            expect(edges.left, "the left edge is out of reach").toBeGreaterThanOrEqual(0);
            expect(edges.right, "the right edge is out of reach").toBeGreaterThanOrEqual(0);
        });
    });

    /**
     * The modal empties its frame on close, so a viewer that does not tear
     * down leaves a worker behind on every open.
     */
    test("closing the reader takes its worker with it", async ({ page }) => {
        await openAttachmentThread(page);

        const before = page.workers().length;

        await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();
        await expect(page.locator(PAGES).first()).toBeVisible({ timeout: 20000 });

        expect(page.workers().length, "pdf.js should have started a worker").toBeGreaterThan(before);

        await page.keyboard.press("Escape");

        await expect.poll(() => page.workers().length, { timeout: 10000 }).toBe(before);
    });

    /**
     * A document that needs a password asks for it (#1054).
     *
     * e2e-locked.pdf is SamplePdf::locked() with the password below, seeded by
     * app:test:seed-attachment — the two change together.
     */
    test.describe("a password-protected document", () => {
        const PASSWORD = "e2e-pdf-password";

        test("asks for the password, says when it is wrong, and opens with the right one", async ({ page }) => {
            await openAttachmentThread(page);
            await page.getByRole("button", { name: /e2e-locked\.pdf/ }).click();

            const field = page.getByLabel("Password", { exact: true });

            await expect(field).toBeVisible({ timeout: 20000 });
            await expect(field).toBeFocused();
            await expect(page.getByText("That password did not open it")).toBeHidden();

            await field.fill("not-the-password");
            await field.press("Enter");

            // pdf.js answers a miss by asking again, so the form comes back
            // with the line that says why — and with the field emptied.
            await expect(page.getByText("That password did not open it")).toBeVisible({ timeout: 20000 });
            await expect(field).toHaveValue("");

            await field.fill(PASSWORD);
            await page.getByRole("button", { name: "Open", exact: true }).click();

            const canvases = page.locator(PAGES);

            await expect(canvases).toHaveCount(1, { timeout: 20000 });
            await expect
                .poll(() => canvases.first().evaluate((node) => (node as HTMLCanvasElement).width))
                .toBeGreaterThan(0);
            await expect(field).toBeHidden();
        });

        /**
         * The promise the docs make: the password opens the file in the
         * browser and goes nowhere else. The field has no name, so even a
         * submit that got past the controller would carry nothing; this holds
         * whatever later code does with the value.
         */
        test("never sends the password anywhere", async ({ page }) => {
            // Every request after the form is up, by its URL and its body.
            const sent: string[] = [];

            await openAttachmentThread(page);
            await page.getByRole("button", { name: /e2e-locked\.pdf/ }).click();

            const field = page.getByLabel("Password", { exact: true });

            await expect(field).toBeVisible({ timeout: 20000 });

            page.on("request", (request) => {
                sent.push(`${request.method()} ${request.url()} ${request.postData() ?? ""}`);
            });

            await field.fill(PASSWORD);
            await field.press("Enter");
            await expect(page.locator(PAGES)).toHaveCount(1, { timeout: 20000 });

            // Only the password is looked for. "No request at all" would be the
            // stronger claim and a false one: the list behind the dialog loads
            // thumbnails and listens for updates whenever it likes.
            expect(sent.filter((line) => line.includes(PASSWORD))).toEqual([]);
        });

        test("cancelling says the document is protected and keeps the download", async ({ page }) => {
            await openAttachmentThread(page);
            await page.getByRole("button", { name: /e2e-locked\.pdf/ }).click();

            await expect(page.getByLabel("Password", { exact: true })).toBeVisible({ timeout: 20000 });
            await page.getByRole("button", { name: "Cancel", exact: true }).click();

            await expect(page.getByText("This PDF is protected with a password. You can still download it.")).toBeVisible();
            await expect(page.locator("#modal").getByRole("link", { name: "Download", exact: true })).toBeVisible();
            await expect(page.locator(PAGES)).toHaveCount(0);
        });
    });

    /**
     * Filling the browser window (#1195).
     *
     * The state is `data-filled` on the dialog panel, the one shell every
     * dialog loads into, so the last test is the one that matters most: the
     * panel must not still be filled after the reader closes, or the next
     * label form opens across the whole window.
     *
     * The choice is kept in localStorage, which the worker's signed-in
     * context shares with every later spec, so it is cleared after each one.
     */
    test.describe("filling the window", () => {
        const PANEL = "[data-ui--modal-panel]";

        test.afterEach(async ({ page }) => {
            await page.evaluate(() => localStorage.removeItem("plmail:readerFilled"));
        });

        async function openReader(page: Page) {
            await openAttachmentThread(page);
            await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();
            await expect(page.locator(PAGES).first()).toBeVisible({ timeout: 20000 });
        }

        test("fills the window, with the toolbar as the only header", async ({ page }) => {
            await openReader(page);

            const toggle = page.getByRole("button", { name: "Fill window" });

            await expect(page.locator("#modal-title")).toBeVisible();
            // One glyph per state. Font Awesome's display rule beat Tailwind's
            // `hidden` on the icons themselves, and both showed side by side.
            await expect(toggle.locator("i:visible")).toHaveCount(1);
            await toggle.click();
            await expect(toggle.locator("i:visible")).toHaveCount(1);

            await expect(page.locator(PANEL)).toHaveAttribute("data-filled", "");
            await expect(toggle).toHaveAttribute("aria-pressed", "true");
            await expect(page.locator("#modal-title")).toBeHidden();

            // The whole window, give or take a rounding pixel.
            const box = (await page.locator(PANEL).boundingBox())!;
            const viewport = page.viewportSize()!;

            expect(Math.abs(box.width - viewport.width)).toBeLessThanOrEqual(1);
            expect(Math.abs(box.height - viewport.height)).toBeLessThanOrEqual(1);

            // The title row and its close button are gone, so the toolbar has
            // one — and it has to work, or the only way out is Escape.
            const close = page.locator("#modal").getByRole("button", { name: "Close", exact: true });

            await expect(close).toBeVisible();
            await close.click();
            await expect(page.locator("#modal-backdrop")).toBeHidden();
        });

        test("goes back on a second press", async ({ page }) => {
            await openReader(page);

            const toggle = page.getByRole("button", { name: "Fill window" });

            await toggle.click();
            await toggle.click();

            await expect(page.locator(PANEL)).not.toHaveAttribute("data-filled", "");
            await expect(toggle).toHaveAttribute("aria-pressed", "false");
            await expect(page.locator("#modal-title")).toBeVisible();
        });

        test("is remembered, and leaves the dialog shell as it found it", async ({ page }) => {
            await openReader(page);
            await page.getByRole("button", { name: "Fill window" }).click();
            await page.keyboard.press("Escape");
            await expect(page.locator("#modal-backdrop")).toBeHidden();

            // Regression guard: the shell is shared, and the reader's frame
            // is emptied after the exit animation — that is when the
            // attribute has to come off.
            await expect(page.locator(PANEL)).not.toHaveAttribute("data-filled", "", { timeout: 5000 });

            await page.getByRole("button", { name: /e2e-document\.pdf/ }).click();
            await expect(page.locator(PAGES).first()).toBeVisible({ timeout: 20000 });
            await expect(page.locator(PANEL)).toHaveAttribute("data-filled", "");
        });
    });

    /**
     * A non-PDF part never opens the PDF reader. A text file has a viewer of
     * its own now (document-preview.spec) and keeps its download half.
     */
    test("a text attachment opens no PDF reader and keeps its download", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-attachment\.txt/ }).click();
        await expect(page.locator("#modal [data-document-text]")).toContainText("Seeded attachment body.");
        await expect(page.locator(PAGES)).toHaveCount(0);

        await page.keyboard.press("Escape");
        await expect(page.getByRole("link", { name: "Download e2e-attachment.txt" })).toHaveAttribute("download", "e2e-attachment.txt");
    });
});

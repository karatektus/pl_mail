import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";
import { settled } from "./support/motion";

/**
 * Opened HTML emails adapt to phone viewports with readability first (#1325):
 *
 *  - A desktop-first template with `@media (max-width: 600px)` keeps those
 *    layout rules via `data-plmail-narrow`, so on a phone it collapses into
 *    a single column at 100% scale with no overflow (zoom bar stays hidden).
 *  - A fixed-width 600px table that would shrink below the readability floor
 *    (85%) opens at 100% readable text size with horizontal scrolling and
 *    exposes Fit / Zoom in / Zoom out controls to fit the whole layout or
 *    zoom into the mail body cleanly.
 */

const SUBJECT_FIXED_WIDE = "E2E Fixed 600px Mail";
const SUBJECT_RESPONSIVE = "E2E Responsive Desktop-First Mail";

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test("keeps a fixed 600px email readable at 100% on mobile and lets the reader fit or zoom", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, SUBJECT_FIXED_WIDE).click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const host = page.locator("[data-controller='mail--message-frame']").first();
    const frame = host.locator("[data-mail--message-frame-target='frame']").contentFrame();
    const body = frame.locator("body");

    await expect(frame.getByText("Right fixed column")).toBeVisible();

    // Opens at 100% readable scale (no automatic shrink below 85%), with
    // horizontal scrolling and the zoom controls visible.
    const zoomGroup = host.getByTestId("zoom-choices");
    const zoomToggle = host.getByTestId("zoom-toggle");
    const zoomIn = host.getByTestId("zoom-in");
    await expect(zoomGroup).toBeVisible();
    await expect(zoomToggle).toHaveText("Fit to width");

    await expect
        .poll(() =>
            body.evaluate((el) => ({
                transform: el.style.transform,
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
            })),
        )
        .toEqual({
            transform: "",
            overflow: expect.any(Number),
        });

    // Clicking "Fit to width" fits the whole 600px table into the phone frame.
    await zoomToggle.click();
    await expect
        .poll(() =>
            body.evaluate((el) => ({
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                transform: el.style.transform,
            })),
        )
        .toEqual({
            overflow: 0,
            transform: expect.stringMatching(/^scale\(0\.\d+\)$/),
        });
    await expect(zoomToggle).toHaveText(/^\d+%$/);

    // Clicking the percentage readout returns cleanly to 100% actual size.
    await zoomToggle.click();
    await expect.poll(() => body.evaluate((el) => el.style.transform)).toBe("");
    await expect(zoomToggle).toHaveText("Fit to width");

    // Clicking Zoom in magnifies the email body above 100%.
    await zoomIn.click();
    await expect.poll(() => body.evaluate((el) => el.style.transform)).toMatch(/^scale\(1\.\d+\)$/);
    await expect(zoomToggle).toHaveText("115%");

    // Resetting to 100% and widening to desktop hides the zoom controls.
    await zoomToggle.click();
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect(zoomGroup).toBeHidden();
    await expect.poll(() => body.evaluate((el) => el.style.transform)).toBe("");
});

test("applies max-width media queries on a phone without scaling or showing zoom controls", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, SUBJECT_RESPONSIVE).click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const host = page.locator("[data-controller='mail--message-frame']").first();
    const frame = host.locator("[data-mail--message-frame-target='frame']").contentFrame();
    const body = frame.locator("body");

    await expect(frame.getByText("First responsive column")).toBeVisible();
    await expect(frame.getByText("Second responsive column")).toBeVisible();

    await expect
        .poll(async () => {
            const first = await frame.getByText("First responsive column").boundingBox();
            const second = await frame.getByText("Second responsive column").boundingBox();
            const state = await body.evaluate((el) => ({
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                transform: el.style.transform,
            }));
            return {
                stacked: first !== null && second !== null && second.y >= first.y + first.height - 1,
                ...state,
            };
        })
        .toEqual({
            stacked: true,
            overflow: 0,
            transform: "",
        });

    await expect(host.getByTestId("zoom-choices")).toBeHidden();
});

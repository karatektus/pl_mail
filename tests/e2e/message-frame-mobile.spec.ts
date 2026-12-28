import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";
import { settled } from "./support/motion";

/**
 * Opened HTML emails adapt to phone viewports with readability first (#1325):
 *
 *  - A desktop-first template with `@media (max-width: 600px)` keeps those
 *    layout rules via `data-plmail-narrow`, so on a phone it collapses into
 *    a single column at 100% scale with no overflow (no Fit link shown).
 *  - A fixed-width 600px table that would shrink below the readability floor
 *    (85%) opens at 100% readable text size with horizontal scrolling and
 *    offers a clean "Fit to width" / "Actual size" toggle alongside the
 *    existing view choices (plus pinch-to-zoom on touchscreens).
 */

const SUBJECT_FIXED_WIDE = "E2E Fixed 600px Mail";
const SUBJECT_RESPONSIVE = "E2E Responsive Desktop-First Mail";

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test("keeps a fixed 600px email readable at 100% on mobile with Fit to width and Actual size toggle", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, SUBJECT_FIXED_WIDE).click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const host = page.locator("[data-controller='mail--message-frame']").first();
    const frame = host.locator("[data-mail--message-frame-target='frame']").contentFrame();
    const body = frame.locator("body");

    await expect(frame.getByText("Right fixed column")).toBeVisible();

    const zoomToggle = host.getByTestId("zoom-toggle");
    await expect(zoomToggle).toBeVisible();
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
    await expect(zoomToggle).toHaveText("Actual size");

    // Clicking "Actual size" returns cleanly to 100%.
    await zoomToggle.click();
    await expect.poll(() => body.evaluate((el) => el.style.transform)).toBe("");
    await expect(zoomToggle).toHaveText("Fit to width");

    // Widening to desktop hides the Fit link and leaves the body unscaled.
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect(zoomToggle).toBeHidden();
    await expect.poll(() => body.evaluate((el) => el.style.transform)).toBe("");
});

test("applies max-width media queries on a phone without scaling or showing Fit to width", async ({ page }) => {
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

    await expect(host.getByTestId("zoom-toggle")).toBeHidden();
});

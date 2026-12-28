import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";
import { settled } from "./support/motion";

/**
 * Opened HTML emails adapt to phone viewports (#1325):
 *
 *  - A desktop-first template with `@media (max-width: 600px)` keeps those
 *    layout rules via `data-plmail-narrow`, so on a phone it collapses into
 *    a single column at full native scale (no `transform: scale(...)`).
 *  - A non-responsive fixed-width 600px table scales down to fit the phone
 *    frame without horizontal overflow, and unscales again on desktop.
 */

const SUBJECT_FIXED_WIDE = "E2E Fixed 600px Mail";
const SUBJECT_RESPONSIVE = "E2E Responsive Desktop-First Mail";

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test("scales a fixed 600px email to fit a phone viewport and unscales on desktop", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, SUBJECT_FIXED_WIDE).click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const frame = page.locator("[data-mail--message-frame-target='frame']").first().contentFrame();
    const body = frame.locator("body");

    await expect(frame.getByText("Right fixed column")).toBeVisible();

    await expect
        .poll(() =>
            body.evaluate((el) => ({
                overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                transform: el.style.transform,
                visualWidth: Math.round(el.getBoundingClientRect().width),
                clientWidth: document.documentElement.clientWidth,
            })),
        )
        .toEqual(
            expect.objectContaining({
                overflow: 0,
                transform: expect.stringMatching(/^scale\(0\.\d+\)$/),
            }),
        );

    const scaled = await body.evaluate((el) => ({
        visualWidth: Math.round(el.getBoundingClientRect().width),
        clientWidth: document.documentElement.clientWidth,
    }));
    expect(Math.abs(scaled.visualWidth - scaled.clientWidth)).toBeLessThanOrEqual(1);

    // Widening to desktop removes scaling cleanly.
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect
        .poll(() => body.evaluate((el) => el.style.transform))
        .toBe("");
});

test("applies max-width media queries on a phone without scaling the body", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, SUBJECT_RESPONSIVE).click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const frame = page.locator("[data-mail--message-frame-target='frame']").first().contentFrame();
    const first = frame.getByText("First responsive column");
    const second = frame.getByText("Second responsive column");

    await expect(first).toBeVisible();
    await expect(second).toBeVisible();

    // Stacked vertically in a single column on phone, at native 1:1 scale.
    await expect
        .poll(async () => {
            const a = (await first.boundingBox())!;
            const b = (await second.boundingBox())!;
            return {
                stacked: b.y >= a.y + a.height - 1,
                transform: await frame.locator("body").evaluate((el) => el.style.transform),
                overflow: await frame.locator("body").evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth),
            };
        })
        .toEqual({ stacked: true, transform: "", overflow: 0 });

    // On desktop, the max-width:600px query no longer matches and the two
    // columns sit side by side again.
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect
        .poll(async () => {
            const a = (await first.boundingBox())!;
            const b = (await second.boundingBox())!;
            return b.x >= a.x + a.width - 1 && Math.abs(a.y - b.y) < 5;
        })
        .toBe(true);
});

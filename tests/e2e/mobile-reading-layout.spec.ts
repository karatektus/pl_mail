import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";
import { settled } from "./support/motion";

/**
 * Mobile reading view gives the email content the viewport:
 *
 *  - Opening a thread on a phone (390px) hides the global topbar and outer
 *    card gutters so the thread toolbar and message frame span edge-to-edge.
 *  - Closing the thread (Back) restores the topbar for the inbox list.
 *  - Desktop viewports keep the full topbar and layout unchanged.
 */

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test("uses full-bleed compact chrome when reading a thread on mobile and restores topbar on back", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/mail/inbox");
    await settled(page);

    const topbar = page.locator(".shell-topbar");
    await expect(topbar).toBeVisible();

    await mailRow(page, "E2E Commit Table").click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const frame = page.locator("[data-mail--message-frame-target='frame']").first();
    await expect(frame).toBeVisible();
    await expect(topbar).toBeHidden();

    const metrics = await page.evaluate(() => {
        const f = document.querySelector("[data-mail--message-frame-target='frame']");
        const fr = f ? f.getBoundingClientRect() : null;
        return {
            frameTop: fr ? Math.round(fr.top) : 999,
            frameWidth: fr ? Math.round(fr.width) : 0,
        };
    });

    // Wide edge-to-edge frame (390px viewport minus 20px horizontal padding).
    expect(metrics.frameWidth).toBeGreaterThanOrEqual(360);
    // Compact chrome leaves the majority of the screen for the email body.
    expect(metrics.frameTop).toBeLessThan(210);

    // Desktop keeps the topbar visible while reading.
    await page.setViewportSize({ width: 1280, height: 900 });
    await expect(topbar).toBeVisible();

    // Returning to mobile and clicking Back restores the inbox topbar.
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(topbar).toBeHidden();
    await page.getByRole("button", { name: "Back" }).click();
    await expect(topbar).toBeVisible();
});

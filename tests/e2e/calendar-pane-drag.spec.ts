import { expect } from "@playwright/test";
import { test } from "./support/test";
import { seed } from "./support/config";
import { pane, row, useWorkspace } from "./support/workspace";

/**
 * Dragging in the calendar pane beside the mail (#913).
 *
 * The grid is the page's, and so is its form — which sent the whole window to
 * the pane's own address, or left the pane as it was with the event drawn at
 * the time it no longer had. A second drag then started from there.
 */

const TIMED = "E2E grid timed";

test.describe("dragging in the docked calendar", () => {
    test.beforeEach(() => {
        seed("seed-grid-events");
    });

    test.afterEach(() => {
        seed("seed-grid-events --clear");
    });

    test("a drop redraws the pane, keeps the mail, and the next drag starts from there", async ({ page }) => {
        await page.setViewportSize({ width: 1600, height: 900 });
        // The pane opens on the view it had last. Chosen here and not in the
        // pane, whose own swap to it could land in the middle of the drag.
        await page.goto("/calendar/day?pane=1");
        await useWorkspace(page, row("list", "calendar"));

        const calendar = pane(page, "calendar");

        const block = calendar.locator('[data-calendar--time-grid-target="block"]').filter({ hasText: TIMED }).first();
        await expect(block).toBeVisible();

        // Set on the window, so that a full navigation is seen however quickly
        // the same page would come back.
        await page.evaluate(() => { (window as unknown as { stayed: boolean }).stayed = true; });
        const address = page.url();

        for (const hours of [2, -1]) {
            // The grid's controller has this frame: it points every block at the
            // keyboard hint when it connects, and a drag before then is nothing.
            await expect(block.locator("button")).toHaveAttribute("aria-describedby", "calendar-grid-hint");

            const before = (await block.getAttribute("data-starts-at")) ?? "";
            const column = calendar.locator('[data-calendar--time-grid-target="column"]').first();

            await block.evaluate((el) => el.scrollIntoView({ block: "center", behavior: "instant" }));
            const box = (await block.boundingBox())!;
            const hour = (await column.boundingBox())!.height / 24;

            await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
            await page.mouse.down();
            await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2 + hours * hour, { steps: 12 });
            await page.mouse.up();

            const [day, clock] = before.split("T");
            const moved = `${String(Number(clock.slice(0, 2)) + hours).padStart(2, "0")}${clock.slice(2)}`;

            await expect(block).toHaveAttribute("data-starts-at", `${day}T${moved}`);
            await expect(block).toHaveCSS("transform", "none");
        }

        expect(page.url()).toBe(address);
        expect(await page.evaluate(() => (window as unknown as { stayed?: boolean }).stayed)).toBe(true);
        await expect(pane(page, "list")).toBeVisible();
    });
});

import { test, expect, devices } from "./support/test";
import { TEST_USER, consoleCommand } from "./support/config";

/**
 * The list of background work on a phone (#1305).
 *
 * It is wider than the room on either side of its button, which stands in the
 * middle of the topbar there. Lined up with the button it began left of the
 * screen, and the start of every line was cut off.
 */
test.use({ ...devices["Pixel 5"] });

// `user` is quoted because Postgres reserves the word; see health-repair-feedback.spec.ts.
const OWNER = `FROM \\"user\\" WHERE email = '${TEST_USER.email}'`;

function clearJobs(): void {
    consoleCommand(`dbal:run-sql "DELETE FROM background_job WHERE usr_id = (SELECT id ${OWNER})"`);
}

test.beforeEach(() => {
    clearJobs();
    consoleCommand(
        `dbal:run-sql "INSERT INTO background_job (usr_id, kind, state, total, processed, view, last_progress_at, created_at, updated_at) ` +
            `SELECT id, 'mark_read', 'running', 1770, 1400, '{}', NOW(), NOW(), NOW() ${OWNER}"`,
    );
});

test.afterEach(() => {
    clearJobs();
});

test("the whole list is on the screen, under the topbar", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("button", { name: "Background work" }).click();

    const list = page.locator("#jobs-indicator [data-ui--dropdown-target='menu']");
    await expect(list).toContainText("1400 / 1770");
    // It slides in; the place that counts is where it stops.
    await list.evaluate((menu) => Promise.all(menu.getAnimations().map((animation) => animation.finished)));

    const box = (await list.boundingBox())!;
    const topbar = (await page.locator(".shell-topbar").boundingBox())!;

    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(page.viewportSize()!.width);
    expect(box.y).toBeGreaterThanOrEqual(topbar.y + topbar.height);
});

test("the open search field does not cover the list", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.locator('[data-ui--mobile-search-target="toggle"]').click();
    await expect(page.locator("#search-shell")).toBeVisible();
    await page.getByRole("button", { name: "Background work" }).click();

    const list = page.locator("#jobs-indicator [data-ui--dropdown-target='menu']");
    await expect(list).toContainText("1400 / 1770");
    await list.evaluate((menu) => Promise.all(menu.getAnimations().map((animation) => animation.finished)));

    const onTop = await list.evaluate((menu) => {
        const box = menu.getBoundingClientRect();
        return menu.contains(document.elementFromPoint(box.left + box.width / 2, box.top + 12));
    });
    expect(onTop).toBe(true);
});

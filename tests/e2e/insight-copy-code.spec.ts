import { expect, test } from "./support/test";
import { TEST_USER, consoleCommand } from "./support/config";
import { col, pane, useWorkspace } from "./support/workspace";

/**
 * A login code's card above the conversation is copied by clicking it, and has
 * the same button on the Happening soon panel and in the pane.
 *
 * The card is written straight into the database, as insight-pane.spec.ts does:
 * the page is under test, not the extractor.
 */

/** The button's visible words: "Copied" is in it from the start, unseen, to hold the width. */
const LABEL = '[data-ui--clipboard-target="label"]';

const THREAD =
    `SELECT t.id FROM message_thread t JOIN account a ON a.id = t.account_id JOIN \\"user\\" u ON u.id = a.usr_id`
    + ` WHERE u.email = '${TEST_USER.email}' AND t.subject = 'E2E Read Me' ORDER BY t.id LIMIT 1`;

function clearCode(): void {
    consoleCommand(`dbal:run-sql "DELETE FROM mail_insight WHERE extractor = 'e2e-code' AND thread_id = (${THREAD})"`);
}

test.beforeEach(async ({ page }) => {
    await page.context().grantPermissions(["clipboard-read", "clipboard-write"]);

    clearCode();
    consoleCommand(
        `dbal:run-sql "INSERT INTO mail_insight (kind, title, payload, extractor, dedupe_key, created_at, updated_at, account_id, thread_id)`
        + ` SELECT 'otp', 'Example Shop · 481920', '{\\"code\\": \\"481920\\"}', 'e2e-code', 'e2e-code', now(), now(), t.account_id, t.id`
        + ` FROM message_thread t WHERE t.id = (${THREAD})"`,
    );

    await page.goto("/mail/inbox");
    await page.locator("#message-list li").filter({ hasText: "E2E Read Me" }).first().click();
});

test.afterAll(() => clearCode());

test("a click anywhere on a login code's card copies the code alone", async ({ page }) => {
    const card = page.locator('[data-insight-strip] [data-insight-kind="otp"]');
    const copy = card.getByRole("button", { name: "Copy 481920" });
    await expect(copy).toBeVisible();

    // The corner by the key icon, far from the button itself.
    await card.click({ position: { x: 12, y: 12 } });

    await expect(card.locator(LABEL)).toHaveText("Copied");
    await expect(card.locator("[data-insight-copy] [data-ui--clipboard-target='icon']")).toHaveClass(/sym-check/);
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe("481920");

    await expect(copy).toBeVisible({ timeout: 5_000 });
});

test("a second click while it says Copied still puts the button back", async ({ page }) => {
    const card = page.locator('[data-insight-strip] [data-insight-kind="otp"]');

    await card.dblclick({ position: { x: 12, y: 12 } });
    await expect(card.locator(LABEL)).toHaveText("Copied");

    await expect(card.locator(LABEL)).toHaveText("Copy", { timeout: 5_000 });
    await expect(card.locator("[data-insight-copy] [data-ui--clipboard-target='icon']")).toHaveClass(/sym-copy/);
});

test("the card keeps its size while it says Copied, so nothing beside or below it moves", async ({ page }) => {
    const card = page.locator('[data-insight-strip] [data-insight-kind="otp"]');
    await expect(card).toBeVisible();
    const before = (await card.boundingBox())!;

    await card.click({ position: { x: 12, y: 12 } });
    await expect(card.locator(LABEL)).toHaveText("Copied");

    const after = (await card.boundingBox())!;
    expect(after.width).toBeCloseTo(before.width, 0);
    expect(after.height).toBeCloseTo(before.height, 0);
});

test("the Happening soon panel copies the code from its button", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.getByRole("button", { name: "What is happening soon" }).click();

    const card = page.locator('#modal-backdrop [data-insight-kind="otp"]');
    await card.getByRole("button", { name: "Copy 481920" }).click();

    await expect(card.locator(LABEL)).toHaveText("Copied");
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe("481920");
});

test("the Happening soon pane copies the code from its row", async ({ page }) => {
    // The pane holds dated cards only: a code's date is when it expires.
    consoleCommand(
        `dbal:run-sql "UPDATE mail_insight SET happens_at = (now() AT TIME ZONE 'UTC') + interval '20 minutes'`
        + ` WHERE extractor = 'e2e-code' AND thread_id = (${THREAD})"`,
    );
    await page.setViewportSize({ width: 1440, height: 900 });
    await useWorkspace(page, col("insights", "list"));

    const row = pane(page, "insights").locator('[data-insight-kind="otp"]');
    await row.getByRole("button", { name: "Copy 481920" }).click();

    await expect(row.locator(LABEL)).toHaveText("Copied");
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe("481920");
});

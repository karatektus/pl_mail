import { expect, test } from "./support/test";
import { TEST_USER, consoleCommand } from "./support/config";

/**
 * A login code's card above the conversation is copied by clicking it.
 *
 * The card is written straight into the database, as insight-pane.spec.ts does:
 * the page is under test, not the extractor.
 */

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

    await expect(card.locator("[data-insight-copy]")).toContainText("Copied");
    await expect(card.locator("[data-insight-copy] i")).toHaveClass(/fa-check/);
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe("481920");

    await expect(copy).toBeVisible({ timeout: 5_000 });
});

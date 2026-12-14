import { expect, type Page } from "@playwright/test";
import { test } from "./support/test";
import { TEST_USER, consoleCommand } from "./support/config";
import { col, onDemand, pane, row, useWorkspace } from "./support/workspace";

/**
 * Minimised, hidden and on demand (#791).
 *
 * Every pane can be minimised to its bar or hidden, from its menu or the
 * keyboard; a pane shown on demand keeps its place, hidden until its button
 * in the top bar asks for it. What a pane is right now is the device's, in
 * the layout cookie, so a reload draws it the same way; on demand is the
 * workspace's, saved with it.
 */

const toggle = (page: Page, key: string) =>
    page.locator(`[data-layout--workspace-target="paneToggles"] [data-layout--workspace-key-param="${key}"]`);

async function openMenu(page: Page, key: string): Promise<void> {
    await pane(page, key as never).locator("[data-pane-menu-button]").first().click();
}

const ACCOUNT_OF_THIS_WORKER =
    `(SELECT a.id FROM account a JOIN \\"user\\" u ON u.id = a.usr_id WHERE u.email = '${TEST_USER.email}' ORDER BY a.id LIMIT 1)`;

function clearInsights(): void {
    consoleCommand(`dbal:run-sql "DELETE FROM mail_insight WHERE account_id = ${ACCOUNT_OF_THIS_WORKER}"`);
    consoleCommand(
        `dbal:run-sql "UPDATE \\"user\\" SET settings = settings - 'insights.pane_dismissed_at' WHERE email = '${TEST_USER.email}'"`,
    );
}

test.describe("panes minimised, hidden and on demand", () => {
    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
    });

    test("a pane on demand is hidden until its button shows it, and stays as the device left it", async ({ page }) => {
        await useWorkspace(page, row("list", onDemand("contacts")));

        const contacts = pane(page, "contacts");
        const list = pane(page, "list");
        const button = toggle(page, "contacts");

        await expect(contacts).toBeHidden();
        await expect(button).toHaveAttribute("aria-pressed", "false");

        const body = await page.locator("[data-layout--workspace-target='body']").boundingBox();
        expect(Math.abs(((await list.boundingBox())?.width ?? 0) - (body?.width ?? 0))).toBeLessThan(2);

        await button.click();
        await expect(contacts).toBeVisible();
        await expect(button).toHaveAttribute("aria-pressed", "true");
        expect((await list.boundingBox())?.width ?? 0).toBeLessThan((body?.width ?? 0) - 100);

        // The device remembers: a reload draws it open.
        await page.reload();
        await expect(pane(page, "contacts")).toBeVisible();

        await toggle(page, "contacts").click();
        await expect(pane(page, "contacts")).toBeHidden();
    });

    test("Minimise folds a pane to its bar, and the bar opens it again", async ({ page }) => {
        await useWorkspace(page, col("list", "calendar"));

        const calendar = pane(page, "calendar");

        await openMenu(page, "calendar");
        await page.locator(".layout-menu [data-menu-minimise]").click();

        await expect(calendar).toHaveAttribute("data-pane-state", "min");
        const bar = calendar.locator("[data-pane-bar]");
        await expect(bar).toBeVisible();
        expect((await calendar.boundingBox())?.height ?? 0).toBeLessThan(48);

        await page.reload();
        await expect(pane(page, "calendar")).toHaveAttribute("data-pane-state", "min");

        await pane(page, "calendar").locator("[data-pane-bar]").click();
        await expect(pane(page, "calendar")).toHaveAttribute("data-pane-state", "open");
        expect((await pane(page, "calendar").boundingBox())?.height ?? 0).toBeGreaterThan(200);
    });

    test("⌥H hides the focused pane and puts its button in the top bar, but not the last one", async ({ page }) => {
        await useWorkspace(page, row("list", "tasks"));

        await pane(page, "tasks").hover();
        await page.keyboard.press("Alt+KeyH");

        await expect(pane(page, "tasks")).toBeHidden();
        await expect(toggle(page, "tasks")).toHaveAttribute("aria-pressed", "false");

        // The list is all that is left: it stays.
        await pane(page, "list").hover();
        await page.keyboard.press("Alt+KeyH");
        await expect(pane(page, "list")).toBeVisible();

        // Shown again, a pane that is not on demand needs no button any more.
        await toggle(page, "tasks").click();
        await expect(pane(page, "tasks")).toBeVisible();
        await expect(toggle(page, "tasks")).toHaveCount(0);
    });

    test("Show on demand is saved with the workspace", async ({ page }) => {
        await useWorkspace(page, row("list", "contacts"));

        await openMenu(page, "contacts");
        await page.locator(".layout-menu [data-menu-demand]").click();

        // Nothing vanishes under the pointer: the pane stays, its button appears.
        await expect(pane(page, "contacts")).toBeVisible();
        await expect(toggle(page, "contacts")).toHaveAttribute("aria-pressed", "true");

        // A device that has never opened it starts with it hidden.
        await page.waitForTimeout(400);
        await page.context().clearCookies({ name: "plmail_layout" });
        await page.reload();
        await expect(pane(page, "contacts")).toBeHidden();
        await expect(toggle(page, "contacts")).toHaveAttribute("aria-pressed", "false");
    });

    test("minimised, Happening soon says what is next", async ({ page }) => {
        clearInsights();
        consoleCommand(
            `dbal:run-sql "INSERT INTO mail_insight (kind, title, payload, happens_at, extractor, dedupe_key, created_at, updated_at, account_id)`
            + ` VALUES ('parcel', 'E2E minimised parcel', '{}', (now() AT TIME ZONE 'UTC') + interval '1 day', 'e2e', 'e2e-min-${Date.now()}', now() AT TIME ZONE 'UTC', now() AT TIME ZONE 'UTC', ${ACCOUNT_OF_THIS_WORKER})"`,
        );

        await useWorkspace(page, col("insights", "list"));
        const insights = pane(page, "insights");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E minimised parcel/);

        await openMenu(page, "insights");
        await page.locator(".layout-menu [data-menu-minimise]").click();

        const bar = insights.locator("[data-pane-bar]");
        await expect(bar).toBeVisible();
        await expect(bar.locator("[data-pane-bar-summary]")).toContainText("E2E minimised parcel");
        await expect(bar.locator("[data-pane-bar-count]")).toHaveText("1");

        clearInsights();
    });

    /**
     * The "Show on demand" box on a pane's card in edit mode (#791). Its click
     * reached the card's own click handler, which redrew the card from the
     * stored layout before the change landed, so the box sprang back unticked
     * whatever was clicked.
     */
    test("the on-demand box on a pane's card in edit mode can be ticked, and saving puts the pane on demand", async ({ page }) => {
        await useWorkspace(page, row("list", "message", "calendar"));

        const card = pane(page, "calendar").locator(":scope > .layout-edit-card");
        const box = card.locator("[data-edit-demand]");
        const edit = async () => {
            await page.getByRole("button", { name: "Layout" }).click();
            await page.locator(".layout-presets").getByRole("button", { name: /Edit this workspace/ }).click();
            await expect(page.locator("[data-layout-editing]")).toHaveCount(1);
        };
        const save = async () => {
            const saved = page.waitForResponse((r) => r.url().endsWith("/layout/workspaces") && "POST" === r.request().method());
            await page.getByRole("button", { name: "Save workspace" }).click();
            await saved;
        };

        await edit();
        await card.locator("label:has([data-edit-demand])").click();
        await expect(box, "the box sprang back").toBeChecked();

        // The label ticks and unticks it too: a click on it reaches the box.
        await card.locator("label:has([data-edit-demand])").click();
        await expect(box).not.toBeChecked();
        await card.locator("label:has([data-edit-demand])").click();
        await expect(box).toBeChecked();

        await save();

        // On demand: a button in the top bar, and the pane where it was.
        await expect(toggle(page, "calendar")).toBeVisible();

        await page.reload();
        await expect(toggle(page, "calendar")).toBeVisible();

        await edit();
        await expect(box, "the card reads the saved flag").toBeChecked();
        await card.locator("label:has([data-edit-demand])").click();
        await expect(box).not.toBeChecked();
        await save();

        await expect(toggle(page, "calendar")).toHaveCount(0);
    });
});

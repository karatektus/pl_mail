import { expect, type Locator, type Page } from "@playwright/test";
import { test } from "./support/test";

/**
 * An account's nickname (#673), and switching the account colours off.
 *
 * The route is covered in phpunit (AccountNicknameTest): ownership, CSRF,
 * length, OAuth accounts, the edit form leaving the address alone. What needs
 * a browser is the menu on the row, the list streamed back without a reload,
 * and the sidebar dots following a stylesheet variable.
 */

const NICKNAME = "E2E Alerts";

/**
 * An account the sidebar lists, and its row in Settings → Accounts. Picked from
 * the sidebar, which shows the workspace's accounts and may not show the one
 * first in Settings.
 */
async function firstAccount(page: Page): Promise<{ row: Locator; id: string; address: string }> {
    await page.goto("/settings/accounts");

    const link = page.locator('a[href*="/mail/account/"]').first();
    await expect(link).toBeAttached();

    const id = /\/mail\/account\/(\d+)/.exec((await link.getAttribute("href")) ?? "")?.[1] ?? "";
    const row = page.locator(`#settings-account-list li[data-account-id="${id}"]`);

    await expect(row.locator("[data-account-menu]"), "the sidebar's account has no row to rename it from").toBeVisible();

    return {
        row,
        id,
        address: (await row.locator("[data-account-label]").innerText()).trim(),
    };
}

async function rename(row: Locator, nickname: string): Promise<void> {
    // In the row's ⋯ menu since #988, which opens a dialog for it.
    await row.locator("[data-account-menu]").click();
    await row.locator("[data-account-rename]").click();

    const form = row.page().locator("form[data-account-nickname-form]");
    const field = form.locator('input[name="nickname"]');
    await expect(field).toBeVisible();
    await field.fill(nickname);
    await form.locator('button[type="submit"]').click();
    await expect(form).toBeHidden();
}

/** The desktop sidebar's link; the phone drawer has a copy of its own. */
const sidebarLink = (page: Page, id: string) => page.locator(`#account-list a[href$="/mail/account/${id}"]`);
const drawerLink = (page: Page, id: string) => page.locator(`#account-list-drawer a[href$="/mail/account/${id}"]`);

/**
 * The account dots switch set directly, through the endpoint and token the
 * switch itself posts with — for putting it in a known state. Clicking a radio
 * that is already checked posts nothing, so a run that left it off would wait
 * forever for an answer.
 */
async function setDots(page: Page, enabled: boolean): Promise<void> {
    const card = page.locator("[data-sidebar-account-dots-setting]");
    const url = (await card.getAttribute("data-settings--toggle-url-value")) ?? "";
    const token = (await card.getAttribute("data-settings--toggle-token-value")) ?? "";
    const response = await page.request.post(url, { form: { key: "accountDots", enabled: enabled ? "1" : "0", _token: token } });

    expect(response.ok()).toBe(true);
}

test.describe("account nickname", () => {
    test("a nickname given on the row names the account in Settings and the sidebar, and blank takes it back", async ({ page }) => {
        const { row, id, address } = await firstAccount(page);

        try {
            await rename(row, NICKNAME);

            // Streamed back: no reload between saving and seeing it.
            const fresh = page.locator(`#settings-account-list li[data-account-id="${id}"]`);
            await expect(fresh.locator("[data-account-label]")).toHaveText(NICKNAME);
            await expect(fresh.locator("[data-account-address]"), "a named account still says which address it is").toHaveText(address);
            await expect(sidebarLink(page, id)).toContainText(NICKNAME);
            // The drawer's copy is streamed too, not only the desktop one.
            await expect(drawerLink(page, id)).toHaveAttribute("aria-label", new RegExp(NICKNAME));

            await page.reload();
            await expect(sidebarLink(page, id)).toContainText(NICKNAME);
        } finally {
            await page.goto("/settings/accounts");
            await rename(page.locator(`#settings-account-list li[data-account-id="${id}"]`), "");
        }

        const back = page.locator(`#settings-account-list li[data-account-id="${id}"]`);
        await expect(back.locator("[data-account-label]")).toHaveText(address);
        await expect(back.locator("[data-account-address]")).toHaveCount(0);
    });

    /**
     * The sidebar's dots have a switch of their own in the Sidebar card, apart
     * from the corner on message rows (#673).
     */
    test("Account dots off takes the dots out of the sidebar and leaves the corner setting alone", async ({ page }) => {
        // Four page loads and two saves; the default 30s is tight on a cold stack.
        test.setTimeout(60_000);

        const { id } = await firstAccount(page);
        const dot = sidebarLink(page, id).locator("[data-account-dot]");

        await page.goto("/settings/layout");
        await setDots(page, true);
        await page.reload();
        await expect(dot).toBeVisible();

        try {
            // Through the switch itself: the radios are sr-only, so the label
            // takes the click, and the answer redraws the sidebar beside it.
            const saved = page.waitForResponse((r) => r.url().includes("/mail/sidebar/state"));
            await page.locator('#card-sidebar label:has(input[name="sidebar-account-dots"][value="0"])').click();
            await saved;

            await expect(dot).toHaveCount(0);

            await page.reload();
            await expect(sidebarLink(page, id)).toBeVisible();
            await expect(dot).toHaveCount(0);
        } finally {
            await setDots(page, true);
        }
    });
});

import { expect } from "@playwright/test";
import { test } from "./support/test";

/**
 * A link to one mailbox's share editor (#1105).
 *
 * The editor is the accounts list's modal, so its URL opened as a page used to
 * be the bare fragment. Now it goes to Settings → Accounts?share={id}, which an
 * app links to as well, and the modal opens there by itself. phpunit
 * (ShareOwnMailboxTest) covers the redirect and when the page offers it; what
 * needs a browser is the dialog actually opening, once.
 */
test("the share editor's URL opens it in the accounts list", async ({ page }) => {
    await page.goto("/settings/accounts");

    const row = page.locator("#settings-account-list li[data-account-id]").first();
    await expect(row).toBeAttached();
    const id = (await row.getAttribute("data-account-id")) ?? "";

    await page.goto(`/account/${id}/share`);

    const dialog = page.locator("[data-ui--modal-dialog]");
    await expect(dialog).toBeVisible();
    await expect(dialog.locator("[data-mailbox-access-editor]")).toBeVisible();
    await expect(dialog.locator('select[name="member"]')).toBeAttached();

    // Opened once: the address no longer names the dialog, so closing it and
    // reloading, or coming Back to the page, shows the list.
    await expect(page).toHaveURL(/\/settings\/accounts$/);
    await page.keyboard.press("Escape");
    await expect(dialog).toBeHidden();
    await page.reload();
    await expect(row).toBeAttached();
    await expect(dialog).toBeHidden();
    await page.goto("/settings/aliases");
    await page.goBack();
    await expect(row).toBeAttached();
    await expect(dialog).toBeHidden();
});

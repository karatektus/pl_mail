import type { Locator } from "@playwright/test";

/**
 * An entry of the ⋯ menu on an account's row in Settings → Accounts.
 *
 * Everything but the colour, the services switch and hide/show moved off the
 * row into that menu (#988), so a spec that used to press a row's button opens
 * the menu first. The first matching row, as `.first()` was before.
 */
export async function accountMenuItem(row: Locator, name: string | RegExp): Promise<Locator> {
    const first = row.first();

    await first.locator("[data-account-menu]").click();

    return first.locator("[data-account-menu-panel]").getByRole("menuitem", { name, exact: typeof name === "string" });
}

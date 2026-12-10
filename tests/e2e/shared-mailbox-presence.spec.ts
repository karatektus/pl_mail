import type { Browser, Page } from "@playwright/test";
import { test, expect } from "./support/test";
import { consoleCommand, login, mailRow, seedUser } from "./support/config";

/**
 * Who is reading or replying to a shared mailbox's conversation (#1052),
 * live: a member opens a conversation, and the owner's list says so without
 * a reload; the member starts a reply, and it says that; the member leaves,
 * and it goes.
 *
 * The mailbox is app:test:seed-shared-mailbox's "Support".
 */
test.use({ storageState: { cookies: [], origins: [] } });

const SUBJECT = "Order 4411 never arrived";

test("a member reading and replying shows on the owner's list as it happens", async ({ browser }) => {
    const stamp = `${Date.now()}-${Math.floor(Math.random() * 1e6)}`;
    const owner = `presence-owner-${stamp}@plmail.test`;
    const member = `presence-member-${stamp}@plmail.test`;

    seedUser({ email: owner });
    seedUser({ email: member });
    consoleCommand(`app:test:seed-shared-mailbox --email=${owner} --member=${member}:read+as`);

    const memberPage = await signedIn(browser, member);
    const ownerPage = await signedIn(browser, owner);

    const href = await memberPage.locator('#shared-account-list a[href^="/mail/account/"]').first().getAttribute("href");

    expect(href).not.toBeNull();
    await ownerPage.goto(href!);

    const row = mailRow(ownerPage, SUBJECT);
    const chip = row.locator("[data-row-presence-slot] [data-presence]");

    await expect(row).toBeVisible();
    await expect(chip).toHaveCount(0);

    // Opened by URL, as the other shared-mailbox specs do: a list redraw can
    // swallow a click on a row.
    await memberPage.goto(href!);
    const thread = await mailRow(memberPage, SUBJECT).locator("a[href^='/mail/thread/']").first().getAttribute("href");

    expect(thread).not.toBeNull();
    await memberPage.goto(thread!);

    await expect(chip).toHaveAttribute("data-presence-state", "reading", { timeout: 15000 });
    await expect(chip).toContainText("is reading");

    await memberPage.locator("[data-reply-zone] a", { hasText: "Reply" }).first().click();
    await expect(memberPage.locator("[data-compose--compose-thread-value]")).toBeVisible({ timeout: 15000 });

    await expect(chip).toHaveAttribute("data-presence-state", "replying", { timeout: 15000 });

    await memberPage.goto("/settings/accounts");

    await expect(chip).toHaveCount(0, { timeout: 15000 });
});

async function signedIn(browser: Browser, email: string): Promise<Page> {
    const page = await (await browser.newContext()).newPage();

    await login(page, email, email);
    await page.goto("/mail/inbox");

    return page;
}

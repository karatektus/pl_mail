import { expect, type Locator, type Page } from "@playwright/test";
import { test } from "./support/test";
import { seed } from "./support/config";

/**
 * The default Reply-To (#1237), from the browser's side.
 *
 * What PHPUnit cannot see: the Reply-To chips on the Compose defaults card
 * save as Always Bcc's do, a new window opens with the row shown and filled,
 * and the From switch trades the old address's Reply-To for the new one's
 * without touching an address typed in by hand.
 */

const DOCK = "#compose_dock";
const ROW = `${DOCK} [data-compose--compose-target="replyToField"]`;

test.beforeAll(() => {
    seed("seed-mail", "clear-drafts");
});

async function openAccount(page: Page): Promise<Locator> {
    await page.goto("/settings/compose");

    const account = page.locator("[data-compose-defaults-account]").first();

    if (null === (await account.getAttribute("open"))) {
        await account.locator("summary").first().click();
    }

    return account;
}

/** The account's own Reply-To chip field. */
function accountChips(account: Locator): Locator {
    return account.locator("form[action$='/compose-defaults/reply-to'] .ts-wrapper");
}

function saved(page: Page): Promise<unknown> {
    return page.waitForResponse((response) =>
        response.url().endsWith("/reply-to") && "POST" === response.request().method());
}

async function addChip(field: Locator, address: string): Promise<void> {
    const before = await field.locator(".item").count();
    const save = saved(field.page());

    await field.locator("input").fill(address);
    await field.locator("input").press("Enter");
    await expect(field.locator(".item")).toHaveCount(before + 1);
    await save;
}

async function clearChips(field: Locator): Promise<void> {
    while ((await field.locator(".item").count()) > 0) {
        const before = await field.locator(".item").count();
        const save = saved(field.page());

        await field.locator(".item .remove").first().click();
        await expect(field.locator(".item")).toHaveCount(before - 1);
        await save;
    }
}

async function addAlias(page: Page, address: string): Promise<string> {
    await page.goto("/settings/aliases");

    const account = page.locator("#settings-alias-list > div > div").first();
    await account.getByPlaceholder(/Add another address/i).fill(address);
    await account.getByRole("button", { name: "Add", exact: true }).click();
    await expect(page.getByText(address)).toBeVisible();

    return address;
}

async function removeAlias(page: Page, address: string): Promise<void> {
    await page.goto("/settings/aliases");

    const row = page.locator("#settings-alias-list li").filter({ hasText: address });

    if (0 === (await row.count())) {
        return;
    }

    await row.getByRole("button", { name: "Remove" }).first().click();
    await expect(row).toHaveCount(0);
}

async function replyToChips(page: Page): Promise<string> {
    const texts = await page.locator(`${ROW} .ts-control .item`).allTextContents();

    return texts.join(" ").toLowerCase();
}

async function pickFrom(page: Page, value: string): Promise<void> {
    await page.locator(`${DOCK} [data-compose--compose-target="fromBtn"]`).click({ timeout: 10_000 });
    await page
        .locator(`${DOCK} [data-compose--compose-target="fromDropdown"] button[data-value="${value}"]`)
        .click({ timeout: 10_000 });
}

test.describe("default Reply-To", () => {
    /** Two aliases, as in compose-default-bcc.spec.ts and for its reason. */
    test("the card saves it, a new window opens filled, and From trades it", async ({ page }) => {
        const stamp = Date.now();
        const accountReplyTo = `rt-account-${stamp}@example.test`;
        const aliasReplyTo = `rt-alias-${stamp}@example.test`;
        const typed = `rt-typed-${stamp}@example.test`;

        const inheriting = await addAlias(page, `rt-alias-a-${stamp}@example.test`);
        const overriding = await addAlias(page, `rt-alias-b-${stamp}@example.test`);

        try {
            let account = await openAccount(page);

            await addChip(accountChips(account), accountReplyTo);
            await expect(account.locator("[id^='compose-defaults-summary-']")).toContainText(`Replies to ${accountReplyTo}`);

            await account.locator("select[id^='exception-add-']").selectOption({ label: overriding });

            const exception = () => page
                .locator("[data-compose-defaults-account]").first()
                .locator("[data-compose-defaults-exception]").filter({ hasText: overriding });

            await expect(exception()).toBeVisible();
            await exception().locator("form[action$='/reply-to'][role='group']").getByRole("button", { name: "Its own list" }).click();

            const own = exception().locator("form[action$='/reply-to'] .ts-wrapper");
            await expect(own.locator(".item")).toHaveCount(1);
            await clearChips(own);
            await addChip(own, aliasReplyTo);

            account = await openAccount(page);
            await expect(account.locator("[data-compose-defaults-exception]").filter({ hasText: overriding })).toContainText(`Replies to ${aliasReplyTo}`);

            // A new window: the row is open on the account's Reply-To, and
            // the word on the From line is gone.
            await page.goto("/mail/inbox");
            await page.getByRole("link", { name: "Compose" }).first().click({ timeout: 10_000 });
            await expect(page.locator(ROW)).toBeVisible();
            await expect.poll(() => replyToChips(page)).toContain(accountReplyTo);
            await expect(page.locator(`${DOCK} [data-compose--compose-target="replyToBtn"]`)).toBeHidden();

            const accountId = await page
                .locator(`${DOCK} [data-compose--compose-target="fromDropdown"] button`)
                .first()
                .evaluate((node) => String((node as HTMLElement).dataset.value).split("|")[0]);

            await pickFrom(page, `${accountId}|${inheriting}`);

            const input = page.locator(`${ROW} .ts-control input`);
            await input.fill(typed, { timeout: 10_000 });
            await input.press("Enter");
            await expect.poll(() => replyToChips(page)).toContain(typed);

            // To the exception: its Reply-To replaces the account's; the typed one stays.
            await pickFrom(page, `${accountId}|${overriding}`);
            await expect.poll(() => replyToChips(page)).toContain(aliasReplyTo);
            expect(await replyToChips(page)).toContain(typed);
            expect(await replyToChips(page)).not.toContain(accountReplyTo);

            // Emptied, the row says in grey where replies go: the From
            // address, whichever is chosen. Not beside a chip.
            await expect(input).toHaveAttribute("placeholder", "");
            await page.locator(`${ROW} .item .remove`).first().click();
            await page.locator(`${ROW} .item .remove`).first().click();
            await expect(page.locator(`${ROW} .item`)).toHaveCount(0);
            await expect(input).toHaveAttribute("placeholder", overriding);

            await pickFrom(page, `${accountId}|${inheriting}`);
            await expect(input).toHaveAttribute("placeholder", "");
            await page.locator(`${ROW} .item .remove`).first().click();
            await expect(input).toHaveAttribute("placeholder", inheriting);
        } finally {
            await clearChips(accountChips(await openAccount(page)));
            await removeAlias(page, inheriting);
            await removeAlias(page, overriding);
        }
    });
});

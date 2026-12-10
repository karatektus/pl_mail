import type { Browser, Page } from "@playwright/test";
import { test, expect } from "./support/test";
import { consoleCommand, login, mailRow, seedUser } from "./support/config";

/**
 * Encrypted mail in a shared mailbox (#1032, #1033), through real keyrings:
 * the owner is asked for the key they already have for the mailbox's
 * address and shares it, mail encrypted to it arrives, and a member opens it
 * with their own copy — never with the owner's keys, which their browser does
 * not have.
 *
 * The mailbox is app:test:seed-shared-mailbox's "Support"; the mail is
 * encrypted in the owner's page to the mailbox's public key and delivered as
 * raw source by app:test:seed-crypto-mail --account.
 */
test.use({ storageState: { cookies: [], origins: [] } });

const PASSWORD = "a-password-for-sharing";
const SUPPORT = "support@plmail.test";

test.describe("encrypted mail in a shared mailbox", () => {
    test("the owner shares their key, and a member reads mail encrypted to it", async ({ browser }) => {
        const stamp = `${Date.now()}-${Math.floor(Math.random() * 1e6)}`;
        const owner = `share-owner-${stamp}@plmail.test`;
        const member = `share-member-${stamp}@plmail.test`;
        const late = `share-late-${stamp}@plmail.test`;
        const subject = `Sealed for the desk ${stamp}`;

        seedUser({ email: owner, password: PASSWORD, stretched: true });
        seedUser({ email: member, password: PASSWORD, stretched: true });
        seedUser({ email: late, password: PASSWORD, stretched: true });
        consoleCommand(`app:test:seed-shared-mailbox --email=${owner} --member=${member}:read --member=${late}:read`);

        // The member's keyring first, so the owner's hand-over includes them.
        const memberPage = await signedIn(browser, member);
        const ownerPage = await signedIn(browser, owner);

        // The owner is asked, and shares.
        await ownerPage.goto("/settings/encryption");
        const prompt = ownerPage.locator("[data-mailbox-key-request]");

        await expect(prompt).toBeVisible({ timeout: 15000 });
        await expect(prompt).toContainText(SUPPORT);
        await prompt.locator("[data-mailbox-key-request-hand-over]").click();
        await expect(prompt).toHaveCount(0, { timeout: 15000 });

        const [accountId, armored] = await ownerPage.evaluate(async (text) => {
            const openpgp = await import("openpgp");
            const state = await (await fetch("/keyring")).json();
            const key = state.mailboxKeys[0];
            const encrypted = await openpgp.encrypt({
                message: await openpgp.createMessage({ text }),
                encryptionKeys: await openpgp.readKey({ armoredKey: key.publicKey }),
                format: "armored",
            });

            return [key.accountId as number, encrypted as string];
        }, "Meet the courier at noon.");

        const raw = [
            "From: Courier <courier@e2e.test>",
            `To: ${SUPPORT}`,
            `Subject: ${subject}`,
            "MIME-Version: 1.0",
            "Content-Type: text/plain; charset=utf-8",
            "",
            armored.trim(),
            "",
        ].join("\r\n");

        consoleCommand(`app:test:seed-crypto-mail --email=${owner} --account=${SUPPORT} --subject="${subject}" --raw-base64=${Buffer.from(raw, "utf8").toString("base64")}`);

        // The member opens it with their copy of the mailbox's key.
        await memberPage.goto(`/mail/account/${accountId}`);
        await mailRow(memberPage, subject).click();
        await expect(memberPage.locator("pre[data-mail--encrypted-message-target=text]")).toHaveText("Meet the courier at noon.", { timeout: 15000 });

        // Somebody whose keys did not exist yet when it was shared waits for
        // the key, and is told so rather than that no key fits.
        const latePage = await signedIn(browser, late);

        await latePage.goto(`/mail/account/${accountId}`);
        await mailRow(latePage, subject).click();
        await expect(latePage.getByText("Nobody has handed you this shared mailbox's key yet.", { exact: false })).toBeVisible({ timeout: 15000 });

        // And so does the owner, whose own key for the address is the mailbox's now.
        await ownerPage.goto(`/mail/account/${accountId}`);
        await mailRow(ownerPage, subject).click();
        await expect(ownerPage.locator("pre[data-mail--encrypted-message-target=text]")).toHaveText("Meet the courier at noon.", { timeout: 15000 });
    });
});

/** A person signed in with their password, their keyring open in this page. */
async function signedIn(browser: Browser, email: string): Promise<Page> {
    const page = await (await browser.newContext()).newPage();

    await login(page, email, PASSWORD);
    await page.goto("/settings/encryption");
    await expect(page.getByText("Set up, and unlocked in this browser.")).toBeVisible({ timeout: 15000 });

    // The receiving key is made right after the keyring opens.
    await expect.poll(async () => page.evaluate(async () => ((await (await fetch("/keyring")).json()).receivingKeys ?? []).length), { timeout: 15000 }).toBeGreaterThan(0);

    return page;
}

import type { Browser, Page } from "@playwright/test";
import { test, expect } from "./support/test";
import { consoleCommand, consoleOutput, login, mailRow, seedUser } from "./support/config";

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
const DOCK = "#compose_dock";
const EDITOR = '[data-compose--compose-toolbar-target="editor"]';

test.describe("encrypted mail in a shared mailbox", () => {
    test("the owner shares their key, and a member reads mail encrypted to it", async ({ browser }) => {
        // Three people sign in with stretched passwords, a key is handed
        // over, a mail is sent and two are decrypted: 27 s on a green CI run,
        // over the default 30 s on a slower one (E2E on 934437a8).
        test.setTimeout(90_000);

        const stamp = `${Date.now()}-${Math.floor(Math.random() * 1e6)}`;
        const owner = `share-owner-${stamp}@plmail.test`;
        const member = `share-member-${stamp}@plmail.test`;
        const late = `share-late-${stamp}@plmail.test`;
        const subject = `Sealed for the desk ${stamp}`;

        seedUser({ email: owner, password: PASSWORD, stretched: true });
        seedUser({ email: member, password: PASSWORD, stretched: true });
        seedUser({ email: late, password: PASSWORD, stretched: true });
        consoleCommand(`app:test:seed-shared-mailbox --email=${owner} --member=${member}:read+as --member=${late}:read`);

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
        await openConversation(memberPage, accountId, subject);
        await expect(memberPage.locator("pre[data-mail--encrypted-message-target=text]")).toHaveText("Meet the courier at noon.", { timeout: 15000 });

        // Somebody whose keys did not exist yet when it was shared waits for
        // the key, and is told so rather than that no key fits.
        const latePage = await signedIn(browser, late);

        await openConversation(latePage, accountId, subject);
        await expect(latePage.getByText("Nobody has handed you this shared mailbox's key yet.", { exact: false })).toBeVisible({ timeout: 15000 });

        // And so does the owner, whose own key for the address is the mailbox's now.
        await openConversation(ownerPage, accountId, subject);
        await expect(ownerPage.locator("pre[data-mail--encrypted-message-target=text]")).toHaveText("Meet the courier at noon.", { timeout: 15000 });

        // A member sends as the mailbox (#1034): signed with its key, and
        // encrypted to it as well as to the recipient — here the mailbox
        // itself, which makes a recipient with a key without a third person.
        const reply = `Sealed from the desk ${stamp}`;
        const fingerprint = await memberPage.evaluate(async () => (await (await fetch("/keyring")).json()).mailboxKeys[0].fingerprint as string);

        await memberPage.goto("/mail/inbox");
        await memberPage.getByRole("link", { name: "Compose" }).first().click();
        await expect(memberPage.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control`).first()).toBeVisible();
        await memberPage.locator(`${DOCK} select[data-compose--compose-target="accountSelect"]`).selectOption(`${accountId}|${SUPPORT}`, { force: true });

        const to = memberPage.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();

        await to.fill(SUPPORT);
        await to.press("Enter");
        await memberPage.locator(`${DOCK} [data-compose--compose-target="subject"]`).fill(reply);
        await memberPage.locator(`${DOCK} ${EDITOR}`).fill("The courier came early.");
        await expect(memberPage.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeVisible({ timeout: 15000 });
        await memberPage.locator(`${DOCK} [data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]`).click();

        await expect.poll(() => held(owner, reply)?.entity ?? null, { timeout: 15000 }).not.toBeNull();

        const sent = held(owner, reply)!;

        expect(sent.seal?.kind).toBe("encrypted");
        expect(sent.seal?.signer).toBe(fingerprint.toLowerCase());
        expect(sent.seal?.fingerprints).toContain(fingerprint.toLowerCase());
        expect(sent.entity).not.toContain("courier");

        const echo = `${reply} (as received)`;

        consoleCommand(`app:test:seed-crypto-mail --email=${owner} --account=${SUPPORT} --subject="${echo}" --raw-base64=${Buffer.from(`From: ${SUPPORT}\r\nTo: ${SUPPORT}\r\nSubject: ${echo}\r\nMIME-Version: 1.0\r\n${sent.entity}`, "utf8").toString("base64")}`);

        await openConversation(memberPage, accountId, echo);

        const frame = memberPage.frameLocator("iframe[data-mail--encrypted-message-target=frame]");

        await expect(frame.getByText("The courier came early.").or(memberPage.locator("pre[data-mail--encrypted-message-target=text]"))).toBeVisible({ timeout: 15000 });
        await expect(memberPage.getByTestId("crypto-banner")).toContainText("End-to-end encrypted");
    });
});

/**
 * Opens a conversation by its own URL, found in the mailbox's list: a click on
 * the row can land while a new-mail push from this spec's own seeding redraws
 * the list, and then opens nothing.
 */
async function openConversation(page: Page, accountId: number, subject: string): Promise<void> {
    await page.goto(`/mail/account/${accountId}`);

    const href = await mailRow(page, subject).locator("a[href^='/mail/thread/']").first().getAttribute("href");

    expect(href).not.toBeNull();
    await page.goto(href!);
}

/** What the server holds of the latest message with this subject in the owner's mailboxes. */
function held(owner: string, subject: string): { entity: string | null; seal: { kind?: string; signer?: string; fingerprints?: string[] } | null } | null {
    return JSON.parse(consoleOutput(`app:test:dump-sealed-message --email=${owner} --subject="${subject}"`).trim());
}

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

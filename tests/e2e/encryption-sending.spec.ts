import type { Browser, Page } from "@playwright/test";
import { test, expect } from "./support/test";
import { consoleCommand, consoleOutput, login, mailRow, seedUser } from "./support/config";

/**
 * Writing encrypted mail, phase 5 of issue #28: the draft is sealed in the
 * browser before it is saved, and the message is built and encrypted here
 * before it is handed to the server to send.
 *
 * The test environment sends nothing — no worker takes the send queue — so
 * what is checked is what the browser hands over, which is the whole of what
 * is new: the server's copy of the draft (app:test:dump-sealed-message), and
 * the message built for sending, which is then delivered back into the inbox
 * (app:test:seed-crypto-mail) and opened by the reading pane like any
 * encrypted mail. Composer to reader, with no key but the person's own.
 *
 * Mail to oneself is encrypted to one's own key, which every person here has;
 * that is what makes a recipient with a key without a second person.
 */
test.use({ storageState: { cookies: [], origins: [] } });

const PASSWORD = "a-password-for-writing";
const OWN = "mailbox@e2e.test";
const DOCK = "#compose_dock";
const EDITOR = '[data-compose--compose-toolbar-target="editor"]';

test.describe("writing encrypted mail", () => {
    test("seals the draft, and builds a message only the recipients can read", async ({ page }) => {
        const email = await person(page);
        const subject = `Sealed letter ${Date.now()}`;

        await compose(page, [OWN], subject, "The plan is in the attic.");
        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeVisible();

        // The server keeps ciphertext and nothing else.
        await expect.poll(() => held(email, subject)?.sealedDraft ?? false, { timeout: 15000 }).toBe(true);

        const draft = held(email, subject)!;

        expect(draft.bodyText).toBeNull();
        expect(draft.bodyHtml).toBeNull();
        expect(draft.draft).toContain("-----BEGIN PGP MESSAGE-----");
        expect(draft.draft).not.toContain("attic");

        await page.locator(`${DOCK} [data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]`).click();
        await expect.poll(() => held(email, subject)?.entity ?? null, { timeout: 15000 }).not.toBeNull();

        const sent = held(email, subject)!;

        expect(sent.seal?.kind).toBe("encrypted");
        expect(sent.seal?.recipients).toEqual([OWN]);
        expect(sent.entity).toContain("multipart/encrypted");
        expect(sent.entity).not.toContain("attic");

        // Back in through the front door: the reading pane opens it.
        const echo = `${subject} (as received)`;

        consoleCommand(`app:test:seed-crypto-mail --email=${email} --subject="${echo}" --raw-base64=${Buffer.from(`From: ${OWN}\r\nTo: ${OWN}\r\nSubject: ${echo}\r\nMIME-Version: 1.0\r\n${sent.entity}`, "utf8").toString("base64")}`);

        await page.goto("/mail/inbox");
        await mailRow(page, echo).click();

        const frame = page.frameLocator("iframe[data-mail--encrypted-message-target=frame]");
        const text = page.locator("pre[data-mail--encrypted-message-target=text]");

        await expect(frame.getByText("The plan is in the attic.").or(text)).toBeVisible({ timeout: 15000 });
        await expect(page.getByTestId("crypto-banner")).toContainText("End-to-end encrypted");
    });

    test("seals an attachment in the browser, and delivers it inside the encrypted message", async ({ page }) => {
        const email = await person(page);
        const subject = `Sealed attachment ${Date.now()}`;

        await compose(page, [OWN], subject, "The plan is attached.");
        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeVisible();

        await page.locator(`${DOCK} input[type=file][data-compose--compose-target=fileInput]`).setInputFiles({
            name: "plan.txt",
            mimeType: "text/plain",
            buffer: Buffer.from("Under the third floorboard."),
        });

        await expect(page.locator(`${DOCK} [data-testid=sealed-attachment]`)).toHaveText("plan.txt", { timeout: 15000 });
        expect(held(email, subject)?.parts).toEqual([{ name: "plan.txt", sealed: true }]);

        await page.locator(`${DOCK} [data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]`).click();
        await expect.poll(() => held(email, subject)?.entity ?? null, { timeout: 15000 }).not.toBeNull();

        const echo = `${subject} (as received)`;

        consoleCommand(`app:test:seed-crypto-mail --email=${email} --subject="${echo}" --raw-base64=${Buffer.from(`From: ${OWN}\r\nTo: ${OWN}\r\nSubject: ${echo}\r\nMIME-Version: 1.0\r\n${held(email, subject)!.entity}`, "utf8").toString("base64")}`);

        await page.goto("/mail/inbox");
        await mailRow(page, echo).click();

        await expect(page.getByRole("link", { name: "plan.txt" })).toBeVisible({ timeout: 15000 });
    });

    test("signs mail that goes out unencrypted to somebody whose key plMail knows", async ({ page }) => {
        const email = await person(page);
        const subject = `Signed, not sealed ${Date.now()}`;

        await compose(page, [OWN, "nobody-with-a-key@example.test"], subject, "Readable, and provably mine.");
        await expect(page.getByTestId("compose-crypto-hint")).toBeVisible({ timeout: 15000 });

        await page.locator(`${DOCK} [data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]`).click();
        await expect.poll(() => held(email, subject)?.entity ?? null, { timeout: 15000 }).not.toBeNull();

        const sent = held(email, subject)!;

        expect(sent.seal?.kind).toBe("signed");
        expect(sent.entity).toContain("multipart/signed");
        expect(sent.entity).toContain("application/pgp-signature");
        expect(sent.bodyText).toContain("Readable, and provably mine.");
    });

    test("keeps the subject inside the encryption, and shows it again where the key is", async ({ page }) => {
        const email = await person(page);
        const subject = `Pumpkin plans ${Date.now()}`;

        await compose(page, [OWN], subject, "The pumpkins arrive on Friday.");
        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeVisible();
        await page.locator(`${DOCK} [data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]`).click();
        await expect.poll(() => held(email, subject)?.entity ?? null, { timeout: 15000 }).not.toBeNull();

        const sent = held(email, subject)!;

        expect(sent.seal?.protectedSubject).toBe(true);
        expect(sent.entity).not.toContain("Pumpkin");

        // Delivered the way it leaves: "..." outside, the subject within.
        consoleCommand(`app:test:seed-crypto-mail --email=${email} --subject="..." --raw-base64=${Buffer.from(`From: ${OWN}\r\nTo: ${OWN}\r\nSubject: ...\r\nMIME-Version: 1.0\r\n${sent.entity}`, "utf8").toString("base64")}`);

        await page.goto("/mail/inbox");
        await mailRow(page, "...").first().click();

        await expect(page.getByTestId("crypto-subject")).toContainText(subject, { timeout: 15000 });
        await expect(page.locator("[data-thread-subject]")).toHaveText(subject);

        await page.getByRole("link", { name: "Reply", exact: true }).first().click();
        await expect(page.locator(`#compose_inline [data-compose--compose-target="subject"]`)).toHaveValue(`Re: ${subject}`, { timeout: 15000 });
    });

    test("opens a sealed draft again in the editor", async ({ page }) => {
        const email = await person(page);
        const subject = `Sealed draft ${Date.now()}`;

        await compose(page, [OWN], subject, "Second paragraph, still secret.");
        await expect.poll(() => held(email, subject)?.sealedDraft ?? false, { timeout: 15000 }).toBe(true);

        await page.goto("/mail/drafts");
        await mailRow(page, subject).click();

        await expect(page.locator(`${DOCK} ${EDITOR}, #compose_inline ${EDITOR}`).first()).toContainText("Second paragraph, still secret.", { timeout: 15000 });
    });

    test("keeps Encrypt and Sign switched off when a sealed draft is opened again", async ({ page }) => {
        const email = await person(page);
        const subject = `Changed my mind ${Date.now()}`;

        // Reported in #703: mail to one's own address is encrypted by itself,
        // so the draft is sealed; switched off afterwards, the draft opened
        // again from Drafts was encrypted once more and went out as "...".
        await compose(page, [OWN], subject, "Only moving this between my accounts.");
        await expect.poll(() => held(email, subject)?.sealedDraft ?? false, { timeout: 15000 }).toBe(true);

        for (const toggle of ["compose-encrypt-toggle", "compose-sign-toggle"]) {
            await page.locator(`${DOCK} button[aria-label="More options"]`).click();
            await page.locator(`${DOCK} [data-testid=${toggle}]`).click();
        }

        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeHidden();

        // The switches alone are what changed; the draft is saved for them.
        const before = held(email, subject)!.draft;

        await expect.poll(() => held(email, subject)?.draft, { timeout: 15000 }).not.toBe(before);

        await page.goto("/mail/drafts");
        await mailRow(page, subject).click();

        const window = page.locator(`${DOCK}, #compose_inline`).filter({ has: page.locator(EDITOR) }).first();

        await expect(window.locator(EDITOR)).toContainText("Only moving this", { timeout: 15000 });
        await expect(window.locator("[data-compose--encryption-target=encryptButton]")).toHaveAttribute("aria-pressed", "false");
        await expect(window.locator("[data-testid=compose-sign-toggle]")).toHaveAttribute("aria-checked", "false");

        await window.locator('[data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]').click();
        await expect.poll(() => held(email, subject)?.entity ?? null, { timeout: 15000 }).not.toBeNull();

        const sent = held(email, subject)!;

        expect(sent.seal?.kind).toBe("plain");
        expect(sent.seal?.protectedSubject ?? false).toBe(false);
        expect(sent.entity).not.toContain("multipart/encrypted");
        expect(sent.entity).not.toContain("multipart/signed");
        expect(sent.entity).toContain(Buffer.from("Only moving this between my accounts.").toString("base64"));
    });

    test("remembers encryption off for one's own address from the lock's panel", async ({ page }) => {
        await person(page);

        // #703: mail to one's own Gmail address, read in Gmail's own app,
        // has to stay readable there — every time, not only when somebody
        // remembers to switch the lock off.
        await compose(page, [OWN], `Off for good ${Date.now()}`, "Moving this to my other account.");
        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeVisible({ timeout: 15000 });

        await page.locator(`${DOCK} button[aria-label="More options"]`).click();
        await page.locator(`${DOCK} [data-testid=compose-encrypt-toggle]`).click();

        const panel = page.locator(`${DOCK} [data-testid=compose-encrypt-policy]`);
        const row = panel.locator("li").filter({ hasText: OWN });

        await expect(panel).toBeVisible();
        await expect(row.locator("input[value=auto]")).toBeChecked();

        await row.getByText("Off", { exact: true }).click();

        await expect(row.locator("input[value=never]")).toBeChecked();
        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeHidden();

        // Looking away closes it; nothing to confirm.
        await page.locator(`${DOCK} [data-compose--compose-target="subject"]`).click();
        await expect(panel).toBeHidden();

        // The next message to that address starts unencrypted, and its
        // panel shows the choice kept on the server.
        await compose(page, [OWN], `Still off ${Date.now()}`, "And this one too.");
        // The chip's lock says the answer about the address has arrived.
        await expect(page.locator(`${DOCK} [data-encryption-lock]`)).toHaveCount(1, { timeout: 15000 });
        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeHidden();

        await page.locator(`${DOCK} button[aria-label="More options"]`).click();
        await page.locator(`${DOCK} [data-testid=compose-encrypt-toggle]`).click();

        await expect(panel.locator("li").filter({ hasText: OWN }).locator("input[value=never]")).toBeChecked({ timeout: 15000 });
    });

    test("leaves the lock's panel with Escape without closing the window", async ({ page }) => {
        await person(page);
        const subject = `Just looking ${Date.now()}`;

        await compose(page, [OWN, "nobody-with-a-key@example.test"], subject, "Nothing to decide.");
        await expect(page.getByTestId("compose-crypto-hint")).toContainText("nobody-with-a-key@example.test", { timeout: 15000 });

        await page.locator(`${DOCK} button[aria-label="More options"]`).click();
        await page.locator(`${DOCK} [data-testid=compose-encrypt-toggle]`).click();

        const panel = page.locator(`${DOCK} [data-testid=compose-encrypt-policy]`);

        await expect(panel).toBeVisible();
        // No key, no switch: nothing could be remembered for it.
        await expect(panel.locator("li").filter({ hasText: "nobody-with-a-key@example.test" }).locator("input")).toHaveCount(0);

        await page.keyboard.press("Escape");

        await expect(panel).toBeHidden();
        await expect(page.locator(`${DOCK} ${EDITOR}`)).toBeVisible();
    });

    test("lines an encrypted draft's row up like any other row", async ({ page }) => {
        const email = await person(page);
        const subject = `Sealed row ${Date.now()}`;

        await compose(page, [OWN], subject, "Nothing to see in the list.");
        await expect.poll(() => held(email, subject)?.sealedDraft ?? false, { timeout: 15000 }).toBe(true);

        // Reported at desktop width (#28, comment 6216252504): the subject and
        // the "Encrypted message" snippet sat two pixels above the recipient.
        // The row now says it with a lock in front of the subject and has no
        // placeholder snippet, and the subject still has to sit on the
        // recipient's line. 1280 is the two-line row, where the subject shares
        // the recipient's line; 1700 and 2200 are the one-line row.
        for (const width of [1280, 1700, 2200]) {
            await page.setViewportSize({ width, height: 900 });
            await page.goto("/mail/drafts");

            const row = mailRow(page, subject);

            await expect(row.locator("[data-row-subject] [data-row-encrypted]")).toBeVisible();
            await expect(row.locator("[data-row-snippet]")).toHaveText("");

            const middle = await row.evaluate((element) => {
                const centre = (selector: string): number => {
                    const box = element.querySelector(selector)!.getBoundingClientRect();

                    return box.top + box.height / 2;
                };

                return { sender: centre("[data-row-sender] .truncate"), subject: centre("[data-row-subject]") };
            });

            expect(Math.abs(middle.subject - middle.sender), `the subject against the recipient at ${width}px`).toBeLessThanOrEqual(1);
        }
    });

    test("says why a message that cannot be encrypted was not sent, until it can be", async ({ page }) => {
        const email = await person(page);
        const subject = `No key for them ${Date.now()}`;
        const errors: string[] = [];

        page.on("pageerror", (error) => errors.push(error.message));

        await compose(page, [OWN, "nobody-with-a-key@example.test"], subject, "Only if it is encrypted.");

        const hint = page.getByTestId("compose-crypto-hint");
        const toggle = page.locator(`${DOCK} [data-compose--encryption-target=encryptButton]`);

        // The lookup's answer first, or the press meets the plan before it.
        await expect(hint).toBeVisible({ timeout: 15000 });
        await toggle.click();
        await expect(hint).toContainText("There is no key for nobody-with-a-key@example.test");

        await send(page);

        // #841: clearing the status line threw before anything was said, and
        // the first report went under To, where it outlived its recipient.
        await expect(page.locator(`${DOCK} [data-compose--compose-target=saveStatus]`)).not.toHaveText("Encrypting…");
        await expect(hint).toBeVisible();
        await expect(hint).toHaveClass(/text-danger/);
        await expect(hint.getByRole("button", { name: "Unlock them" })).toBeHidden();
        await expect(page.locator(`${DOCK} [data-compose--compose-target=errors]`)).toBeHidden();
        expect(errors).toEqual([]);
        expect(held(email, subject)?.entity ?? null).toBeNull();

        await page.locator(`${DOCK} .ts-control .item`).filter({ hasText: "nobody-with-a-key" }).locator(".remove").click();
        await expect(hint).toBeHidden();
    });

    test("offers to unlock the keys a send needs, and sends once they are open", async ({ page, browser }) => {
        // Two browsers, and a key derived from the password in each.
        test.slow();

        const email = await person(page);
        const subject = `Locked out ${Date.now()}`;
        const returning = await locked(page, browser);
        const errors: string[] = [];

        returning.on("pageerror", (error) => errors.push(error.message));

        await compose(returning, [OWN], subject, "Typed while the keys were locked.");

        const dialog = returning.locator("#keyring-unlock-dialog");
        const hint = returning.getByTestId("compose-crypto-hint");

        // The autosave is the first to ask.
        await expect(dialog).toBeVisible({ timeout: 15000 });
        await dialog.getByRole("button", { name: "Not now" }).click();
        await expect(hint).toContainText("Not saved");

        await send(returning);
        await expect(dialog).toBeVisible({ timeout: 15000 });
        await dialog.getByRole("button", { name: "Not now" }).click();

        await expect(hint).toContainText("Unlock them to send this message");
        await expect(hint).toHaveClass(/text-danger/);
        await expect(returning.locator(`${DOCK} [data-compose--compose-target=errors]`)).toBeHidden();
        await expect(returning.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first()).not.toHaveAttribute("aria-invalid", "true");
        expect(errors).toEqual([]);
        expect(held(email, subject)).toBeNull();

        await unlock(returning);
        await expect(hint).toBeHidden({ timeout: 15000 });

        // Saved without another keystroke, and not sent by the button.
        await expect.poll(() => held(email, subject)?.sealedDraft ?? false, { timeout: 15000 }).toBe(true);
        expect(held(email, subject)!.entity).toBeNull();

        await send(returning);
        await expect.poll(() => held(email, subject)?.entity ?? null, { timeout: 15000 }).not.toBeNull();
        expect(held(email, subject)!.seal?.kind).toBe("encrypted");

        await returning.context().close();
    });

    test("saves what could not be saved as soon as the keys are unlocked", async ({ page, browser }) => {
        // Two browsers, and a key derived from the password in each.
        test.slow();

        const email = await person(page);
        const subject = `Waiting for the keys ${Date.now()}`;
        const returning = await locked(page, browser);

        await compose(returning, [OWN], subject, "Typed once, and nothing after.");

        const dialog = returning.locator("#keyring-unlock-dialog");

        // No send in between, which schedules an autosave of its own: here
        // nothing but the unlocking is left to save the draft.
        await expect(dialog).toBeVisible({ timeout: 15000 });
        await dialog.getByRole("button", { name: "Not now" }).click();
        await expect(returning.getByTestId("compose-crypto-hint")).toContainText("Not saved");
        expect(held(email, subject)).toBeNull();

        await unlock(returning);
        await expect.poll(() => held(email, subject)?.sealedDraft ?? false, { timeout: 15000 }).toBe(true);

        await returning.context().close();
    });

    test("stops asking for the keys once encryption is switched off", async ({ page, browser }) => {
        await person(page);

        const returning = await locked(page, browser);

        await compose(returning, [OWN], `Never mind ${Date.now()}`, "Then in the open.");

        const dialog = returning.locator("#keyring-unlock-dialog");
        const hint = returning.getByTestId("compose-crypto-hint");

        await expect(dialog).toBeVisible({ timeout: 15000 });
        await dialog.getByRole("button", { name: "Not now" }).click();
        await expect(hint.getByRole("button", { name: "Unlock them" })).toBeVisible();

        await returning.locator(`${DOCK} [data-compose--encryption-target=encryptButton]`).click();
        await expect(hint).toBeHidden();

        await returning.context().close();
    });

    test("opens a sealed draft with the button when its keys were locked", async ({ page, browser }) => {
        // Two browsers, and a key derived from the password in each.
        test.slow();

        const email = await person(page);
        const subject = `Sealed and shut ${Date.now()}`;

        await compose(page, [OWN], subject, "Behind the second door.");
        await expect.poll(() => held(email, subject)?.sealedDraft ?? false, { timeout: 15000 }).toBe(true);

        const returning = await locked(page, browser);

        await returning.goto("/mail/drafts");
        await mailRow(returning, subject).click();

        const dialog = returning.locator("#keyring-unlock-dialog");
        const hint = returning.getByTestId("compose-crypto-hint");
        const editor = returning.locator(`${DOCK} ${EDITOR}, #compose_inline ${EDITOR}`).first();

        await expect(dialog).toBeVisible({ timeout: 15000 });

        // The recipients' answer repaints the hint, which is what took this
        // note away again.
        const lookup = returning.waitForResponse((response) => response.url().includes("recipients"));

        await dialog.getByRole("button", { name: "Not now" }).click();
        await lookup;
        await expect(hint).toContainText("Unlock them to keep writing");
        await expect(editor).toHaveAttribute("contenteditable", "false");

        await unlock(returning);
        await expect(editor).toContainText("Behind the second door.", { timeout: 15000 });
        await expect(editor).toHaveAttribute("contenteditable", "true");
        await expect(hint).toBeHidden();

        await returning.context().close();
    });

    test("says so when not every recipient can be reached encrypted", async ({ page }) => {
        await person(page);

        await compose(page, [OWN, "nobody-with-a-key@example.test"], `Mixed company ${Date.now()}`, "Hello, both of you.");

        await expect(page.getByTestId("compose-crypto-hint")).toContainText("nobody-with-a-key@example.test", { timeout: 15000 });
        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeHidden();
    });

    /**
     * #1237. Where replies go is no recipient: nothing is sent there, so it
     * needs no key. `[replyToAddresses]` used to be read as To, and an address
     * without a key in it stopped the mail being encrypted.
     */
    test("encrypts with a Reply-To nobody has a key for, to the recipients alone", async ({ page }) => {
        const email = await person(page);
        const subject = `Replies elsewhere ${Date.now()}`;

        await compose(page, [OWN], subject, "Answers go to the team.");

        await page.locator(`${DOCK} [data-compose--compose-target="replyToBtn"]`).click();
        const replyTo = page.locator(`${DOCK} [data-compose--compose-target="replyToField"] .ts-control input`);
        await replyTo.fill("nobody-with-a-key@example.test");
        await replyTo.press("Enter");

        await expect(page.locator(`${DOCK} [data-testid=compose-encrypted]`)).toBeVisible({ timeout: 15000 });
        await expect(page.getByTestId("compose-crypto-hint")).not.toContainText("nobody-with-a-key@example.test");

        await send(page);
        await expect.poll(() => held(email, subject)?.entity ?? null, { timeout: 15000 }).not.toBeNull();
        expect(held(email, subject)!.seal?.recipients).toEqual([OWN]);
    });

    test("quotes an encrypted message decrypted, in a reply that is encrypted too", async ({ page }) => {
        const email = await person(page);
        const subject = `Sealed question ${Date.now()}`;
        const armored = await page.evaluate(async (plaintext) => {
            const openpgp = await import("openpgp");
            const keyring = await (await fetch("/keyring")).json();
            const key = await openpgp.readKey({ armoredKey: keyring.addressKeys[0].publicKey });

            return openpgp.encrypt({ message: await openpgp.createMessage({ text: plaintext }), encryptionKeys: key, format: "armored" });
        }, "Where is the plan?");

        consoleCommand(`app:test:seed-crypto-mail --email=${email} --subject="${subject}" --raw-base64=${Buffer.from([
            `From: E2E Sender <sender@e2e.test>`,
            `To: ${OWN}`,
            `Subject: ${subject}`,
            "MIME-Version: 1.0",
            "Content-Type: text/plain; charset=utf-8",
            "",
            armored.trim(),
            "",
        ].join("\r\n"), "utf8").toString("base64")}`);

        await page.goto("/mail/inbox");
        await mailRow(page, subject).click();
        await page.getByRole("link", { name: "Reply", exact: true }).first().click();

        const editor = page.locator(`#compose_inline ${EDITOR}`);

        await expect(editor).toContainText("Where is the plan?", { timeout: 15000 });
        await expect(page.locator("#compose_inline [data-compose--encryption-target=encryptButton]")).toHaveAttribute("aria-pressed", "true");
    });
});

/** A signed-in person with a keyring and the seeded mailbox address. */
async function person(page: Page): Promise<string> {
    const email = `writer-${Date.now()}-${Math.floor(Math.random() * 1e6)}@plmail.test`;

    seedUser({ email, password: PASSWORD, stretched: true });
    consoleCommand(`app:test:seed-mail --email=${email}`);

    await login(page, email, PASSWORD);
    await page.goto("/settings/encryption");
    await expect(page.getByText("Set up, and unlocked in this browser.")).toBeVisible({ timeout: 15000 });

    return email;
}

async function compose(page: Page, recipients: string[], subject: string, body: string): Promise<void> {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();
    await expect(page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control`).first()).toBeVisible();

    const to = page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();

    for (const recipient of recipients) {
        await to.fill(recipient);
        await to.press("Enter");
    }

    await page.locator(`${DOCK} [data-compose--compose-target="subject"]`).fill(subject);
    await page.locator(`${DOCK} ${EDITOR}`).fill(body);
}

/** The same person in a browser that only kept the cookie: signed in, keys locked. */
async function locked(page: Page, browser: Browser): Promise<Page> {
    const remembered = (await page.context().cookies()).filter((cookie) => "REMEMBERME" === cookie.name);

    expect(remembered).toHaveLength(1);

    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });

    await context.addCookies(remembered);

    return context.newPage();
}

async function unlock(page: Page): Promise<void> {
    const dialog = page.locator("#keyring-unlock-dialog");

    await page.getByTestId("compose-crypto-hint").getByRole("button", { name: "Unlock them" }).click();
    await dialog.getByLabel("Password").fill(PASSWORD);
    await dialog.getByRole("button", { name: "Unlock" }).click();
    await expect(dialog).toBeHidden({ timeout: 15000 });
}

async function send(page: Page): Promise<void> {
    await page.locator(`${DOCK} [data-compose-send-pill="bar"] [data-compose--compose-target="sendBtn"]`).click();
}

type Held = {
    bodyText: string | null;
    bodyHtml: string | null;
    sealedDraft: boolean;
    seal: { kind: string; recipients: string[]; fingerprints: string[]; protectedSubject?: boolean } | null;
    draft: string | null;
    entity: string | null;
    parts: Array<{ name: string; sealed: boolean }>;
};

function held(email: string, subject: string): Held | null {
    return JSON.parse(consoleOutput(`app:test:dump-sealed-message --email=${email} --subject="${subject}"`).trim());
}

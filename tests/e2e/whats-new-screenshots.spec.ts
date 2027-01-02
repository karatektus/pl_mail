import { test, expect } from "./support/test";
import { TEST_DEMO, TEST_DEMO_ADMIN, TEST_USER, ajaxPost, consoleCommand, login, logout, mailRow, seed, seedUser } from "./support/config";
import { rowAction } from "./support/rows";
import { accountMenuItem } from "./support/account-menu";
import { col, pane, row, useWorkspace } from "./support/workspace";

/**
 * The pictures beside highlighted entries in What's new (#165).
 *
 * A highlight in CHANGELOG.md may name a screenshot —
 * `<!-- highlight screenshot=pull-to-sync -->` — and the dialog shows
 * public/whats-new/pull-to-sync.png beside it. Each picture is taken here,
 * against the demo mailbox, by the pull request that adds the feature: one
 * test per name, named as the file is. ChangelogReaderTest fails while a
 * highlight names a picture that does not exist.
 *
 * Opt-in, like the README's pictures, and run by the same command, whose
 * filter matches this file too:
 *
 *   npm run test:e2e:screenshots
 *
 * By name, not by release: the pull request does not know which release it
 * will ship in, and a picture is of a feature, which outlives the release.
 *
 * CROPPED TO WHAT IT IS OF. The dialog shows a picture at about 220 pixels
 * wide, and a whole window at that size is a sidebar and a blur; the card or
 * pane the feature lives in is something a person can read.
 */
const OUT = "public/whats-new";

test.use({ viewport: { width: 1200, height: 750 } });

type Page = import("@playwright/test").Page;
type Locator = import("@playwright/test").Locator;

async function capture(page: Page, name: string, of: Locator, maxHeight?: number): Promise<void> {
    await expect(page.locator('[class^="exception"], [class*=" exception"], .trace'), `${name}.png would have been an error page`).toHaveCount(0);
    await expect(page).not.toHaveTitle(/exception|forbidden|error/i);

    await page.waitForLoadState("networkidle");
    await page.waitForTimeout(400);
    if (undefined === maxHeight) {
        await of.screenshot({ path: `${OUT}/${name}.png` });

        return;
    }

    // A panel taller than the window: its top, which is where the feature is.
    await of.scrollIntoViewIfNeeded();
    const box = await of.boundingBox();
    expect(box, `${name}: nothing to photograph`).not.toBeNull();
    await page.screenshot({ path: `${OUT}/${name}.png`, clip: { ...box!, height: Math.min(box!.height, maxHeight) } });
}

/** The settings card with this heading. */
async function card(page: Page, section: string, heading: string): Promise<Locator> {
    await page.goto(`/settings/${section}`);

    const found = page.locator("section", { has: page.locator("h2", { hasText: heading }) }).first();
    await expect(found).toBeVisible();

    return found;
}

test.describe("What's new screenshots", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /** The dialog itself, for its own entry: opened from the ? the way somebody finds it again. */
    test("whats-new", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.locator("[data-whats-new-menu] > button").click();
        await page.getByRole("menuitem", { name: "What's new" }).click();

        await expect(page.locator("#modal [data-whats-new-notes]")).toBeVisible();
        await capture(page, "whats-new", page.locator("[data-ui--modal-panel]"));
    });

    test("inbox-tabs", async ({ page }) => {
        await capture(page, "inbox-tabs", await card(page, "categories", "Tabs"));
    });

    /** An address of its own, so the sender-name field under it is in the picture. */
    test("sender-names", async ({ page }) => {
        const addresses = await card(page, "aliases", "Email addresses");

        if (0 === (await addresses.getByText("priya.studio@example.com").count())) {
            await addresses.getByPlaceholder(/another address/i).fill("priya.studio@example.com");
            await addresses.getByRole("button", { name: "Add", exact: true }).click();
            await expect(addresses.getByText("priya.studio@example.com")).toBeVisible();
        }

        // Typed, not saved: the picture is of the field, not of a name anybody chose.
        await addresses.locator("input[placeholder]").filter({ hasNot: page.locator("[placeholder*='another address' i]") }).first().fill("Priya at the studio");

        await capture(page, "sender-names", addresses);
    });

    test("html-signature", async ({ page }) => {
        const signature = await card(page, "signature", "Signatures");

        await signature.getByRole("button", { name: "HTML", exact: true }).click();
        await signature.locator('[data-settings--signature-source-target="source"]').fill(
            '<p><strong>Priya Raman</strong><br><span style="color:#7d6b4f">Raman Joinery</span> · Workshop 3, Brunnengasse 12</p>'
            + '<p><a href="https://example.com">example.com</a> · +41 44 000 00 00</p>',
        );
        await signature.getByRole("button", { name: "Rendered", exact: true }).click();
        await page.waitForTimeout(500);

        await capture(page, "html-signature", signature);
    });
});

/**
 * The v0.4.0 highlights. The demo mailbox again, apart from encryption, which
 * needs a keyring the browser has made and opened: a person of its own, signed
 * in through the form so that happens, writing to their own address, which is
 * the one recipient whose key is certain to be there.
 */
test.describe("What's new screenshots, v0.4.0", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    /** The add-account form with POP3 chosen: the toggle, the POP3 host and the delete choice. */
    test("pop3-accounts", async ({ page }) => {
        // Tall enough for the whole form, so the modal does not scroll the
        // delete choice away under its own footer.
        await page.setViewportSize({ width: 1200, height: 1400 });
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
        await page.goto("/settings/accounts");
        await page.locator("section").filter({ has: page.locator("#settings-account-list") })
            .getByRole("button", { name: "Add account" }).click();

        const modal = page.locator("#modal");
        await expect(modal.locator('input[name="account[imapHost]"]')).toBeVisible();

        await modal.getByRole("radiogroup").getByText("POP3", { exact: true }).click();
        await expect(modal.getByText("Incoming — POP3")).toBeVisible();
        await modal.locator('input[name="account[imapHost]"]').fill("pop.example.com");

        // From the protocol choice down to what happens to the server's copy:
        // the part of the form that is new. The top is the same as ever.
        const panel = page.locator("[data-ui--modal-panel]");
        const from = modal.getByText("Incoming protocol", { exact: false }).first();
        const to = modal.locator('select[name="account[pop3DeleteMode]"] + .ts-wrapper');

        await to.scrollIntoViewIfNeeded();
        await from.scrollIntoViewIfNeeded();
        await page.waitForTimeout(300);

        const [p, a, b] = [await panel.boundingBox(), await from.boundingBox(), await to.boundingBox()];
        expect(p && a && b, "pop3-accounts: the protocol choice and the delete choice are both on screen").toBeTruthy();

        await page.waitForLoadState("networkidle");
        await page.screenshot({
            path: `${OUT}/pop3-accounts.png`,
            clip: { x: p!.x, y: a!.y - 16, width: p!.width, height: b!.y + b!.height + 58 - (a!.y - 16) },
        });
    });

    /** Settings → Appearance → Logo with an upload worn: the "Your own" tile, and the top bar wearing it. */
    test("custom-logo", async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
        await page.goto("/settings/appearance");

        const panel = page.locator('[data-controller="settings--appearance"]');
        await expect(panel).toBeVisible();

        try {
            await page.locator('[data-settings--appearance-target="logoUploadInput"]').setInputFiles({
                name: "raman-joinery.svg",
                mimeType: "image/svg+xml",
                buffer: Buffer.from(JOINERY_LOGO),
            });
            await expect(panel.locator('[data-logo-motif="custom"]')).toHaveAttribute("aria-pressed", "true");
            await expect(page.locator('[data-logo-live-icon="light"]')).toHaveAttribute("src", /\/branding\/logo\/custom\//);

            // The Logo section alone: the icon tiles, "Your own" chosen among them.
            const logo = panel.locator("section:has(> div > h3:text-is('Logo'))");
            await capture(page, "custom-logo", logo, 300);
        } finally {
            await ajaxPost(page, "/settings/appearance/logo/remove", {});
        }
    });

    /**
     * The app in Simplified Chinese: the sidebar and the top of the list, where
     * the interface's own words are. The demo mail itself stays in English.
     * Put back to English afterwards, as compose-safety.spec.ts does.
     */
    test("simplified-chinese", async ({ page }) => {
        const useLocale = async (locale: string): Promise<void> => {
            await page.goto("/settings/region");
            const button = page.locator(`form[action*='locale']:has(input[value='${locale}']) button`).first();

            if (false === (await button.isDisabled())) {
                await button.click();
                await expect(page).toHaveURL(/\/settings\/region/);
            }
        };

        await login(page, TEST_DEMO.email, TEST_DEMO.password);
        await useLocale("zh_CN");

        try {
            await page.goto("/mail/inbox");
            await expect(page.locator("#message-list li").nth(3)).toBeVisible();
            await expect(page.locator("html")).toHaveAttribute("lang", /^zh/);

            await page.waitForLoadState("networkidle");
            await page.waitForTimeout(600);
            await page.screenshot({ path: `${OUT}/simplified-chinese.png`, clip: { x: 0, y: 0, width: 760, height: 430 } });
        } finally {
            await useLocale("en");
        }
    });
});

/**
 * The v0.4.1 highlights, on the demo mailbox.
 *
 * The demo account's host does not exist, so it never syncs and has no folders
 * of its own. The two pictures that are about folders stage some in the
 * database, as the sso-only picture does with its box, and take them away in
 * `finally`, so every other picture still sees the account as it was seeded.
 */
const DEMO_ACCOUNT = `(SELECT a.id FROM account a JOIN \\"user\\" u ON u.id = a.usr_id WHERE a.username = 'demo@plmail.test' AND u.email = '${TEST_DEMO.email}')`;

/** The folders: name, path, special use, watched with IDLE. */
const DEMO_FOLDERS: [string, string, string | null, boolean][] = [
    ["INBOX", "INBOX", "Inbox", true],
    ["Archive", "Archive", "Archive", false],
    ["Drafts", "Drafts", "Drafts", false],
    ["Sent", "Sent", "Sent", false],
    ["Junk", "Junk", "Junk", false],
    ["Trash", "Trash", "Trash", false],
    ["Receipts", "Receipts", null, true],
    ["Travel", "Travel", null, false],
];

function stageFolders(): void {
    const rows = DEMO_FOLDERS.map(([name, path, use, idle]) =>
        `(${DEMO_ACCOUNT}, '${name}', '${path}', '/', ${null === use ? "NULL" : `'\\\\${use}'`}, true, ${idle}, NOW(), NOW())`,
    ).join(", ");

    consoleCommand(`dbal:run-sql "INSERT INTO mailbox (account_id, name, full_path, delimiter, special_use, is_sync_enabled, is_idle_enabled, created_at, updated_at) VALUES ${rows}"`);
    // Two of the demo's labels become folders on the account: what Move to offers.
    consoleCommand(`dbal:run-sql "UPDATE label_binding b SET mailbox_id = m.id FROM label l, mailbox m WHERE b.label_id = l.id AND b.account_id = ${DEMO_ACCOUNT} AND m.account_id = b.account_id AND m.name = l.name AND l.name IN ('Receipts', 'Travel')"`);
}

function clearFolders(): void {
    consoleCommand(`dbal:run-sql "DELETE FROM mailbox WHERE account_id = ${DEMO_ACCOUNT}"`);
}

/** A compose window addressed and written, ready to photograph. */
async function composeTo(page: Page, recipients: string[], subject: string, body: string): Promise<Locator> {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();

    const dock = page.locator("#compose_dock");
    const to = dock.locator("[data-compose--compose-target='toField'] .ts-control input").first();
    await expect(to).toBeVisible();

    for (const recipient of recipients) {
        await to.fill(recipient);
        await to.press("Enter");
    }

    await dock.locator('[data-compose--compose-target="subject"]').fill(subject);
    await dock.locator('[data-compose--compose-toolbar-target="editor"]').fill(body);

    return dock;
}

test.describe("What's new screenshots, v0.4.1", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /** The account form under JMAP with Fastmail chosen: one host, one token, no SMTP. */
    test("jmap-accounts", async ({ page }) => {
        await page.setViewportSize({ width: 1200, height: 1400 });
        await page.goto("/settings/accounts");
        await page.locator("section").filter({ has: page.locator("#settings-account-list") })
            .getByRole("button", { name: "Add account" }).click();

        const modal = page.locator("#modal");
        await expect(modal.locator('input[name="account[imapHost]"]')).toBeVisible();

        await modal.getByRole("radiogroup").getByText("JMAP", { exact: true }).click();
        await expect(modal.getByText("Outgoing — JMAP")).toBeVisible();
        await modal.locator('input[name="account[email]"], input[name="account[emailAddress]"]').first().fill("priya@ramanjoinery.example");
        await modal.locator('input[name="account[username]"]').fill("priya@ramanjoinery.example");
        await modal.locator('input[name="account[imapHost]"]').fill("mail.ramanjoinery.example");

        await capture(page, "jmap-accounts", page.locator("[data-ui--modal-panel]"), 760);
    });

    /** Move to open on a message: the folders of the account, and nothing that is only a tag. */
    test("move-to-folder", async ({ page }) => {
        stageFolders();

        try {
            await page.goto("/mail/inbox");
            await page.locator("#message-list li").first().click();

            const button = page.getByRole("button", { name: "Move to", exact: true }).last();
            await button.click();

            const menu = page.getByRole("menu", { name: "Move to" }).last();
            await expect(menu).toBeVisible();
            await page.waitForTimeout(300);

            const box = await menu.boundingBox();
            expect(box, "move-to-folder: no menu").not.toBeNull();
            await page.screenshot({
                path: `${OUT}/move-to-folder.png`,
                clip: { x: box!.x - 70, y: box!.y - 50, width: box!.width + 150, height: box!.height + 62 },
            });
        } finally {
            clearFolders();
        }
    });

    /** A chip on its way from To to Cc: the ghost under the pointer, the field it would land in outlined. */
    test("drag-recipients", async ({ page }) => {
        const dock = await composeTo(
            page,
            ["priya@ramanjoinery.example", "tomas@brunnengasse.example", "lena@studio.example"],
            "Measurements for the Brunnengasse workshop",
            "The drawings are on their way.",
        );

        await dock.getByRole("button", { name: /^Cc$/ }).click();

        const chip = dock.locator("[data-compose--compose-target='toField'] .ts-control").first().locator(".item").filter({ hasText: "lena@studio.example" });
        const cc = dock.locator("[data-compose--compose-target='ccField'] .ts-control").first();
        const [from, to] = [await chip.boundingBox(), await cc.boundingBox()];
        expect(from && to, "drag-recipients: the chip or Cc is not on screen").toBeTruthy();

        await page.mouse.move(from!.x + 8, from!.y + from!.height / 2);
        await page.mouse.down();
        await page.mouse.move(to!.x + to!.width / 3, to!.y + to!.height / 2, { steps: 10 });
        await expect(dock.locator(".ts-wrapper.ts-drop-target")).toHaveCount(1);

        await capture(page, "drag-recipients", dock.locator(".compose-window"));
        await page.mouse.up();
    });

    /** Send's question, with the word that raised it in the message behind it. */
    test("forgotten-attachment", async ({ page }) => {
        const dock = await composeTo(
            page,
            ["priya@ramanjoinery.example"],
            "Quote for the Brunnengasse workshop",
            "Hello Priya, the quote is attached. Let me know what you think.",
        );

        await dock.getByRole("button", { name: "Send", exact: true }).click();
        await expect(dock.locator('[data-compose--compose-target="sendWarning"]')).toContainText(/mentions an attachment/i);

        await capture(page, "forgotten-attachment", dock.locator(".compose-window"));
    });

    /** The Details panel answering for two filters, one that matches and one that does not. */
    test("test-filters", async ({ page }) => {
        const names = ["Hotel bookings", "Newsletters"];

        const forget = (): void => consoleCommand(`dbal:run-sql "DELETE FROM mail_rule WHERE name IN ('${names.join("', '")}')"`);

        const saveFilter = async (name: string, subject: string): Promise<void> => {
            await page.goto("/settings/filters");
            const list = page.locator("#settings-filter-list");

            await list.getByRole("link", { name: "New filter" }).click();
            const editor = page.locator("#filter-editor");
            await editor.getByLabel("Name").fill(name);
            await editor.locator('[data-rules--rule-builder-target="tree"] input[data-rule-value]').first().fill(subject);
            await editor.getByRole("button", { name: "Add action" }).click();
            await editor.getByRole("button", { name: "Save" }).click();
            await expect(list.getByText(name)).toBeVisible();
        };

        forget();
        await saveFilter(names[0], "Booking");
        await saveFilter(names[1], "Newsletter");

        await page.goto("/mail/inbox");
        await page.locator("#message-list li").filter({ hasText: "Booking confirmed" }).first().click();

        const details = page.locator('[data-controller="mail--message-details"]').first();
        await details.getByRole("button").first().click();
        await details.getByRole("button", { name: "Test my filters on this message" }).click();
        await expect(details.locator('[data-mail--message-details-target="filters"] turbo-frame > div')).toBeVisible();

        await capture(page, "test-filters", details.locator('[data-mail--message-details-target="panel"]'));
        forget();
    });

    /** An account's folder list: the bolts, and New folder above them. */
    test("idle-folders", async ({ page }) => {
        stageFolders();

        try {
            await page.setViewportSize({ width: 1200, height: 900 });
            await page.goto("/settings/accounts");
            await (await accountMenuItem(page.locator("#settings-account-list li"), "Folders")).click();

            const modal = page.locator("#modal-backdrop");
            await expect(modal.getByText("Receipts")).toBeVisible();

            await capture(page, "idle-folders", page.locator("[data-ui--modal-panel]"));
        } finally {
            clearFolders();
        }
    });

    /** Settings → App passwords, from the Play badge down to Pair a device. */
    test("android-app", async ({ page }) => {
        await page.goto("/settings/app-passwords");
        await expect(page.getByTestId("native-apps-play")).toBeVisible();

        const card = page.locator("section", { has: page.getByTestId("native-apps-play") }).first();
        await capture(page, "android-app", card, 420);
    });
});

/** A workshop's mark: a plane over a board, in the demo's joinery colours. */
const JOINERY_LOGO = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">
    <rect width="64" height="64" rx="14" fill="#7d6b4f"/>
    <rect x="10" y="40" width="44" height="8" rx="2" fill="#f4ead8"/>
    <path d="M18 34 L40 20 L48 26 L26 40 Z" fill="#f4ead8"/>
    <circle cx="43" cy="21" r="4" fill="#c9a96e"/>
</svg>`;

test.describe("What's new screenshots, encryption", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    /** A message to oneself, encrypted by itself: the lock on the recipient and Encrypted in the header. */
    test("encryption", async ({ page }) => {
        const email = `e2e-demo-crypto-${Date.now()}@plmail.test`;
        const password = "a-password-for-the-picture";

        seedUser({ email, password, stretched: true });
        consoleCommand(`app:test:seed-demo --email=${email}`);

        await login(page, email, password);
        await page.goto("/settings/encryption");
        await expect(page.getByText("Set up, and unlocked in this browser.")).toBeVisible({ timeout: 20000 });

        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const dock = page.locator("#compose_dock");
        const to = dock.locator("[data-compose--compose-target='toField'] .ts-control input").first();
        await expect(to).toBeVisible();
        await to.fill("you@example.com");
        await to.press("Enter");

        await dock.locator('[data-compose--compose-target="subject"]').fill("Contract for the Brunnengasse workshop");
        await dock.locator('[data-compose--compose-toolbar-target="editor"]').fill(
            "Here is the signed contract, as agreed on Thursday. The bank details are on page 3.",
        );

        await expect(dock.locator("[data-testid=compose-encrypted]")).toBeVisible({ timeout: 15000 });
        await capture(page, "encryption", dock.locator(".compose-window"));
    });
});

test.describe("What's new screenshots, as an administrator", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO_ADMIN.email, password: TEST_DEMO_ADMIN.password, admin: true });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO_ADMIN.email}`);
    });

    test("sso", async ({ page }) => {
        await login(page, TEST_DEMO_ADMIN.email, TEST_DEMO_ADMIN.password);
        await page.goto("/admin?section=sso");

        const panel = page.locator("turbo-frame#admin-sso");
        await expect(panel).toBeVisible();

        // Filled in for the picture and not saved, the way somebody setting
        // up Authentik would see it; the redirect address as a real install
        // shows it rather than this test stack's port.
        await panel.getByLabel("Issuer").fill("https://auth.example.com/application/o/plmail/");
        await panel.getByLabel("Client ID").fill("plmail");
        await panel.getByLabel("Name on the button").fill("Authentik");
        await panel.locator("input[readonly], code").first().evaluate((field) => {
            if (field instanceof HTMLInputElement) {
                field.value = "https://mail.example.com/login/oidc/callback";
            } else {
                field.textContent = "https://mail.example.com/login/oidc/callback";
            }
        });

        await capture(page, "sso", panel, 560);
    });

    /**
     * Single sign-on only (#169): the login page with the provider's button and
     * no password form, which is the feature as everybody else meets it.
     *
     * The provider is saved through Admin → SSO, since the client secret is
     * stored encrypted and SQL cannot write it. The box itself is set in the
     * database: the form only lets an administrator tick it who has signed in
     * through that provider, and this stack has no provider to sign in at.
     * Undone in `finally`, so the stack is left with password sign-in and no
     * provider, as the other pictures and the regression suite expect.
     */
    test("sso-only", async ({ page }) => {
        await login(page, TEST_DEMO_ADMIN.email, TEST_DEMO_ADMIN.password);
        await page.goto("/admin?section=sso");

        const panel = page.locator("turbo-frame#admin-sso");
        await panel.getByLabel("Issuer").fill("https://auth.example.com/application/o/plmail/");
        await panel.getByLabel("Client ID").fill("plmail");
        await panel.getByLabel("Client secret").fill("not-a-real-secret");
        await panel.getByLabel("Name on the button").fill("Authentik");
        await panel.getByRole("button", { name: "Save", exact: true }).click();
        await expect(panel.getByLabel("Issuer")).toHaveValue("https://auth.example.com/application/o/plmail/");

        try {
            consoleCommand(`dbal:run-sql "UPDATE oidc_config SET password_login_disabled = true"`);
            await page.context().clearCookies();
            await page.goto("/login");

            await expect(page.getByLabel("Password")).toHaveCount(0);
            await expect(page.getByText("Authentik")).toBeVisible();

            // With a margin of the page around it: cropped to the box, the
            // logo touches the top edge and the card's bottom border is lost.
            const box = await page.locator("div.max-w-sm").first().boundingBox();
            expect(box, "sso-only: no login card").not.toBeNull();
            await page.screenshot({
                path: `${OUT}/sso-only.png`,
                clip: { x: box!.x - 32, y: box!.y - 32, width: box!.width + 64, height: box!.height + 64 },
            });
        } finally {
            consoleCommand("app:sso:allow-password-login");
            consoleCommand(`dbal:run-sql "DELETE FROM oidc_config"`);
        }
    });
});

/**
 * A photo for the compose window: soft colour bands with some grain, so it
 * looks like a picture in its thumbnail and a smaller copy is really fewer
 * bytes. Drawn in the page, because the browser is what encodes JPEGs here.
 */
async function demoPhoto(page: Page, width: number, height: number): Promise<Buffer> {
    const base64 = await page.evaluate(async ([w, h]) => {
        const canvas = new OffscreenCanvas(w, h);
        const context = canvas.getContext("2d")!;
        const sky = context.createLinearGradient(0, 0, 0, h);
        sky.addColorStop(0, "#9cc3d5");
        sky.addColorStop(0.55, "#e8d9b5");
        sky.addColorStop(0.56, "#5f7f5a");
        sky.addColorStop(1, "#3e5a3c");
        context.fillStyle = sky;
        context.fillRect(0, 0, w, h);

        const pixels = context.getImageData(0, 0, w, h);
        for (let i = 0; i < pixels.data.length; i += 4) {
            const grain = ((i * 7919) % 41) - 20;
            pixels.data[i] += grain;
            pixels.data[i + 1] += grain;
            pixels.data[i + 2] += grain;
        }
        context.putImageData(pixels, 0, 0);

        const blob = await canvas.convertToBlob({ type: "image/jpeg", quality: 0.92 });
        const bytes = new Uint8Array(await blob.arrayBuffer());
        let binary = "";
        for (let i = 0; i < bytes.length; i += 0x8000) {
            binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
        }

        return btoa(binary);
    }, [width, height]);

    return Buffer.from(base64, "base64");
}

test.describe("What's new screenshots, v0.4.2", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /**
     * The inboxes card with two of the reader's own beside the standard one.
     * Made through the card's own form and removed again afterwards, so the
     * other pictures keep the demo's single Inbox.
     */
    test("unified-inboxes", async ({ page }) => {
        const icons: Record<string, string> = { Work: "briefcase", Personal: "house" };
        const names = Object.keys(icons);
        const forget = (): void => consoleCommand(
            `dbal:run-sql "DELETE FROM unified_inbox WHERE name IN ('${names.join("', '")}') AND usr_id = (SELECT id FROM \\"user\\" WHERE email = '${TEST_DEMO.email}')"`,
        );

        forget();

        try {
            for (const name of names) {
                const inboxes = await card(page, "inboxes", "Unified inboxes");
                const field = inboxes.getByPlaceholder("e.g. Work");
                // The icon set is a popover; the radio inside it is what the form sends.
                await inboxes.locator(`#inbox-new-icon-${icons[name]}`).evaluate((el) => { (el as HTMLInputElement).checked = true; });
                await field.fill(name);
                await field.press("Enter");
                await expect(page.getByText(`Created "${name}".`)).toBeVisible();
            }

            await capture(page, "unified-inboxes", await card(page, "inboxes", "Unified inboxes"));
        } finally {
            forget();
        }
    });

    /** A draft with a photo attached and Medium picked: the row, and the message's size before and after. */
    test("image-size", async ({ page }) => {
        const dock = await composeTo(
            page,
            ["priya@ramanjoinery.example"],
            "Photos from the Brunnengasse workshop",
            "Here are the photos of the finished shelves.",
        );

        await dock.locator('input[data-compose--compose-target="fileInput"]').setInputFiles({
            name: "workshop-shelves.jpg",
            mimeType: "image/jpeg",
            buffer: await demoPhoto(page, 4000, 3000),
        });

        const row = dock.locator('[data-compose--compose-target="imageSize"]');
        await expect(row).toBeVisible();
        await row.getByRole("radio", { name: "Medium" }).click();
        await expect(dock.locator('[data-compose--compose-target="imageSize"]').getByRole("radio", { name: "Medium" }))
            .toHaveAttribute("aria-checked", "true", { timeout: 15000 });
        await page.waitForTimeout(800);

        await capture(page, "image-size", dock.locator(".compose-window"));
    });

    /** Notify for, with the standard choice: Primary, and nothing else until the reader ticks it. */
    test("notify-for", async ({ page }) => {
        await capture(page, "notify-for", await card(page, "notifications", "Notifications"), 620);
    });
});

/**
 * One provider switched on by the administrator, through the same Configure
 * dialog a person uses. The row's body is swapped in by a frame that comes
 * back with every row closed (integrations.spec.ts → openRow tells the story),
 * so opening and clicking retry together.
 */
async function enableProvider(page: Page, id: string, baseUrl: string): Promise<void> {
    await page.goto("/admin?section=integrations");
    await expect(page.locator("#admin-integrations")).toBeVisible();

    await expect(async () => {
        const row = page.locator(`#integration-provider-${id}`);
        if (false === (await row.evaluate((el) => (el as HTMLDetailsElement).open))) {
            await row.locator("summary").click();
        }
        await row.getByRole("button", { name: "Configure" }).click({ timeout: 2000 });
    }).toPass({ timeout: 20000 });

    const modal = page.locator("#modal");
    await modal.locator('input[name$="[isEnabled]"]').check();
    const url = modal.locator('input[name$="[baseUrl]"]');
    if (await url.count() > 0) {
        await url.fill(baseUrl);
    }
    await modal.getByRole("button", { name: "Save" }).click();
    await expect(page.locator(`#integration-provider-${id}`).getByText("Enabled")).toBeVisible();
}

/** The connect dialog of one service, opened from Settings → Integrations. */
async function connectDialog(page: Page, service: string): Promise<Locator> {
    await page.goto("/settings/integrations");
    const frame = page.locator("#settings-integrations-frame");
    await frame.getByRole("button", { name: service, exact: true }).click();

    const panel = page.locator("[data-ui--modal-panel]");
    await expect(panel).toBeVisible();

    return panel;
}

test.describe("What's new screenshots, v0.4.2 integrations", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO_ADMIN.email, password: TEST_DEMO_ADMIN.password, admin: true });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO_ADMIN.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO_ADMIN.email, TEST_DEMO_ADMIN.password);
    });

    test("opencloud", async ({ page }) => {
        await enableProvider(page, "openCloud", "https://cloud.ramanjoinery.example");

        const panel = await connectDialog(page, "OpenCloud");
        const url = panel.locator('input[name$="[baseUrl]"]');
        if (await url.count() > 0) {
            await url.fill("https://cloud.ramanjoinery.example");
        }
        await panel.locator('input[name$="[username]"]').fill("priya");
        await panel.locator('input[name$="[username]"]').blur();

        await capture(page, "opencloud", panel, 760);
    });

    /** The connect dialog's new first choice: approve in Nextcloud instead of pasting an app password. */
    test("nextcloud-approval", async ({ page }) => {
        await enableProvider(page, "nextcloud", "https://cloud.ramanjoinery.example");

        const panel = await connectDialog(page, "Nextcloud");
        await expect(panel.getByRole("button", { name: "Connect with browser approval" })).toBeVisible();

        await capture(page, "nextcloud-approval", panel, 760);
    });
});

test.describe("What's new screenshots, v0.4.3", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /**
     * The tree with a word in its filter (#569). "sign" rather than a page's
     * name: it finds cards in two areas, and Password by its keyword
     * "sign-in", which is what a search over the cards adds to a list of pages.
     */
    test("settings-search", async ({ page }) => {
        await page.goto("/settings/labels");

        const tree = page.locator("#settings-tree");
        await page.locator("#settings-filter").fill("sign");
        await expect(tree.locator("li[data-settings--nav-target='hit']:not([hidden])").first()).toBeVisible();

        await capture(page, "settings-search", tree);
    });

    /**
     * The compose window a mailto: link opens (#572), reached the way the
     * browser's handler reaches it: /compose/new?mailto=…, which the server
     * turns into the mailbox with the window in its dock. Not saved: a link's
     * window is no draft until the first autosave.
     */
    test("mailto-links", async ({ page }) => {
        const link = "mailto:priya@ramanjoinery.example?cc=jonas@ramanjoinery.example"
            + "&subject=Shelves%20for%20the%20Brunnengasse%20workshop"
            + "&body=Hello%20Priya%2C%0A%0AI%20saw%20the%20shelves%20on%20your%20website.";

        await page.goto(`/compose/new?mailto=${encodeURIComponent(link)}`);

        const dock = page.locator("#compose_dock");
        await expect(dock.locator('input[name="compose[subject]"]')).toHaveValue("Shelves for the Brunnengasse workshop");
        await expect(dock.locator('[data-compose--compose-target="ccField"]')).toContainText("jonas@ramanjoinery.example");

        await capture(page, "mailto-links", dock.locator(".compose-window"));
    });
});

/**
 * A square picture for a demo contact (#639): a company's mark, or a person's
 * head and shoulders. Drawn rather than shipped, like demoPhoto, so the repo
 * carries no stock portraits; flat shapes are what a logo or an avatar at
 * 32 pixels reads as anyway.
 */
async function demoAvatar(page: Page, kind: "person" | "mark", background: string, foreground: string, shape: "peak" | "bars" = "bars"): Promise<Buffer> {
    const base64 = await page.evaluate(async ([k, bg, fg, text]) => {
        const size = 256;
        const canvas = new OffscreenCanvas(size, size);
        const context = canvas.getContext("2d")!;
        context.fillStyle = bg;
        context.fillRect(0, 0, size, size);
        context.fillStyle = fg;

        if ("person" === k) {
            context.beginPath();
            context.arc(size / 2, size * 0.4, size * 0.2, 0, Math.PI * 2);
            context.fill();
            context.beginPath();
            context.ellipse(size / 2, size * 1.02, size * 0.38, size * 0.4, 0, 0, Math.PI * 2);
            context.fill();
        } else if ("peak" === text) {
            context.beginPath();
            context.moveTo(size * 0.12, size * 0.74);
            context.lineTo(size * 0.42, size * 0.3);
            context.lineTo(size * 0.58, size * 0.52);
            context.lineTo(size * 0.68, size * 0.4);
            context.lineTo(size * 0.88, size * 0.74);
            context.closePath();
            context.fill();
        } else {
            for (const [y, w] of [[0.28, 0.6], [0.45, 0.44], [0.62, 0.28]]) {
                context.fillRect(size * 0.2, size * y, size * w, size * 0.1);
            }
        }

        const blob = await canvas.convertToBlob({ type: "image/png" });
        const bytes = new Uint8Array(await blob.arrayBuffer());
        let binary = "";
        for (let i = 0; i < bytes.length; i += 0x8000) {
            binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
        }

        return btoa(binary);
    }, [kind, background, foreground, shape] as const);

    return Buffer.from(base64, "base64");
}

test.describe("What's new screenshots, v0.4.4", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /**
     * The inbox with pictures beside most senders and an initial beside the
     * rest (#639). From contact photos, the one source that needs no lookup
     * on the internet: BIMI, Gravatar and website icons would make the
     * picture depend on what example domains answer today. The demo's
     * contacts have no photos, so they are given some through the contact
     * page's own upload, and the reseed of the next run takes them off again.
     */
    test("sender-pictures", async ({ page }) => {
        const photos: Array<[string, Buffer]> = [
            ["Priya Raman", await demoAvatar(page, "person", "#c7d7e8", "#3d5a80")],
            ["Mum", await demoAvatar(page, "person", "#f2d4c2", "#9c5a3c")],
            ["Sofia Marchetti", await demoAvatar(page, "person", "#d9e8d0", "#4f7a45")],
            ["Steuerbüro Lang", await demoAvatar(page, "mark", "#1f3b57", "#e9c46a", "bars")],
            ["Hotel Aare", await demoAvatar(page, "mark", "#2a9d8f", "#ffffff", "peak")],
            ["Jonas Weber", await demoAvatar(page, "person", "#e6dcf0", "#6b4f8a")],
            ["Marek Nowak", await demoAvatar(page, "mark", "#8b5e34", "#f4e3c8", "bars")],
        ];

        for (const [name, photo] of photos) {
            await page.goto("/contacts");
            await page.getByRole("link", { name, exact: false }).first().click();
            await expect(page).toHaveURL(/\/contacts\/\d+/);
            const id = page.url().match(/\/contacts\/(\d+)/)![1];

            await page.goto(`/contacts/${id}/edit`);
            const uploaded = page.waitForResponse((r) => r.url().endsWith(`/contacts/${id}/photo`) && "POST" === r.request().method());
            await page.locator("#f-photo").setInputFiles({ name: "photo.png", mimeType: "image/png", buffer: photo });
            expect((await uploaded).status(), `${name}: the photo was refused`).toBeLessThan(400);
        }

        // Tall enough for the whole demo inbox, and only its sender column:
        // at the dialog's 220 pixels the column of circles is the feature,
        // and the subjects beside it would be a grey blur.
        await page.setViewportSize({ width: 1200, height: 1100 });
        await page.goto("/mail/inbox");

        const rows = page.locator('#message-list li[data-controller="mail--message-row"]');
        await expect(page.locator("#message-list img").first()).toBeVisible();
        await expect(page.locator('[data-controller~="ui--toast"]')).toHaveCount(0, { timeout: 8_000 });
        await page.waitForLoadState("networkidle");
        await page.waitForTimeout(400);

        const first = (await rows.first().boundingBox())!;
        const last = (await rows.last().boundingBox())!;
        await page.screenshot({
            path: `${OUT}/sender-pictures.png`,
            clip: { x: first.x, y: first.y, width: 420, height: last.y + last.height - first.y },
        });
    });

    /** Two conversations pinned above the line, through the row's own thumbtack (#654). */
    test("pin-conversations", async ({ page }) => {
        await page.goto("/mail/inbox");

        const rows = page.locator('#message-list li[data-controller="mail--message-row"]');
        await expect(rows.nth(4)).toBeVisible();

        // From further down, so the picture shows them moved up.
        const subjects = [
            (await rows.nth(3).locator("[data-row-subject], .subject").first().textContent() ?? "").trim(),
            (await rows.nth(4).locator("[data-row-subject], .subject").first().textContent() ?? "").trim(),
        ];

        for (const subject of subjects) {
            const row = mailRow(page, subject).first();
            const pinned = page.waitForResponse((r) => r.url().includes("/pin") && "POST" === r.request().method());
            await rowAction(row, /^Pin/);
            expect((await pinned).status()).toBeLessThan(400);
            await expect(mailRow(page, subject).first()).toHaveAttribute("data-pinned", "true");
        }

        await page.mouse.move(0, 0);
        await capture(page, "pin-conversations", page.locator("#message-list"), 366);
    });

    /** The snooze menu with Pick a date and time unfolded (#342), on a row. */
    test("snooze-pick-date", async ({ page }) => {
        await page.goto("/mail/inbox");

        const row = page.locator('#message-list li[data-controller="mail--message-row"]').nth(1);
        await rowAction(row, /snooze/i);

        const menu = page.locator("#row-snooze-menu");
        await menu.getByRole("menuitem", { name: /Pick a date and time/ }).click();
        await expect(menu.locator('[data-mail--snooze-menu-target="custom"]')).toBeVisible();

        await capture(page, "snooze-pick-date", menu);
    });

    /**
     * The week with events in colours of their own beside ones in their
     * calendar's (#616). The demo seed gives most of its events a colour, as a
     * phone sharing the calendar would; scrolled to the morning so every block
     * has its label, as the README's calendar picture is.
     */
    test("event-colours", async ({ page }) => {
        await page.goto("/calendar/week");
        await expect(page.getByRole("button", { name: /Dentist/ }).first()).toBeVisible();

        await page.evaluate(() => {
            const scroller = document.querySelector('[data-calendar--time-grid-target="scroller"]');
            const hours = document.querySelector('[data-calendar--time-grid-target="hours"]');

            if (null !== scroller && null !== hours) {
                scroller.scrollTop = ((hours as HTMLElement).offsetHeight * 7.75) / 24;
            }
        });

        await capture(page, "event-colours", page.locator('[data-controller~="calendar--time-grid"]').first(), 520);
    });
});

/**
 * The sidebar's width as stored for the user (#699), posted the way the
 * handle posts it. Put back to the default after the picture, so the demo
 * user's other pictures keep the sidebar they were taken with.
 */
async function sidebarWidth(page: Page, width: number): Promise<void> {
    const token = await page.locator("[data-ui--sidebar-split-token-value]").first()
        .getAttribute("data-ui--sidebar-split-token-value");
    const response = await page.request.post("/mail/sidebar/state", {
        form: { width: String(width), _token: token ?? "" },
        headers: { "X-Requested-With": "fetch" },
    });
    expect(response.ok()).toBe(true);
}

/** Settings → Labels → Labels in the sidebar: by account, or back to together (#1347). */
async function labelView(page: Page, key: "by_account", on: boolean): Promise<void> {
    await page.goto("/settings/labels");
    const row = page.locator('[data-label-view="listing"]');
    const saved = page.waitForResponse((r) => r.url().includes("/labels") && "POST" === r.request().method());
    await row.getByText("by_account" === key && on ? "By account" : "Together", { exact: true }).click();
    await saved;
}

test.describe("What's new screenshots, v0.4.5", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /**
     * The sidebar halfway through a drag to the right (#699): the handle
     * held, the sidebar wider than its old fixed 224 pixels and the list
     * moved over for it. The top left of the window, where the names are.
     */
    test("sidebar-width", async ({ page }) => {
        await page.goto("/mail/inbox");
        await expect(page.locator("#message-list li").first()).toBeVisible();

        try {
            const grip = (await page.locator("[data-sidebar-handle]").boundingBox())!;
            await page.mouse.move(grip.x + grip.width / 2, grip.y + 160);
            await page.mouse.down();
            await page.mouse.move(grip.x + grip.width / 2 + 96, grip.y + 160, { steps: 8 });
            const saved = page.waitForResponse((r) => r.url().includes("/mail/sidebar/state"));
            await page.mouse.up();
            await saved;

            // The pointer back on the grip, after the drag: the grip lit and
            // the handle's tooltip saying what it does, which is the feature
            // as somebody first meets it. From the top of the window down to
            // the grip.
            const pill = (await page.locator("[data-sidebar-handle] .split-grip").boundingBox())!;
            await page.mouse.move(pill.x + pill.width / 2, pill.y + pill.height / 2);
            await page.waitForTimeout(800);

            const bottom = Math.round(pill.y + pill.height + 24);
            await page.screenshot({ path: `${OUT}/sidebar-width.png`, clip: { x: 0, y: 0, width: 640, height: bottom } });
        } finally {
            await sidebarWidth(page, 224);
        }
    });

    /**
     * The demo account open in the sidebar with its labels under it (#690),
     * switched on through the settings card and off again afterwards. The
     * demo's three labels are made on its account, so all of them move there.
     */
    test("labels-by-account", async ({ page }) => {
        await labelView(page, "by_account", true);

        try {
            await page.goto("/mail/inbox");
            const toggle = page.locator("#sidebar [data-settings--account-expand-target=toggle]").first();
            if ("false" === (await toggle.getAttribute("aria-expanded"))) {
                await toggle.click();
            }
            await expect(page.locator("#sidebar [data-account-label-new]").first()).toBeVisible();

            const account = page.locator("#sidebar [data-account-label-new]").first();
            const top = (await toggle.boundingBox())!;
            const bottom = (await account.boundingBox())!;
            const sidebar = (await page.locator(".sidebar-pane").boundingBox())!;

            await page.mouse.move(700, 400);
            await page.waitForLoadState("networkidle");
            await page.waitForTimeout(400);
            await page.screenshot({
                path: `${OUT}/labels-by-account.png`,
                clip: { x: sidebar.x, y: top.y - 12, width: sidebar.width, height: bottom.y + bottom.height + 12 - (top.y - 12) },
            });
        } finally {
            await labelView(page, "by_account", false);
        }
    });

    /** Compose defaults with the account opened and two Bcc addresses on it (#692). */
    test("always-bcc", async ({ page }) => {
        await page.goto("/settings/compose");

        const account = page.locator("[data-compose-defaults-account]").first();
        if (null === (await account.getAttribute("open"))) {
            await account.locator("summary").first().click();
        }

        const field = account.locator("form[action$='/compose-defaults/bcc'] .ts-wrapper");

        for (const address of ["archive@ramanjoinery.example", "office@ramanjoinery.example"]) {
            if (0 === (await field.locator(".item").filter({ hasText: address }).count())) {
                const saved = page.waitForResponse((r) => r.url().endsWith("/bcc") && "POST" === r.request().method());
                await field.locator("input").fill(address);
                await field.locator("input").press("Enter");
                await saved;
            }
        }
        await field.locator("input").blur();

        const card = page.locator("section", { has: page.locator("[data-compose-defaults-account]") }).first();
        await capture(page, "always-bcc", card, 520);
    });

    /**
     * Admin → Backfills with its newest repair chosen (#726): the list by
     * month, and what the chosen one does. As the administrator demo user.
     */
    test("admin-backfills", async ({ page }) => {
        seedUser({ email: TEST_DEMO_ADMIN.email, password: TEST_DEMO_ADMIN.password, admin: true });
        await page.context().clearCookies();
        await login(page, TEST_DEMO_ADMIN.email, TEST_DEMO_ADMIN.password);
        await page.setViewportSize({ width: 1400, height: 900 });
        await page.goto("/admin?section=backfills");

        const frame = page.locator("turbo-frame#admin-backfills");
        await expect(frame.locator("nav a, nav button").first()).toBeVisible();

        await capture(page, "admin-backfills", frame.locator("section").first(), 560);
    });
});

test.describe("What's new screenshots, v0.4.5 encryption", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    /**
     * The lock's panel in the compose window (#703): On / Off / Auto for the
     * one recipient with a key, one's own address, as the encryption picture
     * is taken. A person of their own, for the keyring.
     */
    test("encrypt-per-recipient", async ({ page }) => {
        const email = `e2e-demo-crypto-${Date.now()}@plmail.test`;
        const password = "a-password-for-the-picture";

        seedUser({ email, password, stretched: true });
        consoleCommand(`app:test:seed-demo --email=${email}`);

        await login(page, email, password);
        await page.goto("/settings/encryption");
        await expect(page.getByText("Set up, and unlocked in this browser.")).toBeVisible({ timeout: 20000 });

        const dock = await composeTo(
            page,
            ["you@example.com"],
            "Invoices for the Brunnengasse workshop",
            "Copies for my other account, so I can read them on the go.",
        );
        await expect(dock.locator("[data-testid=compose-encrypted]")).toBeVisible({ timeout: 15000 });

        await dock.locator('button[aria-label="More options"]').click();
        await dock.locator("[data-testid=compose-encrypt-toggle]").click();
        const panel = dock.locator("[data-testid=compose-encrypt-policy]");
        await expect(panel).toBeVisible();
        await page.waitForLoadState("networkidle");
        await page.waitForTimeout(400);

        // The panel opens over the window's right edge: the picture is the
        // window and the panel together.
        const [w, p] = [(await dock.locator(".compose-window").boundingBox())!, (await panel.boundingBox())!];
        const right = Math.max(w.x + w.width, p.x + p.width) + 8;
        await page.screenshot({
            path: `${OUT}/encrypt-per-recipient.png`,
            clip: { x: w.x, y: w.y, width: right - w.x, height: w.height },
        });
    });
});

/**
 * plMail's stars on GitHub, as [day, stars so far], one pair per day that
 * added any: GitHub's stargazer list with timestamps, read when v0.4.5 was
 * released (24 Nov 2026). Written in here rather than fetched, so retaking
 * the picture gives the same picture and needs no network.
 */
const STARS: Array<[string, number]> = [
    ["2026-07-05", 1], ["2026-07-13", 2], ["2026-08-21", 3], ["2026-10-05", 4], ["2026-10-08", 5],
    ["2026-10-09", 155], ["2026-10-10", 220], ["2026-10-11", 256], ["2026-10-12", 277],
    ["2026-10-13", 286], ["2026-10-14", 301], ["2026-10-15", 306], ["2026-10-16", 327],
    ["2026-10-17", 332], ["2026-10-18", 343], ["2026-10-19", 366], ["2026-10-20", 386],
    ["2026-10-21", 399], ["2026-10-22", 409], ["2026-10-23", 417], ["2026-10-24", 420],
    ["2026-10-25", 424], ["2026-10-26", 431], ["2026-10-27", 434], ["2026-10-28", 443],
    ["2026-10-29", 460], ["2026-10-30", 470], ["2026-10-31", 511], ["2026-11-01", 527],
    ["2026-11-02", 537], ["2026-11-03", 546], ["2026-11-04", 552], ["2026-11-05", 555],
    ["2026-11-06", 556], ["2026-11-07", 559], ["2026-11-08", 561], ["2026-11-09", 564],
    ["2026-11-10", 565], ["2026-11-11", 568], ["2026-11-12", 573], ["2026-11-13", 601],
    ["2026-11-14", 627], ["2026-11-15", 641], ["2026-11-16", 653], ["2026-11-17", 667],
    ["2026-11-18", 676], ["2026-11-19", 681], ["2026-11-20", 682], ["2026-11-21", 684],
    ["2026-11-22", 685], ["2026-11-23", 689], ["2026-11-24", 690],
];

/**
 * The thank-you's picture (v0.4.5): stars over time, drawn as SVG in an
 * empty page. Not of a feature, so not of the app: a chart in the app's
 * colours, as tall as the highlight's box gets beside the three paragraphs.
 * Labels only where they say something at 220 pixels: the day 150 came in
 * at once, and the total.
 */
function starsChart(): string {
    const [W, H, L, R, T, B] = [400, 456, 20, 24, 70, 48];
    const start = Date.UTC(2026, 6, 2);
    const end = Date.UTC(2026, 10, 24);
    const day = 86_400_000;
    const top = 720;
    const x = (t: number): number => L + ((W - L - R) * (t - start)) / (end - start);
    const y = (v: number): number => T + (H - T - B) * (1 - v / top);
    const at = (d: string): number => Date.parse(`${d}T00:00:00Z`);

    const byDay = new Map(STARS.map(([d, v]) => [at(d), v]));
    const points: string[] = [];
    let stars = 0;
    for (let t = start; t <= end; t += day) {
        stars = byDay.get(t) ?? stars;
        points.push(`${x(t).toFixed(1)},${y(stars).toFixed(1)}`);
    }

    const line = `M${points.join(" L")}`;
    const area = `${line} L${x(end).toFixed(1)},${y(0)} L${x(start)},${y(0)} Z`;
    const total = STARS[STARS.length - 1][1];
    const [jumpDay, jump] = [at("2026-10-09"), byDay.get(at("2026-10-09"))!];
    const grid = [0, 200, 400, 600].map((v) => `<line x1="${L}" x2="${W - R}" y1="${y(v)}" y2="${y(v)}" class="g"/>`).join("");
    const months = ["Jul", "Aug", "Sep", "Oct", "Nov"].map((name, i) => {
        const first = 0 === i;
        const left = first ? x(start) + 4 : x(Date.UTC(2026, 6 + i, 1));

        return `<text x="${left}" y="${H - 16}" class="ax" text-anchor="${first ? "start" : "middle"}">${name}</text>`;
    }).join("");

    return `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}">
<style>.g{stroke:#e4ddd2;stroke-width:1.5}.ax{font:500 17px -apple-system,Inter,sans-serif;fill:#8a8072}
.t{font:700 24px -apple-system,Inter,sans-serif;fill:#2b2620}.n{font:600 19px -apple-system,Inter,sans-serif;fill:#5c5347}
.v{font:700 26px -apple-system,Inter,sans-serif;fill:#2b2620}</style>
<rect width="${W}" height="${H}" fill="#f7f3ed"/>
<text x="${L}" y="40" class="t">Stars on GitHub</text>
${grid}${months}
<path d="${area}" fill="#7d6b4f" fill-opacity=".12"/>
<path d="${line}" fill="none" stroke="#7d6b4f" stroke-width="3.5" stroke-linejoin="round"/>
<circle cx="${x(jumpDay)}" cy="${y(jump)}" r="6" fill="#7d6b4f" stroke="#f7f3ed" stroke-width="3"/>
<text x="${x(jumpDay) - 12}" y="${y(jump) - 18}" class="n" text-anchor="end">150 in</text>
<text x="${x(jumpDay) - 12}" y="${y(jump) + 4}" class="n" text-anchor="end">one day</text>
<circle cx="${x(end)}" cy="${y(total)}" r="6" fill="#7d6b4f" stroke="#f7f3ed" stroke-width="3"/>
<text x="${x(end) - 12}" y="${y(total) - 14}" class="v" text-anchor="end">${total}</text>
</svg>`;
}

test.describe("What's new screenshots, thank you", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ deviceScaleFactor: 2 });

    test("thank-you", async ({ page }) => {
        await page.setContent(`<body style="margin:0">${starsChart()}</body>`);
        await page.locator("svg").screenshot({ path: `${OUT}/thank-you.png` });
    });
});

test.describe("What's new screenshots, v0.5.0", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
        // The demo's tasks, made here, from nothing on every run.
        consoleCommand(`dbal:run-sql "DELETE FROM task_list WHERE usr_id = (SELECT id FROM \\"user\\" WHERE email = '${TEST_DEMO.email}')"`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /** No toasts, no hover: what stays on screen once you stop typing. */
    async function quiet(page: Page): Promise<void> {
        await page.mouse.move(600, 2);
        await page.locator("#toast-region").evaluate((region) => region.replaceChildren());
        await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
        await page.waitForTimeout(400);
    }

    /** A few of the demo's tasks, typed into the pane's quick add. */
    async function demoTasks(page: Page): Promise<void> {
        const frame = page.locator("turbo-frame#tasks-pane-frame");
        const add = frame.getByRole("textbox", { name: "Add a task" });
        await expect(add).toBeVisible();

        for (const title of ["Take the big dish back to Mum", "Pay invoice 2026-0912", "Book seats for the 14th", "Send the meter reading"]) {
            if (0 === (await frame.getByText(title).count())) {
                await add.fill(title);
                await add.press("Enter");
                await expect(frame.getByText(title)).toBeVisible();
            }
        }
    }

    /**
     * A workspace of four panes (#755): the list, the open message, and the
     * calendar above the tasks on the right. The whole window, since the
     * arrangement is the feature.
     */
    test("workspaces", async ({ page }) => {
        await useWorkspace(page, row("list", "message", col("calendar", "tasks")));

        try {
            await page.goto("/mail/inbox");
            await demoTasks(page);
            await mailRow(page, "Re: Sunday").click();
            await expect(pane(page, "message").locator(`[id^="thread_message_"]`).last()).toBeVisible();

            await page.waitForLoadState("networkidle");
            await quiet(page);
            await page.screenshot({ path: `${OUT}/workspaces.png` });
        } finally {
            await useWorkspace(page, row("list", "message"));
        }
    });

    /** The tasks pane beside the list (#75): My Day with a few tasks. */
    test("tasks", async ({ page }) => {
        await useWorkspace(page, row("list", "tasks"));

        try {
            await page.goto("/mail/inbox");
            await demoTasks(page);
            await quiet(page);

            await capture(page, "tasks", pane(page, "tasks"), 400);
        } finally {
            await useWorkspace(page, row("list", "message"));
        }
    });

    /**
     * The interface in Japanese (#803): the sidebar and the top of the list.
     * The demo mail stays in English. Put back to English afterwards.
     */
    test("japanese", async ({ page }) => {
        const useLocale = async (locale: string): Promise<void> => {
            await page.goto("/settings/region");
            const button = page.locator(`form[action*='locale']:has(input[value='${locale}']) button`).first();

            if (false === (await button.isDisabled())) {
                await button.click();
                await expect(page).toHaveURL(/\/settings\/region/);
            }
        };

        await useLocale("ja");

        try {
            await page.goto("/mail/inbox");
            await expect(page.locator("#message-list li").nth(3)).toBeVisible();
            await expect(page.locator("html")).toHaveAttribute("lang", /^ja/);

            await page.waitForLoadState("networkidle");
            await page.waitForTimeout(600);
            await page.screenshot({ path: `${OUT}/japanese.png`, clip: { x: 0, y: 0, width: 760, height: 430 } });
        } finally {
            await useLocale("en");
        }
    });

    /**
     * A demo mail translated into German (#713), on the AI's sheet with the
     * switch above it. The model's answer is served by page.route(), as in
     * message-translation.spec.ts; translation is switched on for the run and
     * off again, and the demo user's "Translate into" put back.
     */
    test("translate-message", async ({ page }) => {
        consoleCommand("app:test:ai-translation on");

        // "Translate into" on the demo user, which the switch is drawn from.
        const translateInto = (language: string | null): void => {
            const value = null === language ? "NULL" : `'${language}'`;
            consoleCommand(`dbal:run-sql "UPDATE \\"user\\" SET ai_translate_into = ${value} WHERE email = '${TEST_DEMO.email}'"`);
        };

        try {
            translateInto("de");

            const german = "Sonntag passt. Bring nichts mit, es gibt schon viel zu viel zu essen.\n\n"
                + "Dein Vater hat mal wieder Meinungen zur Hecke.";
            await page.route(/\/mail\/message\/\d+\/translation$/, (route) =>
                route.fulfill({
                    status: 200,
                    contentType: "application/x-ndjson",
                    body: [
                        { type: "state", value: "waiting" },
                        { type: "token", text: german },
                        { type: "done", text: german, from: "en", fromLabel: "English", partial: false, leavesOutQuote: false },
                    ].map((frame) => JSON.stringify(frame) + "\n").join(""),
                }),
            );

            await useWorkspace(page, row("list", "message"));
            await page.goto("/mail/inbox");
            await mailRow(page, "Re: Sunday").click();

            const message = page.locator('[id^="thread_message_"]').last();
            await message.locator('[data-action="click->mail--message-actions#toggle"]').click();
            await message.locator('[data-testid="translate-message"]').click();
            await expect(message.locator('[data-testid="translation-sheet"]')).toBeVisible();
            await expect(message.locator('[data-testid="translation-text"]')).toContainText("Hecke");

            await capture(page, "translate-message", message, 460);
        } finally {
            translateInto(null);
            consoleCommand("app:test:ai-translation off");
        }
    });
});

test.describe("What's new screenshots, v0.5.1", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    test.beforeEach(async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
    });

    /** No toasts, no hover, no focus ring: what stays on screen once you stop. */
    async function quiet(page: Page): Promise<void> {
        await page.mouse.move(600, 2);
        await page.locator("#toast-region").evaluate((region) => region.replaceChildren());
        await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
        await page.waitForTimeout(400);
    }

    /**
     * The demo's designed booking mail in a dark theme (#230): its cream box
     * and table turned for the dark sheet, with Show as sent above it. The
     * theme is put back afterwards, as message-dark-reading.spec.ts does.
     */
    test("dark-reading-pane", async ({ page }) => {
        const appearance = await ajaxPost(page, "/settings/appearance", { theme: "dark", darkReading: "1" });
        expect(appearance.ok()).toBe(true);

        try {
            await useWorkspace(page, row("list", "message"));
            await page.goto("/mail/inbox");
            await mailRow(page, "Your booking at Hotel Aare — what to expect").click();

            const host = page.locator("[data-controller='mail--message-frame']").last();
            const frame = host.locator("[data-mail--message-frame-target='frame']").contentFrame();
            await expect(frame.locator("html")).toHaveAttribute("data-plmail-dark", "on");
            await expect(host.getByTestId("dark-reading-toggle")).toBeVisible();

            await quiet(page);
            await capture(page, "dark-reading-pane", pane(page, "message"), 520);
        } finally {
            await ajaxPost(page, "/settings/appearance/reset").catch(() => {});
        }
    });

    /**
     * The details of an event whose description is a Teams invitation's block
     * (#1037): the Online meeting card with Join, the ID and passcode, and a
     * number to dial. Written into the demo's stand-up through its own editor;
     * the next run's reseed rewrites the week.
     */
    test("online-meeting", async ({ page }) => {
        const teams = [
            "Agenda: the shelves, then the quote for the trim.",
            "",
            "_".repeat(80),
            "Microsoft Teams meeting",
            "Join: https://teams.microsoft.com/meet/3364109574418315?p=KW3lios",
            "Meeting ID: 336 410 957 441 831 5",
            "Passcode: Ms6KC7eo",
            "Dial in by phone",
            "+41 44 580 00 21,,268738779# Switzerland, Zürich",
            "Phone conference ID: 268 738 779#",
            "Find a local number: https://dialin.teams.microsoft.com/",
            "_".repeat(80),
        ].join("\n");

        await page.goto("/calendar/week");
        await page.getByRole("button", { name: /Stand-up/ }).first().click();

        const modal = page.locator("#modal");
        await modal.getByRole("link", { name: "Edit", exact: true }).or(modal.getByRole("button", { name: "Edit", exact: true })).first().click();
        await modal.locator("#event-description").fill(teams);
        const saved = page.waitForResponse((r) => r.url().includes("/calendar/event/save") && "POST" === r.request().method());
        await modal.locator("form button[type='submit']").filter({ hasText: /^\s*Save\s*$/ }).first().click();
        expect((await saved).status()).toBeLessThan(400);

        await page.goto("/calendar/week");
        await page.getByRole("button", { name: /Stand-up/ }).first().click();
        await expect(modal.getByText("Online meeting")).toBeVisible();

        await quiet(page);
        await capture(page, "online-meeting", page.locator("[data-ui--modal-panel]"), 560);
    });

    /**
     * A conversation open over the calendar pane (#997): the list beside it,
     * the mail where the calendar was, and the calendar's bar above it to go
     * back. Put back to list and message afterwards.
     */
    test("conversations-over-a-pane", async ({ page }) => {
        await useWorkspace(page, row("list", "message", "calendar"));

        try {
            await page.goto("/mail/inbox");
            await pane(page, "calendar").locator("[data-pane-menu-button]").first().click();
            const saved = page.waitForResponse((r) => r.url().endsWith("/layout/workspaces") && "POST" === r.request().method());
            await page.locator(".layout-menu[role='menu']").getByRole("menuitemcheckbox", { name: "Open conversations here" }).click();
            await saved;
            await expect(pane(page, "message")).toBeHidden();

            await mailRow(page, "Re: Sunday").click();
            await expect(pane(page, "calendar").locator(":scope > [data-pane-bar]")).toBeVisible();
            await expect(pane(page, "calendar").locator('[id^="thread_message_"]').last()).toBeVisible();

            await page.waitForLoadState("networkidle");
            await quiet(page);
            await page.screenshot({ path: `${OUT}/conversations-over-a-pane.png` });
        } finally {
            await useWorkspace(page, row("list", "message"));
        }
    });

    /**
     * The interface in Korean (#1137): the sidebar and the top of the list, as
     * the Japanese picture is. Put back to English afterwards.
     */
    test("korean", async ({ page }) => {
        const useLocale = async (locale: string): Promise<void> => {
            await page.goto("/settings/region");
            const button = page.locator(`form[action*='locale']:has(input[value='${locale}']) button`).first();

            if (false === (await button.isDisabled())) {
                await button.click();
                await expect(page).toHaveURL(/\/settings\/region/);
            }
        };

        await useLocale("ko");

        try {
            await page.goto("/mail/inbox");
            await expect(page.locator("#message-list li").nth(3)).toBeVisible();
            await expect(page.locator("html")).toHaveAttribute("lang", /^ko/);

            await page.waitForLoadState("networkidle");
            await page.waitForTimeout(600);
            await page.screenshot({ path: `${OUT}/korean.png`, clip: { x: 0, y: 0, width: 760, height: 430 } });
        } finally {
            await useLocale("en");
        }
    });

    /**
     * A locked PDF asking for its password where the pages would be (#1054).
     * Last in the block, and as the worker's own E2E user rather than the demo
     * one: app:test:seed-attachment brings an account of its own, which would
     * stay in the demo's sidebar for every later picture. The dialog is all the
     * picture shows, under a name a real one would have.
     */
    test("pdf-password", async ({ page }) => {
        seed("seed-mail", "seed-attachment");
        consoleCommand(
            `dbal:run-sql "UPDATE message_part SET filename = 'Payslip November 2026.pdf' WHERE filename = 'e2e-locked.pdf'`
            + ` AND message_id IN (SELECT m.id FROM message m JOIN account a ON a.id = m.account_id`
            + ` JOIN \\"user\\" u ON u.id = a.usr_id WHERE u.email = '${TEST_USER.email}')"`,
        );

        await logout(page);
        await login(page, TEST_USER.email, TEST_USER.password);

        await page.goto("/mail/inbox");
        await page.locator("#message-list li").filter({ hasText: "E2E Attachment" }).first().click();
        await page.getByRole("button", { name: /Payslip November 2026\.pdf/ }).click();

        const field = page.getByLabel("Password", { exact: true });
        await expect(field).toBeVisible({ timeout: 20000 });

        await quiet(page);
        await capture(page, "pdf-password", page.locator("[data-ui--modal-panel]"), 520);
    });
});

/**
 * A one-page letter as a PDF, built here because the mailbox's sample ones say
 * they are samples. Offsets are computed, as SamplePdf does it in PHP.
 */
function letterPdf(title: string, lines: string[]): Buffer {
    const escaped = (text: string): string => text.replace(/([\\()])/g, "\\$1");
    const content = `BT /F2 20 Tf 60 770 Td (${escaped(title)}) Tj ET\n`
        + lines.map((line, at) => `BT /F1 12 Tf 60 ${730 - at * 20} Td (${escaped(line)}) Tj ET`).join("\n");
    const objects = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R /F2 6 0 R >> >> /Contents 4 0 R >>",
        `<< /Length ${content.length} >>\nstream\n${content}\nendstream`,
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
    ];

    let body = "%PDF-1.4\n";
    const offsets = objects.map((object, at) => {
        const offset = body.length;
        body += `${at + 1} 0 obj\n${object}\nendobj\n`;

        return offset;
    });
    const start = body.length;
    body += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`
        + offsets.map((offset) => `${String(offset).padStart(10, "0")} 00000 n \n`).join("")
        + `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${start}\n%%EOF\n`;

    return Buffer.from(body, "latin1");
}

test.describe("What's new screenshots, v0.6.0", () => {
    test.skip(undefined === process.env.E2E_SCREENSHOTS, 'Demo mailbox required — run "npm run test:e2e:screenshots".');

    test.use({ storageState: { cookies: [], origins: [] } });

    test.beforeAll(() => {
        seedUser({ email: TEST_DEMO.email, password: TEST_DEMO.password });
        consoleCommand(`app:test:seed-demo --email=${TEST_DEMO.email}`);
    });

    const sql = (query: string): void => consoleCommand(`dbal:run-sql "${query}"`);

    /** No toasts, no hover, no focus ring: what stays on screen once you stop. */
    async function quiet(page: Page): Promise<void> {
        await page.mouse.move(600, 2);
        await page.locator("#toast-region").evaluate((region) => region.replaceChildren());
        await page.evaluate(() => (document.activeElement as HTMLElement | null)?.blur());
        await page.waitForTimeout(400);
    }

    /**
     * The interface in Dutch (#1238): the sidebar and the top of the list, as
     * the Korean picture is. Put back to English afterwards.
     */
    test("dutch", async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);

        const useLocale = async (locale: string): Promise<void> => {
            await page.goto("/settings/region");
            const button = page.locator(`form[action*='locale']:has(input[value='${locale}']) button`).first();

            if (false === (await button.isDisabled())) {
                await button.click();
                await expect(page).toHaveURL(/\/settings\/region/);
            }
        };

        await useLocale("nl");

        try {
            await page.goto("/mail/inbox");
            await expect(page.locator("#message-list li").nth(3)).toBeVisible();
            await expect(page.locator("html")).toHaveAttribute("lang", /^nl/);

            await quiet(page);
            await page.screenshot({ path: `${OUT}/dutch.png`, clip: { x: 0, y: 0, width: 760, height: 430 } });
        } finally {
            await useLocale("en");
        }
    });

    /** The card with every action and its key (#1146), at its first groups. */
    test("keyboard-shortcuts", async ({ page }) => {
        await login(page, TEST_DEMO.email, TEST_DEMO.password);
        await page.goto("/settings/layout?keys=1");

        const keys = page.locator("[data-shortcut-keys]");
        await expect(keys.locator("[data-shortcut-action]").first()).toBeVisible();

        await quiet(page);
        // The list is taller than the window, so its top goes to the top first.
        const group = keys.locator("h3").first();
        await group.evaluate((element) => element.scrollIntoView({ block: "start" }));
        await page.waitForLoadState("networkidle");
        const box = (await keys.boundingBox())!;
        const top = (await group.boundingBox())!.y;
        await page.screenshot({ path: `${OUT}/keyboard-shortcuts.png`, clip: { x: box.x - 14, y: top, width: box.width + 28, height: 380 } });
    });

    /**
     * Reactions under a message (#1151). Three of the demo's single mails are
     * made into reactions to Priya's last turn, which is what a Gmail one is
     * once it is read; the next run's reseed brings the mails back.
     */
    test("gmail-reactions", async ({ page }) => {
        const mine = `m.account_id IN (SELECT a.id FROM account a JOIN \\"user\\" u ON u.id = a.usr_id WHERE u.email = '${TEST_DEMO.email}')`;
        const target = `(SELECT m.id FROM message m WHERE ${mine} AND m.subject = 'Re: Oak for the alcove' AND m.from_name = 'Priya Raman' ORDER BY m.received_at DESC LIMIT 1)`;

        for (const [subject, name, emoji] of [
            ["Photos from the weekend", "Marek", "👍"],
            ["Reading group — October pick", "Ines", "👍"],
            ["Meter reading due", "Tom", "🎉"],
        ]) {
            sql(
                `UPDATE message AS m SET reaction = '${emoji}', from_name = '${name}', from_address = '${name.toLowerCase()}@example.com',`
                + ` thread_id = t.thread_id, in_reply_to = json_build_array(t.message_id)`
                + ` FROM message t WHERE t.id = ${target} AND ${mine} AND m.subject = '${subject}'`,
            );
        }

        await login(page, TEST_DEMO.email, TEST_DEMO.password);

        // The switch's own form: its token is not the one ajaxPost sends.
        const sendReactions = async (on: "0" | "1"): Promise<void> => {
            await page.goto("/settings/reading");
            const token = await page.locator("form[action$='/settings/reactions'] input[name='_token']").getAttribute("value");
            const saved = await page.request.post("/settings/reactions", { form: { _token: token!, sendReactions: on }, maxRedirects: 0 });
            expect(saved.status()).toBeLessThan(400);
        };

        await sendReactions("1");

        try {
            await useWorkspace(page, row("list", "message"));
            await page.goto("/mail/inbox");
            await mailRow(page, "Oak for the alcove").click();

            const message = page.locator('[id^="thread_message_"]', { has: page.locator('[data-reaction-chip="👍"]') });
            if (0 === (await message.count())) {
                // Folded away: only the newest turn is open by itself.
                await page.locator('[id^="thread_message_"]').nth(2).click();
            }
            await expect(message.locator('[data-reaction-chip="🎉"]')).toBeVisible();

            await quiet(page);
            await page.waitForLoadState("networkidle");
            const box = (await message.boundingBox())!;
            await page.screenshot({
                path: `${OUT}/gmail-reactions.png`,
                clip: { x: box.x - 14, y: box.y - 2, width: box.width + 28, height: box.height },
            });
        } finally {
            await sendReactions("0");
        }
    });

    /**
     * A shared mailbox as a member sees it (#597, #980): one conversation given
     * to somebody, and a colleague writing an answer to another. Two people of
     * their own, so the mailbox does not stay in the demo's sidebar.
     */
    test("shared-mailboxes", async ({ page, browser }) => {
        const stamp = Date.now();
        const people = { alex: `alex-${stamp}@plmail.test`, sam: `sam-${stamp}@plmail.test` };

        seedUser({ email: people.alex });
        seedUser({ email: people.sam });
        sql(`UPDATE \\"user\\" SET name_first = 'Alex', name_last = 'Meier' WHERE email = '${people.alex}'`);
        sql(`UPDATE \\"user\\" SET name_first = 'Sam', name_last = 'Novak' WHERE email = '${people.sam}'`);
        consoleCommand(`app:test:seed-shared-mailbox --email=${people.alex} --member=${people.sam}:organize+as`);

        const assign = (subject: string, email: string): void => sql(
            `UPDATE message_thread AS t SET assignee_id = u.id FROM \\"user\\" u, account a JOIN \\"user\\" o ON o.id = a.usr_id`
            + ` WHERE u.email = '${email}' AND o.email = '${people.alex}' AND t.account_id = a.id AND t.subject = '${subject}'`,
        );
        assign("Question about invoice INV-2291", people.sam);
        assign("Partnership enquiry", people.alex);

        await login(page, people.sam, people.sam);
        await page.goto("/mail/inbox");
        const href = (await page.locator('#shared-account-list a[href^="/mail/account/"]').first().getAttribute("href"))!;

        const colleague = await (await browser.newContext()).newPage();
        await login(colleague, people.alex, people.alex);
        await colleague.goto(href);
        const thread = await mailRow(colleague, "Order 4411 never arrived").locator("a[href^='/mail/thread/']").first().getAttribute("href");

        await page.goto(href);
        await colleague.goto(thread!);
        await colleague.locator("[data-reply-zone] a", { hasText: "Reply" }).first().click();

        await expect(mailRow(page, "Order 4411 never arrived").locator("[data-presence]"))
            .toHaveAttribute("data-presence-state", "replying", { timeout: 20000 });

        await quiet(page);
        await page.screenshot({ path: `${OUT}/shared-mailboxes.png`, clip: { x: 237, y: 135, width: 700, height: 285 } });
        await colleague.context().close();
    });

    /**
     * A signature on its line and a date beside it (#1198). As the worker's own
     * E2E user, for the reason pdf-password is.
     */
    test("pdf-signing", async ({ page }) => {
        seed("seed-mail", "seed-attachment");
        sql(
            `UPDATE message_part SET filename = 'Rental agreement.pdf' WHERE filename = 'e2e-document.pdf'`
            + ` AND message_id IN (SELECT m.id FROM message m JOIN account a ON a.id = m.account_id`
            + ` JOIN \\"user\\" u ON u.id = a.usr_id WHERE u.email = '${TEST_USER.email}')`,
        );

        const letter = letterPdf("Rental agreement: storage room 14", [
            "The landlord lets storage room 14 in the basement of Lindenweg 8",
            "to the tenant from 1 January 2027.",
            "",
            "The monthly rent is EUR 45, due on the first working day.",
            "Either side may end the agreement with a month's notice.",
            "",
            "",
            "",
            "______________________                    ______________________________",
            "Date                                                      Signature of the tenant",
        ]);
        await page.route(/\/mail\/attachment\/\d+(\?|$)/, (route) =>
            route.fulfill({ status: 200, contentType: "application/pdf", body: letter }));

        await login(page, TEST_USER.email, TEST_USER.password);
        await page.goto("/mail/inbox");
        await page.locator("#message-list li").filter({ hasText: "E2E Attachment" }).first().click();
        await page.getByRole("button", { name: /Rental agreement\.pdf/ }).click();

        const sheet = page.locator('[data-mail--pdf-viewer-target="stack"] canvas').first();
        await expect(sheet).toBeVisible({ timeout: 20000 });

        const put = async (fx: number, fy: number): Promise<void> => {
            await expect(page.locator('[data-mail--pdf-sign-target="placing"]')).toBeVisible();
            const box = (await sheet.boundingBox())!;
            await page.mouse.move(box.x + box.width * fx, box.y + box.height * fy, { steps: 4 });
            await page.mouse.click(box.x + box.width * fx, box.y + box.height * fy);
        };

        await page.getByRole("button", { name: "Sign", exact: true }).click();
        const pad = page.locator('[data-mail--pdf-sign-target="ink"]');
        await expect(pad).toBeVisible();
        const box = (await pad.boundingBox())!;

        // A name-like line: a tall first letter, then slanted ones that run out.
        const at = (t: number): [number, number] => {
            const tall = t < 4 ? 46 : 15 + 9 * Math.sin(t * 0.9) - t * 0.35;
            const y = tall * Math.sin(t * 1.9);

            return [box.x + 40 + t * 8 + y * 0.45 + 7 * Math.cos(t * 1.9), box.y + box.height * 0.55 - y];
        };
        await page.mouse.move(...at(0));
        await page.mouse.down();
        for (let t = 0.25; t <= 26; t += 0.25) {
            await page.mouse.move(...at(t));
        }
        await page.mouse.up();
        await page.getByRole("button", { name: "Place on page" }).click();
        await put(0.68, 0.303);

        await page.getByRole("button", { name: "Text", exact: true }).click();
        await page.getByRole("button", { name: "Today's date" }).click();
        await page.getByRole("button", { name: "Place on page" }).click();
        await put(0.2, 0.313);
        await expect(page.locator("[data-stamp]:not([data-ghost])")).toHaveCount(2);

        await quiet(page);
        await capture(page, "pdf-signing", page.locator("[data-ui--modal-panel]"), 560);
    });
});

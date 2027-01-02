import { test, expect } from "./support/test";
import { seed } from "./support/config";

/**
 * Runs authenticated as this worker's own user, signed in by the worker
 * fixture in support/test.ts.
 *
 * Recipients use Symfony UX Autocomplete (Tom Select under the hood, auto-
 * initialised from the <select> — no custom Stimulus controller). Chips render
 * as `.ts-control .item`.
 *
 * Seeds the E2E account once; the drafts these specs exercise are created
 * through the UI rather than seeded. `clear-drafts` goes with it: a draft
 * written through the UI is filed on the user's default account, which is not
 * necessarily the one seed-mail wipes, so without it every run leaves another
 * "E2E Draft" behind and the reopen spec's locator turns ambiguous.
 */
const RECIPIENT = "draftee@example.test";
const dock = "#compose_dock";

test.beforeAll(() => {
    seed("seed-mail", "clear-drafts");
});

test.describe("compose window", () => {
    test("opens from the Compose button", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const window = page.locator(dock);
        await expect(window.getByText("New Message")).toBeVisible();
        await expect(window.locator('input[name="compose[subject]"]')).toBeVisible();
        // Target the Stimulus hook, not the generated id: the editor's id is
        // derived from the form field name and moves whenever the form does.
        await expect(
            window.locator('[data-compose--compose-toolbar-target="editor"]'),
        ).toBeVisible();
    });

    test("opens with the caret in To", async ({ page }) => {
        // #688: a new message started in the body, under an empty To. Nobody
        // is addressed yet, so the first thing to type is the recipient.
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        await expect(page.locator(dock).locator("[data-compose--compose-target='toField'] .ts-control input").first()).toBeFocused();
    });

    test("reveals the Cc field on demand", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const cc = page.locator('[data-compose--compose-target="ccField"]');
        await expect(cc).toBeHidden();

        await page.locator(dock).getByRole("button", { name: "Cc", exact: true }).click();
        await expect(cc).toBeVisible();
    });

    test("tabs from the recipients straight to the subject", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const dockEl = page.locator(dock);
        const toInput = dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first();

        await toInput.click();
        // Nothing typed, so Tom Select leaves the keystroke alone — it must
        // land on the subject rather than on the Cc/Bcc buttons next to To.
        await toInput.press("Tab");

        await expect(dockEl.locator('input[name="compose[subject]"]')).toBeFocused();
    });

    test("tabs through a revealed Cc field on the way to the subject", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const dockEl = page.locator(dock);
        await dockEl.getByRole("button", { name: "Cc", exact: true }).click();

        const toInput = dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first();
        await toInput.click();
        await toInput.press("Tab");

        await expect(
            page.locator('[data-compose--compose-target="ccField"]').locator(".ts-control input"),
        ).toBeFocused();
    });

    test("commits the highlighted suggestion on Tab", async ({ page }) => {
        // Suggestions come from Contacts, and the suite seeds none — so make
        // one the way the app does, by saving a draft addressed to it.
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const firstWindow = page.locator(dock);
        await firstWindow.locator("[data-compose--compose-target='toField'] .ts-control input").first().fill(RECIPIENT);
        await firstWindow.locator("[data-compose--compose-target='toField'] .ts-control input").first().press("Enter");
        await firstWindow.locator('[data-compose--compose-toolbar-target="editor"]').fill("Draft body");
        await page.waitForResponse((r) =>
            r.url().includes("/compose/draft") && r.request().method() === "POST"
        );

        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const toControl = page.locator(dock).locator("[data-compose--compose-target='toField'] .ts-control").first();
        const toInput = toControl.locator("input");
        await toInput.fill(RECIPIENT.split("@")[0]);

        // Wait for the suggestion to be the active option, then commit it.
        await expect(page.locator(".ts-dropdown .active")).toContainText(RECIPIENT);
        await toInput.press("Tab");

        await expect(toControl.locator(".item")).toContainText(RECIPIENT);
    });

    test("attaches a file to the draft", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const dockEl = page.locator(dock);

        await dockEl.locator('input[data-compose--compose-target="fileInput"]').setInputFiles({
            name: "e2e-note.txt",
            mimeType: "text/plain",
            buffer: Buffer.from("attached by the e2e suite"),
        });

        // A text file opens the attachment viewer since #1339, so its chip is
        // the viewer's button; only a file the viewer cannot show is a link
        // that downloads it (the 3 MB .bin below).
        const chip = dockEl.getByTestId("compose-attachment-preview").filter({ hasText: "e2e-note.txt" });
        await expect(chip).toBeVisible();
        await expect(chip).toHaveAttribute("data-ui--modal-src-value", /\/preview/);

        // And it can be taken off again.
        await dockEl.getByRole("button", { name: "Remove attachment" }).click();
        await expect(chip).toBeHidden();
    });

    // PHP ships upload_max_filesize=2M / post_max_size=8M, which silently ate
    // anything bigger before frankenphp/conf.d/10-app.ini raised them. That
    // file is baked into the image, so a container older than the bump still
    // refuses this upload — `npm run test:env:up` rebuilds before starting.
    test("attaches a file larger than PHP's stock upload limit", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const dockEl = page.locator(dock);

        await dockEl.locator('input[data-compose--compose-target="fileInput"]').setInputFiles({
            name: "e2e-big.bin",
            mimeType: "application/octet-stream",
            buffer: Buffer.alloc(3 * 1024 * 1024, 7),
        });

        await expect(dockEl.getByRole("link", { name: "e2e-big.bin" })).toBeVisible();
        // On the chip: the strip's folded summary line (hidden here) carries
        // the same size.
        await expect(dockEl.locator("[data-attachments-chips]").getByText("3.0 MB")).toBeVisible();
    });

    // `allow_options_create => true` never reached Tom Select — this version of
    // the bundle renders it as a valueless boolean attribute that Stimulus reads
    // back as false — so ContactAutocompleteField now passes `create` through
    // tom_select_options directly. Guards that path.
    test("adds a typed recipient as a chip", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        // First .ts-control is To (Cc/Bcc are hidden until revealed).
        const toControl = page.locator(dock).locator("[data-compose--compose-target='toField'] .ts-control").first();
        await toControl.locator("input").fill("someone@example.test");
        await toControl.locator("input").press("Enter");

        await expect(toControl.locator(".item")).toContainText("someone@example.test");
    });

    test("restores the recipient when a draft is reopened", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const dockEl = page.locator(dock);
        const toControl = dockEl.locator("[data-compose--compose-target='toField'] .ts-control").first();
        await toControl.locator("input").fill(RECIPIENT);
        await toControl.locator("input").press("Enter");
        await expect(toControl.locator(".item")).toContainText(RECIPIENT);

        await dockEl.locator('input[name="compose[subject]"]').fill("E2E Draft");

        // The autosave only mints a draft once the body clears min-chars, so a
        // subject on its own would never produce the POST awaited below.
        await dockEl.locator('[data-compose--compose-toolbar-target="editor"]').fill("Draft body");

        await page.waitForResponse((r) =>
            r.url().includes("/compose/draft") && r.request().method() === "POST"
        );

        await page.goto("/mail/drafts");
        await page.getByRole("link", { name: "E2E Draft" }).click();

        await expect(page.locator(dock)).toContainText(RECIPIENT);
    });
});

/**
 * Typed and then walked away from.
 *
 * The reported loss: "TEST-RELOAD halbfertig" typed into the SUBJECT only, six
 * seconds' wait, reload — and the composer did not reopen, nothing warned, and
 * the text was not in Drafts. The autosave threshold counted the BODY only, so
 * a subject on its own was never worth saving however long it got, and the
 * status line sat there saying "5 more characters to save" while the user typed
 * twenty-two of them.
 *
 * The threshold still exists and still does its job — a composer that was
 * merely opened has an empty subject and is still not saved. What changed is
 * that it counts everything the user wrote.
 */
test.describe("work in progress is not lost", () => {
    test("a subject typed on its own is autosaved, and survives a reload", async ({ page }) => {
        const subject = "TEST-RELOAD halbfertig";

        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const dockEl = page.locator(dock);
        await expect(dockEl.locator("[data-compose--compose-target='toField'] .ts-control").first()).toBeVisible();

        await dockEl.locator('[data-compose--compose-target="subject"]').fill(subject);

        // The save the old threshold never made.
        await page.waitForResponse(
            (r) => r.url().includes("/compose/draft") && "POST" === r.request().method(),
            { timeout: 15_000 },
        );

        // The countdown must not still be claiming the draft is unsaved.
        await expect(
            dockEl.locator('[data-compose--compose-target="saveStatus"]'),
        ).not.toContainText(/to save/);

        await page.goto("/mail/drafts");

        await expect(
            page
                .locator('#message-list li[data-controller="mail--message-row"]')
                .filter({ hasText: subject })
                .first(),
        ).toBeVisible();
    });

    /**
     * And below the threshold — where there is genuinely nothing on the server
     * yet — leaving is interrupted rather than silent.
     *
     * `beforeunload` is deliberately the NATIVE dialog here, which is the
     * opposite of the choice made for the send confirmations: it is the only
     * hook a page gets before a reload, and no engine will show anything of
     * ours in its place.
     */
    test("leaving with writing too short to have saved is not silent", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const dockEl = page.locator(dock);
        await expect(dockEl.locator("[data-compose--compose-target='toField'] .ts-control").first()).toBeVisible();

        // Under the threshold on purpose: this is the residual case the
        // threshold cannot cover.
        await dockEl.locator('[data-compose--compose-target="subject"]').fill("ab");

        const asked = await page.evaluate(() => {
            const event = new Event("beforeunload", { cancelable: true });

            window.dispatchEvent(event);

            return event.defaultPrevented;
        });

        expect(asked, "the page objects to being left").toBe(true);
    });
});

/**
 * When the compose window cannot be opened, say so.
 *
 * Reported alongside a real backend interruption: `GET /compose/new` answered
 * 503 and the UI did nothing at all. Turbo's own handling of a response it
 * cannot use is to write `<strong class="turbo-frame-error">Content missing</strong>`
 * into the frame and log to the console — four words of untranslated English,
 * in the bottom corner where the window should have been. From the far side of
 * the screen where the button is, the click simply vanished.
 *
 * This is worth fixing independently of whatever caused the 503: a compose that
 * fails has to be a compose that reports.
 */
test.describe("a compose window that will not open", () => {
    test("says so instead of swallowing the click", async ({ page }) => {
        await page.goto("/mail/inbox");

        await page.route("**/compose/new*", (route) =>
            route.fulfill({ status: 503, contentType: "text/html", body: "<h1>503</h1>" }),
        );

        await page.getByRole("link", { name: "Compose" }).first().click();

        const alert = page.locator(`${dock} [role="alert"]`);

        await expect(alert).toBeVisible();
        await expect(alert).toContainText(/could not be opened/i);

        // Turbo's default must not be what the user is left looking at.
        await expect(page.locator(".turbo-frame-error")).toHaveCount(0);
    });

    /** An expired session is a different sentence, because it has a different fix. */
    test("names an expired session when that is what happened", async ({ page }) => {
        await page.goto("/mail/inbox");

        await page.route("**/compose/new*", (route) =>
            route.fulfill({ status: 401, contentType: "text/html", body: "<h1>401</h1>" }),
        );

        await page.getByRole("link", { name: "Compose" }).first().click();

        await expect(page.locator(`${dock} [role="alert"]`)).toContainText(/session has expired/i);
    });
});

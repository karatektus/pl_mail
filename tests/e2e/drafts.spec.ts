import { test, expect, type Page, type Response } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";
import { deleteDraft } from "./support/compose";

/**
 * The Drafts list and the compose window that opens out of it.
 *
 * Every draft here is written through the UI — a draft only reaches the list
 * once the autosave has saved it, so each spec types a body past the compose
 * window's min-chars threshold and waits for the POST.
 */
const dock = "#compose_dock";

/** Writes a draft in the floating dock and waits for it to be saved. */
async function composeDraft(page: Page, subject: string): Promise<void> {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).click();

    const dockEl = page.locator(dock);
    await dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first().fill("draftee@example.test");
    await dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first().press("Enter");
    await dockEl.locator('input[name="compose[subject]"]').fill(subject);
    await dockEl.locator('[data-compose--compose-toolbar-target="editor"]').fill("Draft body");

    await page.waitForResponse((r: Response) =>
        r.url().includes("/compose/draft") && r.request().method() === "POST"
    );
}

const INLINE = "#compose_inline";

/** Opens Reply or Forward on the seeded read mail, inline in its conversation. */
async function openInline(page: Page, action: "Reply" | "Forward"): Promise<void> {
    await page.goto("/mail/inbox");
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: action, exact: true }).first().click();
    await expect(page.locator(`${INLINE} .compose-window`)).toBeVisible();
}

/**
 * Records every draft save the page makes. "Nothing was saved" needs a
 * witness that outlives the click — waitForResponse would only see a save
 * inside its own timeout.
 */
function watchDraftSaves(page: Page): string[] {
    const saves: string[] = [];

    page.on("request", (request) => {
        if (request.method() === "POST" && request.url().includes("/compose/draft")) {
            saves.push(request.url());
        }
    });

    return saves;
}

// The seeded inbox is read-only here — only the drafts these tests write need
// resetting — so seed-mail runs once and clear-drafts runs per test.
test.beforeAll(() => {
    seed("seed-mail");
});

test.beforeEach(() => {
    // Every test writes a draft through the UI, and those land on the user's
    // default account rather than the one seed-mail owns and wipes. Left in
    // place they accumulate across runs and the subject filters below match
    // several rows at once.
    seed("clear-drafts");
});

test.describe("drafts list", () => {
    test("lists a draft as soon as it is saved", async ({ page }) => {
        await composeDraft(page, "Listed Draft");

        await page.goto("/mail/drafts");

        await expect(
            page.locator("#message-list li").filter({ hasText: "Listed Draft" }),
        ).toBeVisible();
    });

    test("opens a draft row in the compose dock and discards it live", async ({ page }) => {
        await composeDraft(page, "Discarded Draft");

        await page.goto("/mail/drafts");
        const row = page.locator("#message-list li").filter({ hasText: "Discarded Draft" });
        await row.click();

        const dockEl = page.locator(dock);
        await expect(dockEl.locator('input[name="compose[subject]"]')).toHaveValue(
            "Discarded Draft",
        );

        await deleteDraft(dockEl);

        // Live: no reload between the discard and the row going.
        await expect(row).toHaveCount(0);

        await page.reload();
        await expect(row).toHaveCount(0);
    });

    /**
     * A draft answering a conversation. The row stands for the whole thread,
     * so it opens the draft rather than the thread only because this is the
     * Drafts list, and discarding takes the row out of this view while leaving
     * the conversation itself alone.
     */
    test("opens a reply draft from its conversation row and discards it live", async ({ page }) => {
        await page.goto("/mail/inbox");
        await mailRow(page, INBOX_SUBJECTS.read).click();

        await page.getByRole("link", { name: "Reply", exact: true }).first().click();
        await page
            .locator('#compose_inline [data-compose--compose-toolbar-target="editor"]')
            .fill("Reply draft body");
        await page.waitForResponse((r: Response) =>
            r.url().includes("/compose/draft") && r.request().method() === "POST"
        );

        await page.goto("/mail/drafts");
        const row = page.locator("#message-list li").filter({ hasText: INBOX_SUBJECTS.read });
        await row.click();

        const dockEl = page.locator(dock);
        await expect(dockEl.locator('[data-compose--compose-toolbar-target="editor"]')).toContainText(
            "Reply draft body",
        );

        await deleteDraft(dockEl);
        await expect(row).toHaveCount(0);

        // The conversation is untouched — only its draft is gone.
        await page.goto("/mail/inbox");
        await expect(mailRow(page, INBOX_SUBJECTS.read)).toBeVisible();
    });

    /**
     * Regression guard (#1216): Reply, then the X, left a "Re: …" draft with
     * nothing written in it. The close gate in saveDraft() refuses a window
     * with nothing written, and "written" counted the subject — which a reply
     * opens with already filled in. It counts now only once it differs from
     * the subject the window opened with.
     */
    for (const action of ["Reply", "Forward"] as const) {
        test(`closing an untouched ${action.toLowerCase()} leaves no draft`, async ({ page }) => {
            const drafts = watchDraftSaves(page);

            await openInline(page, action);
            await page.locator(INLINE).getByRole("button", { name: "Save draft and close" }).click();
            await expect(page.locator(`${INLINE} .compose-window`)).toHaveCount(0);
            await page.waitForLoadState("networkidle");

            expect(drafts).toEqual([]);

            await page.goto("/mail/drafts");
            await expect(
                page.locator("#message-list li").filter({ hasText: INBOX_SUBJECTS.read }),
            ).toHaveCount(0);
        });
    }

    /**
     * Regression guard: popping a reply out into the dock saves it first, so
     * the dock can load it by id. Once the "Re: …" subject stopped counting
     * as writing (#1216), an untouched reply saved nothing there, and the
     * dock never opened.
     */
    test("an untouched reply opens in the compose window", async ({ page }) => {
        await openInline(page, "Reply");
        await page.locator(INLINE).getByRole("button", { name: "Open in compose window" }).click();

        await expect(page.locator(`${dock} [data-compose--compose-target="subject"]`)).toHaveValue(
            `Re: ${INBOX_SUBJECTS.read}`,
        );
    });

    /**
     * The changed subject is the draft's, not the conversation's: a reply
     * draft no longer renames the conversation it answers (#1223), so Drafts
     * lists it under the conversation's own subject. This test looked for the
     * draft's subject there, and only passed while that renaming bug stood.
     */
    test("a reply whose subject was changed is kept as a draft on close", async ({ page }) => {
        await openInline(page, "Reply");

        const inline = page.locator(INLINE);
        await inline.getByRole("button", { name: "Show From, Cc, Bcc and subject" }).click();
        await inline.locator('[data-compose--compose-target="subject"]').fill("Changed reply subject");

        const saved = page.waitForResponse((r: Response) =>
            r.url().includes("/compose/draft") && r.request().method() === "POST" && r.ok()
        );
        await inline.getByRole("button", { name: "Save draft and close" }).click();
        expect((await saved).request().postData() ?? "").toContain("Changed reply subject");

        await page.goto("/mail/drafts");
        await expect(
            page.locator("#message-list li").filter({ hasText: INBOX_SUBJECTS.read }),
        ).toBeVisible();
        await expect(
            page.locator("#message-list li").filter({ hasText: "Changed reply subject" }),
        ).toHaveCount(0);
    });

    /**
     * Regression guard (#1221): a save that started while the window's first
     * one was still out went to the "create" route as well, because the id
     * only arrives with the first answer, and Drafts got two identical rows.
     * The first save is held here until the X has been pressed, which is the
     * moment that used to race.
     */
    test("closing while the first save is out still leaves one draft", async ({ page }) => {
        let release!: () => void;
        const held = new Promise<void>((resolve) => { release = resolve; });
        await page.route(/\/compose\/draft$/, async (route) => {
            await held;
            await route.continue();
        }, { times: 1 });

        const paths: string[] = [];
        page.on("request", (request) => {
            if (request.method() === "POST" && request.url().includes("/compose/draft")) {
                paths.push(new URL(request.url()).pathname);
            }
        });

        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const dockEl = page.locator(dock);
        const firstSave = page.waitForRequest((r) =>
            r.url().includes("/compose/draft") && r.method() === "POST"
        );
        await dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first().fill("draftee@example.test");
        await dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first().press("Enter");
        await dockEl.locator('input[name="compose[subject]"]').fill("Raced Draft");
        await dockEl.locator('[data-compose--compose-toolbar-target="editor"]').fill("Draft body");
        await firstSave;

        await dockEl.getByRole("button", { name: "Save draft and close" }).click();
        await expect(dockEl.locator(".compose-window")).toHaveCount(0);
        release();

        await expect.poll(() => paths.length).toBe(2);
        expect(paths[0]).toBe("/compose/draft");
        expect(paths[1]).toMatch(/^\/compose\/draft\/\d+$/);

        await page.goto("/mail/drafts");
        await expect(
            page.locator("#message-list li").filter({ hasText: "Raced Draft" }),
        ).toHaveCount(1);
    });

    /**
     * The list preview must show what the message SAYS.
     *
     * `bodyText` is already plain text — plainTextBody() strips the markup and
     * then decodes the entities — so the `|striptags` the row template ran over
     * it a second time was not removing markup, it was removing the user's
     * writing. A body typed literally as `<b>bold</b>` was previewed as "bold",
     * and an `<img …>` typed as text was deleted from the preview entirely, so
     * the list misreported the message. Twig's autoescaping is what makes
     * dropping the filter safe: escaped, the brackets are shown; stripped, they
     * were obeyed.
     */
    test("the list preview shows literal angle brackets rather than eating them", async ({
        page,
    }) => {
        const body = 'literal <b>bold</b> & "quotes" <img src=x> ümlauts äöüß 日本語';

        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).click();

        const dockEl = page.locator(dock);
        await dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first().fill("preview@example.test");
        await dockEl.locator("[data-compose--compose-target='toField'] .ts-control input").first().press("Enter");
        await dockEl.locator('input[name="compose[subject]"]').fill("Preview markup");

        // insertText, not fill(): the body is a contenteditable, and typing is
        // what makes the browser escape the brackets into text the way a real
        // user's keystrokes do.
        await dockEl.locator('[data-compose--compose-toolbar-target="editor"]').click();
        await page.keyboard.insertText(body);

        await page.waitForResponse((r: Response) =>
            r.url().includes("/compose/draft") && r.request().method() === "POST"
        );

        await page.goto("/mail/drafts");

        const row = page.locator('li[id^="thread_"]').filter({ hasText: "Preview markup" }).first();

        await expect(row).toContainText("<b>bold</b>");
        await expect(row).toContainText("<img src=x>");
        await expect(row).toContainText("ümlauts äöüß 日本語");
    });
});

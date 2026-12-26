import { test, expect } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * Send, answered optimistically — the default.
 *
 * The composer used to stay open for the whole cancel window and become its own
 * cancel: nothing moved, and the way back was exactly where the way forward
 * had been. It is a defensible shape and it has one problem, which is the one
 * that got reported — eight seconds of a window that will not close is a long
 * time when you have finished writing and want to get on. "Das warten beim
 * Absenden ist pain."
 *
 * So the default is now the other trade: the composer closes at once, the mail
 * is already where it will live, and the cancel moves to a toast that counts
 * down beside it. The held shape is still there, one setting away, and
 * compose-send-cancel.spec.ts pins it — see
 * User::SETTING_COMPOSE_SEND_FEEDBACK.
 *
 * These are the claims that make it worth the trade:
 *   • the composer is gone immediately, in the dock and inline alike;
 *   • the mail is visible as sent, not as a draft, and not missing;
 *   • the undo is on screen, counting, and it works;
 *   • the toast's life IS the cancel window — an undo that outlives the window
 *     is one that silently fails, and one that dies early takes away a cancel
 *     that still worked.
 */
const DOCK = "#compose_dock";
const INLINE = "#compose_inline";
const TOAST = "#toast-region";

test.beforeEach(() => {
    seed("seed-mail", "clear-drafts");
});

test.describe("send closes the composer and puts the undo in a toast", () => {
    test("a dock send closes the window at once and offers the undo", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const window_ = page.locator(`${DOCK} .compose-window`);
        await expect(window_).toBeVisible();

        await window_.locator("[data-compose--compose-target='toField']").locator('input[type="text"], input[type="email"]').first()
            .fill("optimistic@example.test");
        await window_.locator('input[name*="[subject]"]').first().fill("E2E Optimistic");
        await window_.locator('[data-compose--compose-toolbar-target="editor"]').first()
            .fill("Body");

        await window_.getByRole("button", { name: /^Send/ }).first().click();

        // The whole point: no waiting for the cancel window.
        await expect(window_, "the composer is still open after Send").toHaveCount(0, { timeout: 5_000 });

        const toast = page.locator(TOAST);
        await expect(toast).toContainText("Sending");
        await expect(toast.getByRole("button", { name: "Undo" })).toBeVisible();

        // ONE toast, and it is the countdown.
        //
        // The optimistic response includes the settle template with
        // `notify: false`, precisely so that "Message sent." is not said while
        // the send can still be called off. That suppression silently did
        // nothing for as long as it existed: the template read the flag with
        // `|default(true)`, and Twig's default filter fires on false as well as
        // on absent. So every send put "Message sent." on screen beside its own
        // countdown reading "Sending… 8" — the app contradicting itself, twice
        // over, in two toasts an inch apart.
        //
        // Asserted as a count rather than as "does not contain Message sent",
        // because the failure to catch is a SECOND toast of any wording.
        // Counted ONCE, not with expect().toHaveCount(), and that is the
        // difference between this catching the bug and not. toHaveCount retries
        // until it matches, and the stray toast auto-hides a few seconds in —
        // so the retrying form sat there watching two toasts, waited for one to
        // expire, and passed. It reported success against the unfixed code.
        //
        // Safe as a single sample because both toasts arrive in one Turbo
        // stream response, and the assertion above has already waited for the
        // second of the two.
        expect(await page.locator(`${TOAST} > *`).count(), "a second toast was raised alongside the countdown").toBe(1);
    });

    /**
     * Other toasts wait while the pointer is on them. This one must not: the
     * send leaves the queue all the same, and an Undo still standing after
     * that is one that silently fails.
     */
    test("hovering the sending toast does not keep its undo", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const window_ = page.locator(`${DOCK} .compose-window`);
        await expect(window_).toBeVisible();

        await window_.locator("[data-compose--compose-target='toField']").locator('input[type="text"], input[type="email"]').first()
            .fill("optimistic@example.test");
        await window_.locator('input[name*="[subject]"]').first().fill("E2E Hovered Undo");
        await window_.locator('[data-compose--compose-toolbar-target="editor"]').first()
            .fill("Body");

        await window_.getByRole("button", { name: /^Send/ }).first().click();

        const undo = page.locator(TOAST).getByRole("button", { name: "Undo" });
        await expect(undo).toBeVisible();
        await page.locator(`${TOAST} [data-toast-message]`).hover();
        await page.mouse.move(120, page.viewportSize()!.height - 40, { steps: 5 });

        // Eight seconds of cancel window, and a margin for a slow runner that
        // is still shorter than the ten seconds after which the mail is gone.
        await expect(undo).toHaveCount(0, { timeout: 9_500 });
    });

    /**
     * And the undo actually undoes.
     *
     * A cancel that only dismissed the toast would look identical for the first
     * second and lose the mail — the draft has to come back, which is the
     * answer the user is owed rather than a message saying it was cancelled.
     */
    test("the undo brings the composer back with the message in it", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const window_ = page.locator(`${DOCK} .compose-window`);
        await expect(window_).toBeVisible();

        await window_.locator("[data-compose--compose-target='toField']").locator('input[type="text"], input[type="email"]').first()
            .fill("optimistic@example.test");
        await window_.locator('input[name*="[subject]"]').first().fill("E2E Undo Me");
        await window_.locator('[data-compose--compose-toolbar-target="editor"]').first()
            .fill("Body");

        await window_.getByRole("button", { name: /^Send/ }).first().click();
        await expect(window_).toHaveCount(0, { timeout: 5_000 });

        await page.locator(TOAST).getByRole("button", { name: "Undo" }).click();

        const reopened = page.locator(`${DOCK} .compose-window`);
        await expect(reopened).toBeVisible({ timeout: 10_000 });
        await expect(reopened.locator('input[name*="[subject]"]').first())
            .toHaveValue("E2E Undo Me");
    });

    /**
     * An inline reply behaves the same way, which is the half that used to
     * differ.
     *
     * Before the held shape there were two answers to one act — a toast for the
     * dock, a countdown bar in the thread — and the whole reason the shapes
     * were unified was that having two was worse than either. One setting, both
     * surfaces.
     */
    test("an inline reply closes too, and the sent mail is in the conversation", async ({ page }) => {
        await page.goto("/mail/inbox");

        // Wait for the row to be on screen before clicking it, as every other
        // spec does. The list animates in — rows carry an entrance with a
        // stagger delay and `animation-fill-mode: backwards`, so a row is
        // deliberately at opacity 0 until its turn comes. Clicking without
        // waiting is a race with that, and it is the race this spec kept
        // losing in a full run while passing alone.
        await expect(mailRow(page, INBOX_SUBJECTS.read)).toBeVisible();
        await mailRow(page, INBOX_SUBJECTS.read).click();

        await page.getByRole("link", { name: "Reply", exact: true }).first().click();

        const window_ = page.locator(`${INLINE} .compose-window`);
        await expect(window_).toBeVisible();

        await window_.locator('[data-compose--compose-toolbar-target="editor"]').first()
            .fill("Inline optimistic body");

        await window_.getByRole("button", { name: /^Send/ }).first().click();

        await expect(window_, "the inline composer stayed open").toHaveCount(0, { timeout: 5_000 });
        await expect(page.locator(TOAST).getByRole("button", { name: "Undo" })).toBeVisible();

        // The reply is in the conversation as a sent message rather than
        // waiting somewhere for the cancel window to expire. Its body is the
        // honest thing to look for: a draft row would be hidden while the
        // editor was open, so finding this text at all means the sent copy has
        // been appended.
        // Present rather than visible: the appended message renders collapsed,
        // so its body lives in the row's snippet, which is `hidden` until the
        // row is opened. Asserting visibility here would be asserting that the
        // conversation expands the newest message — a different claim, and one
        // this test has no opinion about.
        await expect(page.locator('[id^="thread_message_"]').filter({ hasText: "Inline optimistic body" }))
            .toHaveCount(1, { timeout: 10_000 });
    });

    /**
     * Until the server answers, the pill is busy and nothing else (#302).
     *
     * It used to read "Sending… click to cancel" here as well, and a second
     * press — a double click, or somebody who thought the first did nothing —
     * called off the mail they had just sent. The toast's Undo is the cancel
     * in this mode, so the answer is held back to keep the pill on screen long
     * enough to press it.
     */
    test("the pill is busy, not a cancel, while the send is on its way", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const window_ = page.locator(`${DOCK} .compose-window`);
        await expect(window_).toBeVisible();

        await window_.locator("[data-compose--compose-target='toField']").locator('input[type="text"], input[type="email"]').first()
            .fill("optimistic@example.test");
        await window_.locator('input[name*="[subject]"]').first().fill("E2E Busy Pill");
        await window_.locator('[data-compose--compose-toolbar-target="editor"]').first()
            .fill("Body");

        let release: () => void = () => {};
        const held = new Promise<void>((resolve) => { release = resolve; });
        await page.route(/\/compose\/send/, async (route) => {
            await held;
            await route.continue();
        });

        const undos: string[] = [];
        page.on("request", (request) => {
            if (/\/compose\/undo\//.test(request.url())) {
                undos.push(request.url());
            }
        });

        const send = window_.locator('[data-compose--compose-target="sendBtn"]:visible').first();
        await send.click();

        await expect(send).toContainText("Sending");
        await expect(send.locator('[data-compose--compose-target="sendCancelHint"]')).toBeHidden();
        await expect(send).toBeDisabled();

        await send.click({ force: true });

        release();
        await expect(window_).toHaveCount(0, { timeout: 5_000 });
        await expect(page.locator(TOAST).getByRole("button", { name: "Undo" })).toBeVisible();
        expect(undos, "the second press called the send off").toEqual([]);
    });

    /**
     * A draft sent from the Drafts list leaves that list (#310), as a discarded
     * one always did. It stayed until the next reload.
     */
    test("a draft sent from the Drafts list leaves the list", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.getByRole("link", { name: "Compose" }).first().click();

        const window_ = page.locator(`${DOCK} .compose-window`);
        await expect(window_).toBeVisible();

        const saved = page.waitForResponse(
            (r) => /\/compose\/draft/.test(r.url()) && r.request().method() === "POST",
        );
        // Committed as a chip, so the saved draft has its recipient.
        const to = window_.locator("[data-compose--compose-target='toField']").locator('input[type="text"], input[type="email"]').first();
        await to.fill("optimistic@example.test");
        await to.press("Enter");
        await window_.locator('input[name*="[subject]"]').first().fill("E2E Sent From Drafts");
        await window_.locator('[data-compose--compose-toolbar-target="editor"]').first()
            .fill("A draft long enough to be saved");
        await saved;
        await page.locator(DOCK).getByRole("button", { name: "Save draft and close" }).click();
        await expect(window_).toHaveCount(0);

        await page.getByRole("link", { name: /^Drafts/ }).first().click();
        await expect(page).toHaveURL(/\/mail\/drafts/);

        const row = page
            .locator('#message-list li[data-controller="mail--message-row"]')
            .filter({ hasText: "E2E Sent From Drafts" });
        await expect(row).toHaveCount(1);

        await row.first().click();
        const reopened = page.locator(`${DOCK} .compose-window`);
        await expect(reopened.locator('[data-compose--compose-target="subject"]')).toHaveValue("E2E Sent From Drafts");

        await reopened.getByRole("button", { name: /^Send/ }).first().click();
        await expect(reopened).toHaveCount(0, { timeout: 5_000 });

        await expect(row, "the sent draft is still in the Drafts list").toHaveCount(0);
    });
});

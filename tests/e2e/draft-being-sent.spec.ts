import { test, expect, type Locator, type Page, type Response } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * A draft that has been sent is not offered as one while its send is held.
 *
 * The undo window keeps the mail in the queue for some seconds, and it stayed
 * an ordinary row in Drafts for them. In a conversation with two drafts there
 * was nothing on screen to say so at all: the row stayed after Send, was opened
 * again, and the same mail went out twice.
 */
const dock = "#compose_dock";
const editor = '[data-compose--compose-toolbar-target="editor"]';

const isDraftSave = (response: Response): boolean =>
    /\/compose\/draft(\/\d+)?(\?|$)/.test(response.url()) && "POST" === response.request().method();

const draftRow = (page: Page): Locator => page.locator("#message-list li").filter({ hasText: INBOX_SUBJECTS.read });

/** A reply to the seeded mail, saved as a draft and left. */
async function replyDraft(page: Page, text: string): Promise<string> {
    await page.goto("/mail/inbox");
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();

    const window_ = page.locator("#compose_inline .compose-window");
    const saved = page.waitForResponse(isDraftSave);

    await window_.locator(editor).fill(text);
    expect((await saved).ok()).toBe(true);
    await expect(window_.getByText("Draft saved")).toBeVisible();

    const url = await page.locator("#compose_inline [data-compose--compose-send-url-value]").getAttribute("data-compose--compose-send-url-value");

    return url?.match(/\/send\/(\d+)/)?.[1] as string;
}

async function sendFromDock(page: Page): Promise<void> {
    const sent = page.waitForResponse((r) => r.url().includes("/compose/send/") && "POST" === r.request().method());

    await page.locator(`${dock} [data-compose--compose-target="sendBtn"]:visible`).first().click();
    expect((await sent).ok()).toBe(true);
}

test.beforeEach(() => {
    seed("seed-mail", "clear-drafts");
});

test("two drafts in a conversation say so, and sending one leaves the other to open", async ({ page }) => {
    const older = await replyDraft(page, "The first answer");
    const newer = await replyDraft(page, "The second answer");

    expect(newer).not.toBe(older);

    await page.goto("/mail/drafts");
    await expect(draftRow(page).locator("[data-draft-count]")).toHaveText("2 drafts");
    await expect(draftRow(page).locator("[data-sending-badge]")).toHaveCount(0);

    await draftRow(page).click();
    await expect(page.locator(`${dock} ${editor}`)).toContainText("The second answer");
    await sendFromDock(page);

    await page.goto("/mail/drafts");
    await expect(draftRow(page).locator("[data-sending-badge]")).toBeVisible();

    await draftRow(page).click();
    await expect(page.locator(`${dock} ${editor}`)).toContainText("The first answer");
});

test("the only draft of a conversation, being sent, says so and does not open", async ({ page }) => {
    await replyDraft(page, "The only answer");
    await page.goto("/mail/drafts");
    await draftRow(page).click();
    await sendFromDock(page);

    await page.goto("/mail/drafts");
    await expect(draftRow(page).locator("[data-sending-badge]")).toBeVisible();

    await draftRow(page).click();
    await expect(page.locator(dock)).toContainText("This message is being sent");
    await expect(page.locator(`${dock} ${editor}`)).toHaveCount(0);
});

test("a window left open on a message that was sent closes and says so", async ({ page }) => {
    const id = await replyDraft(page, "Sent from somewhere else");

    await page.goto("/mail/drafts");
    await draftRow(page).click();
    await expect(page.locator(`${dock} ${editor}`)).toBeVisible();

    await page.route(`**/compose/draft-exists/${id}`, (route) => route.fulfill({ json: { exists: false, sent: true } }));
    await page.evaluate(() => document.dispatchEvent(new CustomEvent("core--mercure:mail-changed")));

    await expect(page.getByText("This message has been sent.")).toBeVisible();
    await expect(page.locator(`${dock} .compose-window`)).toHaveCount(0);
});

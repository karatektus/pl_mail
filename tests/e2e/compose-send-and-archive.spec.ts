import { test, expect } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * Send & archive reaches the server as the button that was pressed.
 *
 * The pill and its chevron entry are plain submit buttons carrying
 * `archive_after_send`, and the browser posts the value of the one pressed —
 * but only if the composer hands that button on. compose--compose stops the
 * first submit and sends a second one for an encrypted mail or after the
 * missing-subject question, and a resubmit without its submitter would post
 * neither value and quietly fall back to the default. What happens to the
 * conversation after that is the server's, and ComposeSendAndArchiveTest and
 * SendAndArchiveTest hold it.
 */
const INLINE = "#compose_inline";

test.beforeEach(() => {
    seed("seed-mail", "clear-drafts");
});

async function openReply(page: import("@playwright/test").Page) {
    await page.goto("/mail/inbox");
    await expect(mailRow(page, INBOX_SUBJECTS.read)).toBeVisible();
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();

    const window_ = page.locator(`${INLINE} .compose-window`);
    await expect(window_).toBeVisible();
    await window_.locator('[data-compose--compose-toolbar-target="editor"]').first().fill("Answer");

    return window_;
}

function postedChoice(page: import("@playwright/test").Page): Promise<string | null> {
    return page.waitForRequest((request) => /\/compose\/send/.test(request.url()) && "POST" === request.method())
        .then((request) => {
            // Turbo posts the form as multipart; either encoding is read.
            const body      = request.postData() ?? "";
            const multipart = body.match(/name="archive_after_send"\r\n\r\n([^\r]*)/);

            return null !== multipart ? multipart[1] : new URLSearchParams(body).get("archive_after_send");
        });
}

test("the chevron's Send & archive posts its choice", async ({ page }) => {
    const window_ = await openReply(page);
    const posted  = postedChoice(page);

    await window_.getByRole("button", { name: "Send options" }).filter({ visible: true }).first().click();
    await window_.getByRole("button", { name: "Send & archive" }).filter({ visible: true }).first().click();

    expect(await posted).toBe("1");
});

test("the plain Send pill posts that it does not archive", async ({ page }) => {
    const window_ = await openReply(page);
    const posted  = postedChoice(page);

    await window_.locator('[data-compose--compose-target="sendBtn"]:visible').first().click();

    expect(await posted).toBe("0");
});

test("Ctrl+Enter posts no choice, so the server does what the pill does", async ({ page }) => {
    const window_ = await openReply(page);
    const posted  = postedChoice(page);

    await window_.locator('[data-compose--compose-toolbar-target="editor"]').first().press("Control+Enter");

    expect(await posted).toBeNull();
});

test("Ctrl+Shift+Enter posts the chevron's other choice", async ({ page }) => {
    const window_ = await openReply(page);
    const posted  = postedChoice(page);

    await window_.locator('[data-compose--compose-toolbar-target="editor"]').first().press("Control+Shift+Enter");

    expect(await posted).toBe("1");
});

test("both ways to send have their key printed on them", async ({ page }) => {
    const window_ = await openReply(page);
    const pill    = window_.locator('[data-compose-send-pill="bar"]');

    await expect(pill.locator('[data-shortcut="send"]')).toHaveText(/^(⌘|Ctrl) Enter$/);
    // For the eye only: the button is still called what it was.
    await expect(pill.getByRole("button", { name: "Send", exact: true })).toBeVisible();

    await pill.getByRole("button", { name: "Send options" }).click();
    await expect(pill.locator('[data-shortcut="send_other"]')).toBeVisible();
    await expect(pill.locator('[data-shortcut="send_other"]')).toHaveText(/^(⌘ ⇧|Ctrl Shift) Enter$/);
});

test("a changed key is the one printed, and an action without one prints nothing", async ({ page }) => {
    await page.route("**/mail/**", async (route) => {
        if ("document" !== route.request().resourceType()) {
            return route.continue();
        }

        const response = await route.fetch();
        const body     = (await response.text()).replace(/data-chords="[^"]*"/, `data-chords="{&quot;Alt+s&quot;:&quot;send&quot;}"`);

        return route.fulfill({ response, body });
    });

    const pill = (await openReply(page)).locator('[data-compose-send-pill="bar"]');

    await expect(pill.locator('[data-shortcut="send"]')).toHaveText(/^(⌥|Alt) S$/);

    await pill.getByRole("button", { name: "Send options" }).click();
    await expect(pill.locator('[data-shortcut="send_other"]')).toBeHidden();
});

test("a narrow window prints no key", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await page.goto("/mail/inbox");
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();

    const pill = page.locator('.compose-window [data-compose-send-pill="header"]').filter({ visible: true });

    await pill.getByRole("button", { name: "Send options" }).click();
    await expect(pill.getByRole("button", { name: "Send & archive" })).toBeVisible();
    // There and filled in, only not shown.
    await expect(pill.locator('[data-shortcut="send"]')).toHaveText(/ Enter$/);
    await expect(pill.locator("[data-shortcut]").filter({ visible: true })).toHaveCount(0);
});

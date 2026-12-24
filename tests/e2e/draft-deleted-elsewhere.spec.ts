import { test, expect, type Page, type Response } from "./support/test";
import { deleteDraft } from "./support/compose";
import { seed } from "./support/config";

/**
 * A draft open in a compose window and deleted in another session (#1116).
 *
 * The window stayed, and everything done in it answered "That isn't there any
 * more". The second session is a second page of the same signed-in user: what
 * tells the first one is the live update from the server, which does not know
 * or care which browser is listening.
 */
const dock = "#compose_dock";
const editor = '[data-compose--compose-toolbar-target="editor"]';

const isDraftSave = (response: Response): boolean =>
    /\/compose\/draft(\/\d+)?(\?|$)/.test(response.url()) && "POST" === response.request().method();

/** Write a draft in the dock and answer its id once it is saved. */
async function writeDraft(page: Page, subject: string): Promise<string> {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).click();

    const window = page.locator(dock);
    const saved = page.waitForResponse(isDraftSave);

    await window.locator('input[name="compose[subject]"]').fill(subject);
    await window.locator(editor).fill("Draft body");
    await saved;
    await expect(window.getByText("Draft saved")).toBeVisible();

    const url = await window.locator("[data-compose--compose-send-url-value]").getAttribute("data-compose--compose-send-url-value");
    const id = url?.match(/\/send\/(\d+)/)?.[1];

    expect(id, "the saved draft has an id").toBeTruthy();

    return id as string;
}

/** Delete it from another page, the way the trash button there does. */
async function deleteFromElsewhere(page: Page, id: string): Promise<void> {
    const other = await page.context().newPage();

    await other.goto("/mail/drafts");

    const status = await other.evaluate(async (draft) => {
        const token = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? "";
        const response = await fetch(`/compose/discard/${draft}?frame=compose_dock`, {
            method: "POST",
            headers: { "X-Requested-With": "XMLHttpRequest", "X-CSRF-Token": token },
        });

        return response.status;
    }, id);

    expect(status).toBe(200);
    await other.close();
}

test.beforeEach(() => {
    seed("seed-mail", "clear-drafts");
});

test("the window closes when its draft is deleted in another session", async ({ page }) => {
    const id = await writeDraft(page, "E2E deleted elsewhere");

    await deleteFromElsewhere(page, id);

    await expect(page.locator(`${dock} .compose-window`)).toHaveCount(0);
    await expect(page.getByText("This draft was deleted somewhere else.")).toBeVisible();
});

test("the trash button closes a window whose draft is already gone", async ({ page }) => {
    const id = await writeDraft(page, "E2E gone before the trash button");

    // No live update reaches this one: a dropped connection is when the
    // window still finds out the hard way.
    await page.route("**/compose/draft-exists/**", (route) => route.abort());
    await deleteFromElsewhere(page, id);

    await deleteDraft(page.locator(dock));

    await expect(page.locator(`${dock} .compose-window`)).toHaveCount(0);
});

test("writing the server never had is kept, and saved as a new draft", async ({ page }) => {
    const id = await writeDraft(page, "E2E kept writing");
    const window = page.locator(dock);

    // Typed after the last save, and held back from it, so that it exists on
    // this screen only when the draft goes.
    await page.route(`**/compose/draft/${id}*`, (route) => route.abort());
    await window.locator(editor).fill("Draft body, and a line nobody has saved");

    const saved = page.waitForResponse(isDraftSave);

    await deleteFromElsewhere(page, id);
    await expect(page.getByText("Your text is still here")).toBeVisible();
    expect((await saved).ok()).toBe(true);

    await expect(window.locator(editor)).toContainText("a line nobody has saved");
    await expect(window.locator("[data-compose--compose-send-url-value]"))
        .toHaveAttribute("data-compose--compose-send-url-value", new RegExp(`/send/(?!${id}\\b)\\d+`));
});

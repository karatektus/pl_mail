import type { Page } from "@playwright/test";
import { expect, test } from "./support/test";
import { only, pane as workspacePane, row, useWorkspace } from "./support/workspace";

/**
 * The address book's search answers as it is typed (#1312).
 *
 * ContactRepository's tests have what a search matches. This is the part only
 * a browser sees: no Enter, no page load, the box keeps its focus and what was
 * typed, the count in the header follows, and the full page's address carries
 * the search so a reload keeps it. Docked beside the mail, the pane shares the
 * mail's address, and a search there must leave it alone.
 *
 * The contacts are named with a word no other spec uses, so the worker's
 * other contacts never match, and are binned on the way out.
 */
const WORD = "Quillfeather";
const PEOPLE = [
    { name: `Ada ${WORD}`, email: "ada.quillfeather@e2e.test", tags: WORD },
    { name: `Bram ${WORD}`, email: "bram.quillfeather@e2e.test", tags: "" },
];

/** A contact made through the editor's own form. */
async function createContact(page: Page, name: string, email: string, tags: string): Promise<void> {
    const form = await (await page.request.get("/contacts/new/full")).text();
    const token = /name="_token" value="([^"]+)"/.exec(form)?.[1] ?? "";

    const response = await page.request.post("/contacts", {
        form: { _token: token, displayName: name, "emails[0][value]": email, "emails[0][label]": "home", tags },
        maxRedirects: 0,
    });

    expect(response.status()).toBe(303);
}

/** Every contact the word finds, moved to the bin through its own delete form. */
async function binOurs(page: Page): Promise<void> {
    const list = await (await page.request.get(`/contacts?q=${WORD}`)).text();
    const ids = [...new Set([...list.matchAll(/data-contact-card="(\d+)"/g)].map((m) => m[1]))];

    for (const id of ids) {
        const edit = await (await page.request.get(`/contacts/${id}/edit`)).text();
        const token = new RegExp(`action="/contacts/${id}/delete"[^>]*>\\s*<input type="hidden" name="_token" value="([^"]+)"`).exec(edit)?.[1];

        if (undefined !== token) {
            await page.request.post(`/contacts/${id}/delete`, { form: { _token: token }, maxRedirects: 0 });
        }
    }
}

test.beforeEach(async ({ page }) => {
    await binOurs(page);

    for (const person of PEOPLE) {
        await createContact(page, person.name, person.email, person.tags);
    }
});

test.afterEach(async ({ page }) => binOurs(page));

const cards = (page: Page) => page.locator("[data-contact-card]");

test("the list narrows while typing, without Enter or a page load", async ({ page }) => {
    await page.goto("/contacts");
    const box = page.getByPlaceholder("Search name, company or email…");

    // Set on this document only: a page load would start a new one without it.
    await page.evaluate(() => { (window as unknown as { stayed: boolean }).stayed = true; });

    await box.click();
    await box.pressSequentially(WORD.toLowerCase());
    await expect(cards(page)).toHaveCount(2);
    await expect(page.locator("#contacts-count")).toHaveText(/\b2\b/);

    // The search is one substring, so "bram q" finds Bram and not Ada.
    await box.fill("");
    await box.pressSequentially(`bram ${WORD.slice(0, 1).toLowerCase()}`);
    await expect(cards(page)).toHaveCount(1);
    await expect(cards(page).first()).toContainText(`Bram ${WORD}`);
    await expect(page.locator("#contacts-count")).toHaveText(/\b1\b/);

    await expect(box).toBeFocused();
    await expect(box).toHaveValue("bram q");

    // The address now carries ?q=, and the mail search in the top bar is not
    // to read it as a mail search.
    await expect(page.locator("[data-mail--search-target='input']")).toHaveValue("");
    expect(await page.evaluate(() => (window as unknown as { stayed?: boolean }).stayed)).toBe(true);

    // The full page's address follows the search, so a reload keeps it.
    await expect(page).toHaveURL(/[?&]q=bram(\+|%20)q(&|$)/);
    await page.reload();
    await expect(page.getByPlaceholder("Search name, company or email…")).toHaveValue("bram q");
    await expect(cards(page)).toHaveCount(1);
    await expect(page.locator("[data-mail--search-target='input']")).toHaveValue("");
});

test("a tag narrows the count beside the title too", async ({ page }) => {
    // Ada carries the tag, Bram does not.
    await page.goto(`/contacts?q=${WORD}`);
    await expect(cards(page)).toHaveCount(2);
    await expect(page.locator("#contacts-count")).toHaveText(/\b2\b/);

    await page.locator(`[data-turbo-frame="contacts-pane-frame"]`, { hasText: WORD }).click();
    await expect(cards(page)).toHaveCount(1);
    await expect(page.locator("#contacts-count")).toHaveText(/\b1\b/);
});

test.describe("docked beside the mail", () => {
    test.use({ viewport: { width: 1600, height: 900 } });

    test.afterEach(async ({ page }) => useWorkspace(page, only("list")));

    test("the search answers in the pane and the address stays the mail's", async ({ page }) => {
        await useWorkspace(page, row("list", "contacts"));
        const dock = workspacePane(page, "contacts");
        const box = dock.getByPlaceholder("Search name, company or email…");
        await expect(box).toBeVisible();

        await box.click();
        await box.pressSequentially(`ada ${WORD.slice(0, 1).toLowerCase()}`);

        await expect(dock.locator("[data-contact-card]")).toHaveCount(1);
        await expect(dock.locator("[data-contact-card]").first()).toContainText(`Ada ${WORD}`);
        await expect(box).toBeFocused();
        await expect(page).toHaveURL(/\/mail\/inbox$/);
    });
});

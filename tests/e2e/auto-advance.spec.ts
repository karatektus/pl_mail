import { test, expect, type Page } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * What the reading pane shows after the open conversation leaves the list
 * (#856): the list, which is how plMail always worked and stays the default,
 * or the conversation below or above the one that left.
 *
 * The neighbours are read off the list as drawn rather than assumed from the
 * seed, because the order is the list's — newest first today — and a test that
 * hard-coded it would be asserting the seed's dates, not the feature.
 *
 * Every test puts the choice back to the list on the way out. The account is
 * shared with the rest of the suite, and an archive that opened the next mail
 * would be a surprise in a spec that never asked for one.
 */

const reading = (page: Page) => page.locator('[data-mail--mail-pane-target="reading"]');
const list = (page: Page) => page.locator("#message-list");

/** The reading pane's own Archive, not the row's or the toolbar's above a selection. */
const archiveInPane = (page: Page) => reading(page)
    .locator('[data-controller="mail--message-actions"]')
    .getByRole("button", { name: "Archive", exact: true });

/** Set the choice the way the card does: a POST with the token the settings page renders. */
const choose = async (page: Page, choice: "list" | "next" | "previous") => {
    const html = await (await page.request.get("/settings/reading")).text();
    const form = /action="\/settings\/auto-advance"[\s\S]*?name="_token" value="([^"]*)"/.exec(html);

    expect(form, "the card's form is on the settings page").not.toBeNull();

    const response = await page.request.post("/settings/auto-advance", {
        form: { _token: form![1], autoAdvance: choice },
        maxRedirects: 0,
    });

    expect(response.status(), "the endpoint refused the write").toBe(302);
};

/** The seeded subjects in the order the list draws them. */
const order = async (page: Page): Promise<string[]> => {
    const seeded = Object.values(INBOX_SUBJECTS) as string[];
    const texts = await page.locator('#message-list li[data-controller="mail--message-row"]').allTextContents();

    return texts
        .map((text) => seeded.find((subject) => text.includes(subject)))
        .filter((subject): subject is string => undefined !== subject);
};

const open = async (page: Page, subject: string) => {
    await mailRow(page, subject).click();
    await expect(reading(page)).toContainText(subject);
};

test.beforeEach(() => {
    seed("seed-mail");
});

test.afterEach(async ({ page }) => {
    await choose(page, "list");
});

test("by default archiving from the pane goes back to the list", async ({ page }) => {
    await page.goto("/mail/inbox");
    await open(page, INBOX_SUBJECTS.archive);

    await archiveInPane(page).click();

    await expect(list(page)).toBeVisible();
    await expect(reading(page)).toBeHidden();
    await expect(mailRow(page, INBOX_SUBJECTS.archive)).toHaveCount(0);
});

test("with Next, archiving opens the conversation below the one that left", async ({ page }) => {
    await choose(page, "next");
    await page.goto("/mail/inbox");

    const subjects = await order(page);
    const at = subjects.indexOf(INBOX_SUBJECTS.archive);

    // Presence companion: the fixture has a row below the one archived, or
    // the claim below would be about the empty case instead.
    expect(at).toBeGreaterThanOrEqual(0);
    expect(at).toBeLessThan(subjects.length - 1);

    await open(page, INBOX_SUBJECTS.archive);
    await archiveInPane(page).click();

    await expect(reading(page)).toContainText(subjects[at + 1]);
    await expect(reading(page)).not.toContainText(INBOX_SUBJECTS.archive);
    await expect(mailRow(page, INBOX_SUBJECTS.archive)).toHaveCount(0);
});

test("pressing Archive again while the first press is on its way archives once and moves one on", async ({ page }) => {
    await choose(page, "next");
    await page.goto("/mail/inbox");

    const subjects = await order(page);
    const at = subjects.indexOf(INBOX_SUBJECTS.archive);

    expect(at).toBeGreaterThanOrEqual(0);
    expect(at).toBeLessThan(subjects.length - 1);

    let answer = () => {};
    const held = new Promise<void>((resolve) => { answer = resolve; });
    let archives = 0;
    let opened = 0;

    await page.route("**/status/thread/*/archive", async (route) => {
        archives++;
        await held;
        await route.continue();
    });

    await open(page, INBOX_SUBJECTS.archive);
    page.on("request", (request) => {
        if (/\/mail\/thread\/\d+$/.test(request.url())) {
            opened++;
        }
    });

    await archiveInPane(page).click();
    await archiveInPane(page).click();
    await archiveInPane(page).click();
    answer();

    await expect(reading(page)).toContainText(subjects[at + 1]);
    await page.waitForLoadState("networkidle");

    expect(archives).toBe(1);
    expect(opened).toBe(1);
    await expect(mailRow(page, subjects[at + 1])).toHaveCount(1);

    // The conversation that opened is a new one, and its Archive works.
    await archiveInPane(page).click();
    await expect(mailRow(page, subjects[at + 1])).toHaveCount(0);
    expect(archives).toBe(2);
});

test("an archive that failed can be pressed again", async ({ page }) => {
    await page.goto("/mail/inbox");
    await page.route("**/status/thread/*/archive", (route) => route.fulfill({ status: 500 }), { times: 1 });
    await open(page, INBOX_SUBJECTS.archive);

    const refused = page.waitForResponse(/\/status\/thread\/\d+\/archive$/);
    await archiveInPane(page).click();
    await refused;
    await expect(reading(page)).toContainText(INBOX_SUBJECTS.archive);

    await archiveInPane(page).click();
    await expect(mailRow(page, INBOX_SUBJECTS.archive)).toHaveCount(0);
});

test("with Previous, archiving opens the conversation above the one that left", async ({ page }) => {
    await choose(page, "previous");
    await page.goto("/mail/inbox");

    const subjects = await order(page);
    const leaving = subjects[subjects.length - 1];

    expect(subjects.length).toBeGreaterThan(1);

    await open(page, leaving);
    await archiveInPane(page).click();

    await expect(reading(page)).toContainText(subjects[subjects.length - 2]);
    await expect(mailRow(page, leaving)).toHaveCount(0);
});

test("with Next, the last row in the list goes back to the list", async ({ page }) => {
    await choose(page, "next");
    await page.goto("/mail/inbox");

    const subjects = await order(page);
    const last = subjects[subjects.length - 1];

    await open(page, last);
    await archiveInPane(page).click();

    await expect(list(page)).toBeVisible();
    await expect(reading(page)).toBeHidden();
});

test("the setting is offered under Reading, on the list by default", async ({ page }) => {
    await page.goto("/settings/reading");

    const card = page.locator("#card-auto-advance");

    await expect(card).toBeVisible();
    await expect(card.getByRole("radio", { name: "The list" })).toBeChecked();
});

import { test, expect, type Page } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";

/**
 * Keys of one's own (#1146): chosen on the settings card by pressing them,
 * used by the shortcuts, listed by `?`.
 *
 * The browser's part is what PHPUnit cannot see: that the field takes the key
 * pressed rather than text typed, that the page then answers the new key and
 * not the old one, and that "Archive and open the next one" archives and moves
 * on while `e` beside it still goes back to the list (#856).
 *
 * Every test puts the defaults back on the way out: the account is shared with
 * the rest of the suite, and a spec that expects `e` to archive must find it.
 */

const reading = (page: Page) => page.locator('[data-mail--mail-pane-target="reading"]');
const list = (page: Page) => page.locator("#message-list");

const resetKeys = async (page: Page) => {
    const html = await (await page.request.get("/settings/layout")).text();
    const form = /action="\/settings\/shortcuts\/keys\/reset"[\s\S]*?name="_token" value="([^"]*)"/.exec(html);

    expect(form, "the reset form is on the card").not.toBeNull();

    const response = await page.request.post("/settings/shortcuts/keys/reset", {
        form: { _token: form![1] },
        maxRedirects: 0,
    });

    expect(response.status()).toBe(302);
};

/** Press a key into an action's field on the card, the way a person does. */
const bind = async (page: Page, action: string, keys: string[], stored: string = keys.join(" ")) => {
    await page.goto("/settings/layout?keys=1");

    // The field shows the key; the hidden `binding` beside it is what is sent.
    const field = page.locator(`[data-shortcut-action="${action}"] input[data-ui--key-capture-target="field"]`);

    await field.click();

    // The card is already on that address, so wait for the post itself and
    // the page drawn after it, not for a URL that matches before anything
    // was sent.
    const sent = page.waitForResponse((response) => response.url().endsWith("/settings/shortcuts/key")
        && "POST" === response.request().method());

    for (const key of keys) {
        await page.keyboard.press(key);
    }

    // One key waits for a possible second; leaving the field sends it at once.
    // A key held with a modifier is sent as it is pressed.
    if (1 === keys.length && false === keys[0].includes("+")) {
        await field.blur();
    }

    await sent;
    await page.waitForLoadState("load");
    await expect(page.locator(`[data-shortcut-action="${action}"] input[name="binding"]`)).toHaveValue(stored);
};

const order = async (page: Page): Promise<string[]> => {
    const seeded = Object.values(INBOX_SUBJECTS) as string[];
    const texts = await page.locator('#message-list li[data-controller="mail--message-row"]').allTextContents();

    return texts
        .map((text) => seeded.find((subject) => text.includes(subject)))
        .filter((subject): subject is string => undefined !== subject);
};

test.beforeEach(() => {
    seed("seed-mail");
});

test.afterEach(async ({ page }) => {
    await resetKeys(page);
});

test("a key pressed into the card archives and opens the next one, and e still shows the list", async ({ page }) => {
    await bind(page, "archive_next", ["n"]);

    await page.goto("/mail/inbox");
    await expect(page.locator('body[data-controller~="ui--shortcuts"]')).toHaveCount(1);

    const subjects = await order(page);
    const at = subjects.indexOf(INBOX_SUBJECTS.archive);

    // There is a row below the one archived, or the claim is about the end.
    expect(at).toBeGreaterThanOrEqual(0);
    expect(at).toBeLessThan(subjects.length - 2);

    await mailRow(page, INBOX_SUBJECTS.archive).click();
    await expect(reading(page)).toContainText(INBOX_SUBJECTS.archive);
    // The conversation's own toolbar, which the key presses through: the
    // subject can be on screen before it is.
    await expect(page.locator('[data-shortcut="reply"]')).toBeVisible();

    await page.keyboard.press("n");

    await expect(reading(page)).toContainText(subjects[at + 1]);
    await expect(mailRow(page, INBOX_SUBJECTS.archive)).toHaveCount(0);

    // Auto-advance is "the list" for the buttons, so `e` beside it is plain.
    await page.keyboard.press("e");

    await expect(list(page)).toBeVisible();
    await expect(reading(page)).toBeHidden();
    await expect(mailRow(page, subjects[at + 1])).toHaveCount(0);
});

test("a sequence of one's own works, the old key stops, and ? lists the new one", async ({ page }) => {
    await bind(page, "compose", ["q", "w"]);

    await page.goto("/mail/inbox");
    await expect(list(page)).toBeVisible();
    await expect(page.locator('body[data-controller~="ui--shortcuts"]')).toHaveCount(1);

    // `c` is nobody's now. The compose link starts its request inside the
    // click, so by the time `?` has opened the list it would have been seen.
    const composing: string[] = [];
    page.on("request", (request) => {
        if (request.url().includes("/compose")) {
            composing.push(request.url());
        }
    });

    await page.keyboard.press("c");
    await page.keyboard.press("?");
    await expect(page.locator("[data-shortcuts-help]")).toBeVisible();
    expect(composing, "c no longer writes").toEqual([]);

    await expect(page.locator('[data-shortcut-row="compose"] kbd')).toHaveText(["q", "w"]);

    await page.keyboard.press("Escape");
    await expect(page.locator("[data-shortcuts-help]")).toBeHidden();
    await page.keyboard.press("q");
    await page.keyboard.press("w");
    await expect(page.locator("turbo-frame#compose_dock form").first()).toBeVisible();
});

test("a key another action has is refused, naming it", async ({ page }) => {
    await page.goto("/settings/layout?keys=1");

    const field = page.locator('[data-shortcut-action="archive_next"] input[data-ui--key-capture-target="field"]');

    await field.click();
    await page.keyboard.press("e");
    await field.blur();

    await expect(page.getByText("Archive already has that key")).toBeVisible();
    await expect(page.locator('[data-shortcut-action="archive_next"] input[name="binding"]')).toHaveValue("");
});

test("a key held with a modifier is pressed into the card and opens the settings search instead of ⌘K (#1147)", async ({ page }) => {
    await bind(page, "settings_palette", ["Alt+p"], "Alt+p");

    // Drawn for the keyboard in front of the reader, not as it is stored.
    await expect(page.locator('[data-shortcut-action="settings_palette"] input[data-ui--key-capture-target="field"]'))
        .toHaveValue(/^(?:Alt P|⌥P)$/);

    await page.goto("/mail/inbox");
    await expect(page.locator("body[data-chords]")).toHaveAttribute("data-chords", /"Alt\+p":"settings_palette"/);

    await page.keyboard.press("ControlOrMeta+k");
    await expect(page.locator("#settings-palette")).toBeHidden();

    await page.keyboard.press("Alt+p");
    await expect(page.locator("#settings-palette")).toBeVisible();
});

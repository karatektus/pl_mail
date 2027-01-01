import { test, expect, type Locator, type Page } from "./support/test";
import { INBOX_SUBJECTS, ajaxPost, mailRow, seed } from "./support/config";
import { resetListSettings, saveListSettings } from "./support/message-list";

/**
 * A click anywhere on a list row opens it, unless it lands on a control.
 *
 * What opens a row is a link laid over all of it, and the controls are lifted
 * over that link. Anything else that ends up over the link is a dead zone: the
 * row takes the cursor's outline and nothing opens. A `mask-image` or a
 * `position: relative` is enough to do it, and a mask that is only there under
 * the pointer does it only to a real mouse. So the row is hovered first, and
 * then asked what a click would hit, point by point.
 */
const DOCK = "#compose_dock";
const LABEL_LINE = '[data-row-labels="below"]';

/** Every control a row may keep a click for. */
const CONTROLS = "button, label, input, [data-row-attachments] a";

test.beforeEach(() => {
    seed("seed-mail", "seed-label", "clear-drafts");
});

test.afterEach(async ({ page }) => {
    await resetListSettings(page);
});

async function putLabelOn(page: Page, row: Locator): Promise<void> {
    const thread = ((await row.getAttribute("id")) ?? "").replace("thread_", "");
    const label = await page.locator("[data-label-id]").filter({ hasText: "E2E Label" }).first().getAttribute("data-label-id");

    expect((await ajaxPost(page, `/status/thread/${thread}/label`, { labelId: Number(label), attach: true })).ok()).toBe(true);
}

/** What is under the points of the hovered row that would neither open it nor press a control. */
async function deadZones(row: Locator): Promise<string[]> {
    await row.hover({ position: { x: 300, y: 8 } });

    return row.evaluate((element, controls) => {
        const box = element.getBoundingClientRect();
        const link = element.querySelector("a[data-turbo-prefetch='false'].absolute");
        const dead = new Set<string>();

        for (let x = box.left + 3; x < box.right - 2; x += 6) {
            for (let y = box.top + 3; y < box.bottom - 2; y += 3) {
                const hit = document.elementFromPoint(x, y);

                if (hit === link || hit?.closest(controls) || hit?.closest(".row-actions")) {
                    continue;
                }

                const part = hit?.closest("[data-row-labels], [data-row-attachments], [data-row-meta], [data-row-preview]") ?? hit;

                dead.add(part?.getAttributeNames().filter((name) => name.startsWith("data-row")).join() || part?.tagName || "nothing");
            }
        }

        return [...dead];
    }, CONTROLS);
}

for (const width of [1440, 1100, 800]) {
    test(`a labelled row opens from every part of it, ${width}px wide`, async ({ page }) => {
        await page.setViewportSize({ width, height: 900 });
        await page.goto("/mail/inbox");
        await putLabelOn(page, mailRow(page, INBOX_SUBJECTS.read));
        await page.reload();

        expect(await deadZones(mailRow(page, INBOX_SUBJECTS.read))).toEqual([]);
    });
}

test("a row with file chips opens from beside them, and a chip still opens its file", async ({ page }) => {
    seed("seed-attachment");
    await page.goto("/mail/inbox");
    await saveListSettings(page, { attachments: "chips" });
    await page.reload();

    const row = page.locator("#message-list li").filter({ has: page.locator("[data-row-attachments]") }).first();

    expect(await deadZones(row)).toEqual([]);

    await row.locator("[data-row-attachments]").getByRole("button").first().click();
    await expect(page.locator("#modal-backdrop")).toBeVisible();
});

test("a labelled draft opens from its label line and from its date", async ({ page }) => {
    await page.goto("/mail/inbox");
    await putLabelOn(page, mailRow(page, INBOX_SUBJECTS.read));
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.getByRole("link", { name: "Reply", exact: true }).first().click();

    const saved = page.waitForResponse((r) => r.url().includes("/compose/draft") && "POST" === r.request().method());

    await page.locator('#compose_inline [data-compose--compose-toolbar-target="editor"]').fill("Reply draft body");
    expect((await saved).ok()).toBe(true);

    const row = page.locator("#message-list li").filter({ hasText: INBOX_SUBJECTS.read });

    for (const part of [LABEL_LINE, "[data-row-meta]"]) {
        await page.goto("/mail/drafts");
        expect.soft(await deadZones(row), "dead zones of the draft row").toEqual([]);
        await expect(row.locator(part)).toBeVisible();

        const box = (await row.locator(part).boundingBox())!;
        // Right of the chip on the label line; the date's left end, clear of the trash button.
        const x = LABEL_LINE === part ? box.x + box.width / 2 : box.x + box.width / 3;

        await page.mouse.move(x, box.y + box.height / 2, { steps: 3 });
        await page.mouse.click(x, box.y + box.height / 2);
        await expect(page.locator(`${DOCK} .compose-window`), `a click on ${part}`).toBeVisible();
    }
});

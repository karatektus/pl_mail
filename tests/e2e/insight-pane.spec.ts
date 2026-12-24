import { expect, type Page } from "@playwright/test";
import { test } from "./support/test";
import { TEST_USER, consoleCommand, consoleOutput } from "./support/config";
import { col, only, pane, row, useWorkspace, useWorkspaces } from "./support/workspace";
import { Finger } from "./support/touch";

/**
 * Happening soon, the insights pane (PaneKind::Insights).
 *
 * It used to be a strip drawn inside the mail list's pane. Now it is a pane
 * the user places like any other, and the one that comes and goes by itself:
 * folded away while it has nothing to say, back when it has. Below lg it is a
 * tab, with a badge, only while it has something to say.
 *
 * Insights are written straight into the database rather than extracted from
 * seeded mail: what is under test is the page, not the extractor. The nudge is
 * the DOM event core--mercure dispatches for an `insights.changed` message,
 * dispatched on <body> exactly as it does. The hub delivering it is
 * mercure.spec.ts's business.
 */

/** This worker's seeded account, as account-health.spec.ts scopes it. */
const ACCOUNT_OF_THIS_WORKER =
    `(SELECT a.id FROM account a JOIN \\"user\\" u ON u.id = a.usr_id WHERE u.email = '${TEST_USER.email}' ORDER BY a.id LIMIT 1)`;

/**
 * No insights, and no "Hide" on record: a dismissal stamped by one test would
 * otherwise hide every insight the next one lands before it.
 */
function clearInsights(): void {
    consoleCommand(`dbal:run-sql "DELETE FROM mail_insight WHERE account_id = ${ACCOUNT_OF_THIS_WORKER}"`);
    consoleCommand(
        `dbal:run-sql "UPDATE \\"user\\" SET settings = settings - 'insights.pane_dismissed_at' WHERE email = '${TEST_USER.email}'"`,
    );
}

/**
 * A parcel arriving tomorrow, created `createdOffset` seconds from now. A
 * positive offset keeps it strictly newer than a dismissal stamped this
 * second (the column holds whole seconds); a negative one keeps it older.
 */
function landParcel(title: string, createdOffset = 0): void {
    const created = `(now() AT TIME ZONE 'UTC') + interval '${createdOffset} seconds'`;
    const key = `e2e-${title.replace(/\W+/g, "-")}-${Date.now()}`;

    consoleCommand(
        `dbal:run-sql "INSERT INTO mail_insight (kind, title, payload, happens_at, extractor, dedupe_key, created_at, updated_at, account_id)`
        + ` VALUES ('parcel', '${title}', '{}', (now() AT TIME ZONE 'UTC') + interval '1 day', 'e2e', '${key}', ${created}, ${created}, ${ACCOUNT_OF_THIS_WORKER})"`,
    );
}

async function nudge(page: Page): Promise<void> {
    await page.evaluate(() => {
        document.body.dispatchEvent(new CustomEvent("core--mercure:insights-changed", { bubbles: true }));
    });
}

const frameOf = (page: Page) => page.locator("turbo-frame#insight_pane");

test.describe("the Happening soon pane", () => {
    test.beforeEach(() => clearInsights());
    test.afterAll(() => clearInsights());

    test("folds away while empty, and opens when something turns up", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await useWorkspace(page, col("insights", "list"));

        const insights = pane(page, "insights");
        const list = pane(page, "list");

        await expect(frameOf(page)).toHaveAttribute("complete", "");
        await expect(insights).toHaveAttribute("data-pane-empty", "");
        await expect(insights).toBeHidden();

        // Folded, it leaves the list the whole column.
        const body = await page.locator("[data-layout--workspace-target='body']").boundingBox();
        const listBox = await list.boundingBox();
        expect(Math.abs((listBox?.height ?? 0) - (body?.height ?? 0))).toBeLessThan(2);

        landParcel("E2E parcel found later");
        await nudge(page);

        await expect(insights).toBeVisible();
        await expect(insights).not.toHaveAttribute("data-pane-empty", "");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel found later/);

        // Above the list, as placed.
        const insightsBox = await insights.boundingBox();
        const below = await list.boundingBox();
        expect((insightsBox?.y ?? 0) + (insightsBox?.height ?? 0)).toBeLessThanOrEqual((below?.y ?? 0) + 1);
    });

    /**
     * #1176: in a column its share is a ceiling, not a size. It used to take
     * the whole share it was given, so one parcel sat on top of half a column
     * of nothing while the list below was squeezed. Its header row is gone by
     * default too, the ✕ and the menu floating in at the corner.
     */
    test("in a column it is as tall as what it holds, and the pane below takes the rest", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        landParcel("E2E parcel that fits", -60);

        await useWorkspace(page, col("insights", "list"));
        const insights = pane(page, "insights");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel that fits/);

        const body = await page.locator("[data-layout--workspace-target='body']").boundingBox();
        const insightsBox = await insights.boundingBox();
        const listBox = await pane(page, "list").boundingBox();

        // Half the column is its share; one row is far less than that.
        expect(insightsBox?.height ?? 0).toBeLessThan((body?.height ?? 0) / 4);
        expect(listBox?.height ?? 0).toBeGreaterThan((body?.height ?? 0) * 0.7);

        // No header row: the card is the first thing in the pane, and the
        // controls are still there to press.
        await expect(insights).toHaveAttribute("data-pane-bare", "");
        const card = await insights.locator("[data-insight-card]").boundingBox();
        expect((card?.y ?? 0) - (insightsBox?.y ?? 0)).toBeLessThan(16);
        await insights.hover();
        await expect(insights.locator("[data-pane-menu-button]")).toBeVisible();
    });

    test("unticking No header in edit mode brings the header back, and it stays", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        landParcel("E2E parcel with a header", -60);

        await useWorkspace(page, col("insights", "list"));
        const insights = pane(page, "insights");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel with a header/);
        await expect(insights).toHaveAttribute("data-pane-bare", "");

        await page.getByRole("button", { name: "Layout" }).click();
        await page.locator(".layout-presets").getByRole("button", { name: /Edit this workspace/ }).click();
        const box = insights.locator(":scope > .layout-edit-card [data-edit-header]");
        await expect(box).toBeChecked();
        await box.locator("xpath=..").click();
        await expect(box).not.toBeChecked();

        const saved = page.waitForResponse((r) => r.url().endsWith("/layout/workspaces") && "POST" === r.request().method());
        await page.getByRole("button", { name: "Save workspace" }).click();
        await saved;

        await page.reload();
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel with a header/);
        await expect(insights).not.toHaveAttribute("data-pane-bare", "");
        await expect(insights.getByRole("heading", { name: "Happening soon" })).toBeVisible();
    });

    test("goes wherever it is put, in a workspace without the mail too", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        landParcel("E2E parcel to the side", -60);

        await useWorkspace(page, row("list", "insights"));
        const insights = pane(page, "insights");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel to the side/);

        const listBox = await pane(page, "list").boundingBox();
        const insightsBox = await insights.boundingBox();
        expect(insightsBox?.x ?? 0).toBeGreaterThan(listBox?.x ?? 0);

        await useWorkspace(page, row("calendar", "insights"));
        await expect(pane(page, "insights").locator("[data-insight-card]")).toHaveText(/E2E parcel to the side/);
        await expect(pane(page, "list")).toBeHidden();
    });

    test("a newer insight brings a dismissed pane back", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        landParcel("E2E parcel before", -60);
        await useWorkspace(page, col("insights", "list"));

        const insights = pane(page, "insights");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel before/);

        await insights.locator("[data-insight-pane-dismiss]").click();
        await expect(insights).toHaveAttribute("data-pane-empty", "");
        await expect(insights).toBeHidden();

        // A nudge with nothing new does not bring the dismissed one back.
        await nudge(page);
        await expect(frameOf(page)).toHaveAttribute("complete", "");
        await expect(insights).toBeHidden();

        landParcel("E2E parcel after", 5);
        await nudge(page);

        await expect(insights.locator("[data-insight-card]").filter({ hasText: "E2E parcel after" })).toBeVisible();
    });

    test("dismissing the last card folds it, and it still listens", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        landParcel("E2E only parcel", -60);
        await useWorkspace(page, col("insights", "list"));

        const insights = pane(page, "insights");
        const card = insights.locator("[data-insight-card]");
        await expect(card).toHaveText(/E2E only parcel/);

        // Into the pane first, as a hand gets there: without its header
        // (#1176) the first row makes way for the corner controls while the
        // pointer is over the pane, and a pointer put straight onto the row's
        // ⋮ would find the pane's own ⋯ sliding in under it.
        await insights.hover({ position: { x: 20, y: 20 } });
        await card.getByRole("button", { name: "More actions", exact: true }).click();
        await page.locator("[data-insight-dismiss]:visible").click();
        await expect(insights).toBeHidden();

        landParcel("E2E next parcel", 5);
        await nudge(page);

        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E next parcel/);
    });

    // Which accounts each workspace shows is InsightPaneRenderTest's (PHPUnit).
    // This is the switch: to other groups the page draws the pane again from
    // the redraw stream, which is not a frame load, and the pane must still
    // notice it has something to say. One account in both, so the parcel is
    // in both; the groups only differ to make the switch a redraw.
    test("a switch to other account groups draws it again", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });

        const group = Number(/\b(\d+)\b/.exec(consoleOutput(
            `dbal:run-sql "SELECT MIN(id) AS id FROM unified_inbox WHERE usr_id = (SELECT id FROM \\"user\\" WHERE email = '${TEST_USER.email}')"`,
        ))?.[1]);
        expect(group).toBeGreaterThan(0);

        await useWorkspaces(page, [
            { name: "Everything", layout: col("insights", "list") },
            { name: "Grouped", layout: col("insights", "list"), groups: [group] },
        ], 0);

        const insights = pane(page, "insights");
        await expect(frameOf(page)).toHaveAttribute("complete", "");
        await expect(insights).toBeHidden();

        // Landed without a nudge: only the switch's redraw can show it.
        landParcel("E2E parcel seen on a switch");

        const redrawn = page.waitForResponse((response) => /\/layout\/workspace\/[^/]+\/redraw/.test(response.url()));
        await page.locator("[data-layout--workspace-target='workspaceTabs'] button").filter({ hasText: "Grouped" }).click();
        expect(decodeURIComponent((await redrawn).url())).toContain("insight_pane /insights/pane");

        await expect(insights).toBeVisible();
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel seen on a switch/);
    });

    test("a workspace of nothing else shows that there is nothing", async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await useWorkspace(page, only("insights"));

        const insights = pane(page, "insights");
        await expect(insights.locator("[data-insight-empty]")).toBeVisible();
    });

    test("on a phone it is a tab with a badge, while it has something to say", async ({ page }) => {
        await page.setViewportSize({ width: 393, height: 852 });
        await useWorkspace(page, col("insights", "list"));

        const tabs = page.locator("[data-layout--workspace-target='paneTabs']");
        await expect(frameOf(page)).toHaveAttribute("complete", "");
        await expect(tabs.getByRole("button", { name: /Happening soon/ })).toHaveCount(0);

        landParcel("E2E parcel on the phone");
        landParcel("E2E second parcel on the phone");
        await nudge(page);

        const tab = tabs.getByRole("button", { name: /Happening soon/ });
        await expect(tab).toBeVisible();
        await expect(tab.locator(".layout-tab-badge")).toHaveText("2");

        // The list is still the tab shown; the new one waits to be picked.
        await expect(pane(page, "list")).toBeVisible();
        await tab.click();
        await expect(pane(page, "insights").locator("[data-insight-card]")).toHaveCount(2);
        await expect(pane(page, "list")).toBeHidden();

        // Waved away, the tab goes, and the list comes back.
        await pane(page, "insights").locator("[data-insight-pane-dismiss]").click();
        await expect(tabs.getByRole("button", { name: /Happening soon/ })).toHaveCount(0);
        await expect(pane(page, "list")).toBeVisible();
    });
});

/**
 * #1176 on a touch screen wide enough for panes. Nothing hovers there, so the
 * controls of a pane without its header come in with a long press anywhere on
 * the pane and go with a tap outside it — and until then they take no taps,
 * or one at the corner would wave everything away unseen. The press must not
 * also open the row it landed on.
 */
test.describe("Happening soon without its header, on a touch screen", () => {
    test.use({ viewport: { width: 1280, height: 800 }, hasTouch: true, isMobile: true });
    test.beforeEach(() => clearInsights());
    test.afterAll(() => clearInsights());

    test("a long press shows the controls, and a tap outside the pane hides them", async ({ page }) => {
        landParcel("E2E parcel pressed", -60);
        await useWorkspace(page, col("insights", "list"));

        const insights = pane(page, "insights");
        const header = insights.locator(".pane-header");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel pressed/);
        await expect(insights).toHaveAttribute("data-pane-bare", "");
        await expect(header).toHaveCSS("opacity", "0");
        await expect(header).toHaveCSS("pointer-events", "none");

        // A short tap is a tap: nothing comes in.
        const box = await insights.locator("[data-insight-card] p").first().boundingBox();
        const x = (box?.x ?? 0) + 20;
        const y = (box?.y ?? 0) + 6;
        let finger = await Finger.down(page, x, y);
        await finger.up();
        await expect(insights).not.toHaveAttribute("data-controls-shown", "");

        finger = await Finger.down(page, x, y);
        await page.waitForTimeout(700);
        await finger.up();

        await expect(insights).toHaveAttribute("data-controls-shown", "");
        await expect(header).toHaveCSS("opacity", "1");
        await expect(header).toHaveCSS("pointer-events", "auto");

        // A tap inside keeps them; one outside the pane takes them away.
        finger = await Finger.down(page, x, y);
        await finger.up();
        await expect(insights).toHaveAttribute("data-controls-shown", "");

        const list = await pane(page, "list").boundingBox();
        finger = await Finger.down(page, (list?.x ?? 0) + 40, (list?.y ?? 0) + (list?.height ?? 0) - 40);
        await finger.up();
        await expect(insights).not.toHaveAttribute("data-controls-shown", "");
        await expect(header).toHaveCSS("opacity", "0");
    });

    test("a finger that moves is scrolling, not pressing", async ({ page }) => {
        landParcel("E2E parcel scrolled", -60);
        await useWorkspace(page, col("insights", "list"));

        const insights = pane(page, "insights");
        await expect(insights.locator("[data-insight-card]")).toHaveText(/E2E parcel scrolled/);

        const box = await insights.locator("[data-insight-card] p").first().boundingBox();
        const finger = await Finger.down(page, (box?.x ?? 0) + 20, (box?.y ?? 0) + 6);
        await finger.move(0, 40);
        await page.waitForTimeout(700);
        await finger.up();

        await expect(insights).not.toHaveAttribute("data-controls-shown", "");
    });
});

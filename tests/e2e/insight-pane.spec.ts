import { expect, type Page } from "@playwright/test";
import { test } from "./support/test";
import { TEST_USER, consoleCommand, consoleOutput } from "./support/config";
import { col, only, pane, row, useWorkspace, useWorkspaces } from "./support/workspace";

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

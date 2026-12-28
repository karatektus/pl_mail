import type { Locator, Page, Route } from "@playwright/test";
import { test, expect } from "./support/test";
import { BASE_URL, INBOX_SUBJECTS, TEST_USER, ajaxPost, login, mailRow, seed } from "./support/config";

/**
 * "Instant tabs" (#1302): a click on a tab shows the list the browser had
 * of it, and the list is brought up to date behind it.
 *
 * What the setting promises is a list on screen BEFORE the server has answered,
 * so the tests hold the server's answers back and look at the page meanwhile.
 * And what it must not do is show the reader's own actions undone, or a list
 * that belongs to another tab. Those are read off the page too, never off how
 * it is done: nothing here knows where the lists are kept.
 *
 * One conversation in each of four tabs, all unread but Primary's.
 */
const TAB = { primary: INBOX_SUBJECTS.read, social: INBOX_SUBJECTS.star, promotions: INBOX_SUBJECTS.archive, updates: INBOX_SUBJECTS.trash } as const;
type Tab = keyof typeof TAB;

const LIST = "**/mail/inbox*";
const link = (page: Page, tab: Tab): Locator => page.locator(`a[data-category-tab-link][href*='tab=${tab}']`);
const isListRequest = (route: Route): boolean => {
    const headers = route.request().headers();

    return "inbox-list-frame" === headers["turbo-frame"] || "inbox-list-frame" === headers["x-list-fragment"];
};

/** Holds back every list the server sends until the returned function is called. */
async function holdLists(page: Page): Promise<() => Promise<void>> {
    let release = (): void => {};
    const released = new Promise<void>((resolve) => { release = resolve; });

    const handler = async (route: Route): Promise<void> => {
        if (true === isListRequest(route)) {
            await released;
        }

        await route.continue().catch(() => {});
    };

    await page.route(LIST, handler);

    return async () => {
        release();
        await page.unroute(LIST, handler);
    };
}

async function setInstantTabs(page: Page, on: boolean): Promise<void> {
    await page.goto("/settings/categories");

    const choice = page.locator(`input[name="instantTabs"][value="${on ? "1" : "0"}"]`);

    if (false === await choice.isChecked()) {
        const saved = page.waitForResponse((response) => "POST" === response.request().method());

        await page.locator("label").filter({ has: choice }).click();
        await saved;
        await expect(page.locator(`input[name="instantTabs"][value="${on ? "1" : "0"}"]`)).toBeChecked();
    }
}

async function shows(page: Page, tab: Tab, timeout?: number): Promise<void> {
    await expect(mailRow(page, TAB[tab])).toBeVisible({ timeout });
    await expect(page.locator('a[data-category-tab-link][aria-current="page"]')).toHaveAttribute("href", new RegExp(`tab=${tab}`));
}

/** Opens the inbox and waits until the page has read the other tabs by itself. */
async function openAndSettle(page: Page): Promise<void> {
    const read = new Set<string>();
    const note = (response: { url(): string; request(): { headers(): Record<string, string> } }): void => {
        if ("prefetch" === response.request().headers()["x-sec-purpose"]) {
            read.add(new URL(response.url()).searchParams.get("tab") ?? "");
        }
    };

    page.on("response", note);
    await page.goto("/mail/inbox");
    await expect.poll(() => ["social", "promotions", "updates", "primary"].every((tab) => read.has(tab)), { timeout: 30_000 }).toBe(true);
    page.off("response", note);
    // The last one is kept once its body has arrived.
    await page.waitForTimeout(300);
}

test.beforeEach(async ({ page }) => {
    seed("seed-mail");
    await page.goto("/mail/inbox");

    for (const [tab, subject] of Object.entries(TAB)) {
        const id = Number((await mailRow(page, subject).getAttribute("id"))?.replace("thread_", ""));

        expect((await ajaxPost(page, "/status/bulk/category", { ids: [id], category: tab })).ok()).toBe(true);
    }
});

test.describe("with the setting on", () => {
    test.beforeEach(async ({ page }) => setInstantTabs(page, true));
    test.afterEach(async ({ page }) => {
        await page.unrouteAll({ behavior: "ignoreErrors" });
        await setInstantTabs(page, false);
    });

    test("a tab that was never opened is on screen before the server answers", async ({ page }) => {
        await openAndSettle(page);
        const release = await holdLists(page);

        for (const tab of ["social", "updates", "primary"] as const) {
            await link(page, tab).click();
            await shows(page, tab, 1000);
            expect(new URL(page.url()).searchParams.get("tab")).toBe(tab);
        }

        await expect(page.locator("#message-list")).toHaveCount(1);
        await release();
    });

    test("what changed meanwhile arrives a moment later", async ({ page }) => {
        await openAndSettle(page);

        // Moved out of Social by another device: the page was not told.
        const id = Number((await page.request.get("/mail/inbox?tab=social").then((r) => r.text())).match(/id="thread_(\d+)"/)?.[1]);
        const release = await holdLists(page);

        expect((await page.request.post("/status/bulk/category", {
            headers: { "X-CSRF-Token": (await page.locator('meta[name="csrf-token"]').getAttribute("content"))! },
            data: { ids: [id], category: "updates" },
        })).ok()).toBe(true);

        await link(page, "social").click();
        await shows(page, "social", 1000);

        await release();
        await expect(mailRow(page, TAB.social)).toHaveCount(0);
        await expect(page.locator('a[data-category-tab-link][aria-current="page"]')).toHaveAttribute("href", /tab=social/);
    });

    test("a conversation archived a moment ago is not shown again", async ({ page }) => {
        await openAndSettle(page);
        await link(page, "social").click();
        await shows(page, "social");

        const row = mailRow(page, TAB.social);

        await row.hover();
        await row.getByRole("button", { name: "Archive", exact: true }).first().click();
        await expect(row).toHaveCount(0);

        const seen = await page.evaluateHandle((subject) => {
            const found = { again: false };

            new MutationObserver(() => {
                found.again ||= document.querySelector("#message-list")?.textContent?.includes(subject) ?? false;
            }).observe(document.body, { childList: true, subtree: true });

            return found;
        }, TAB.social);

        await link(page, "primary").click();
        await shows(page, "primary");
        await link(page, "social").click();
        await expect(page.locator('a[data-category-tab-link][aria-current="page"]')).toHaveAttribute("href", /tab=social/);
        await page.waitForTimeout(1500);

        expect(await seen.evaluate((found) => found.again)).toBe(false);
    });

    test("a conversation read a moment ago is not unread again", async ({ page }) => {
        await openAndSettle(page);
        await link(page, "updates").click();
        await shows(page, "updates");
        await expect(mailRow(page, TAB.updates)).toHaveAttribute("data-unread", "true");

        const id = Number((await mailRow(page, TAB.updates).getAttribute("id"))?.replace("thread_", ""));

        // By the page itself, as its own buttons do.
        await page.evaluate(async (thread) => fetch(`/status/thread/${thread}/read`, {
            method: "POST",
            headers: { "Content-Type": "application/json", "X-CSRF-Token": document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')!.content },
            body: JSON.stringify({ read: true }),
        }), id);

        await link(page, "primary").click();
        await shows(page, "primary");
        await link(page, "updates").click();
        await shows(page, "updates");
        expect(await mailRow(page, TAB.updates).getAttribute("data-unread")).not.toBe("true");
    });

    test("of several quick clicks the last one stays", async ({ page }) => {
        await openAndSettle(page);

        for (const tab of ["social", "promotions", "primary", "updates"] as const) {
            await link(page, tab).click();
        }

        await shows(page, "updates");
        await page.waitForTimeout(1500);
        await shows(page, "updates");
        expect(new URL(page.url()).searchParams.get("tab")).toBe("updates");
    });

    test("nothing is read while the window is hidden", async ({ page }) => {
        await page.addInitScript(() => {
            Object.defineProperty(document, "hidden", { configurable: true, get: () => true });
        });

        let asked = 0;

        page.on("request", (request) => { asked += "prefetch" === request.headers()["x-sec-purpose"] ? 1 : 0; });
        await page.goto("/mail/inbox");
        await shows(page, "primary");
        await page.waitForTimeout(4000);

        expect(asked).toBe(0);
    });

    test("after signing out in another window, a kept list does not stay on screen", async ({ browser }) => {
        // A session of its own: the worker's has to outlive this test.
        const context = await browser.newContext({ baseURL: BASE_URL, storageState: { cookies: [], origins: [] } });
        const page    = await context.newPage();

        await login(page, TEST_USER.email, TEST_USER.password);
        await openAndSettle(page);

        const other = await context.newPage();

        await other.goto("/mail/inbox");
        await other.locator('form[action$="/logout"]').first().evaluate((form) => (form as HTMLFormElement).requestSubmit());
        await expect(other).toHaveURL(/\/login/);

        await link(page, "social").click();
        await expect(page).toHaveURL(/\/login/);

        await context.close();
    });
});

test.describe("with the setting off", () => {
    test("no list is read that nobody asked for", async ({ page }) => {
        let asked = 0;

        page.on("request", (request) => { asked += "prefetch" === request.headers()["x-sec-purpose"] ? 1 : 0; });
        await page.goto("/mail/inbox");
        await shows(page, "primary");
        await page.waitForTimeout(5000);

        expect(asked).toBe(0);
    });

    // Not the setting's doing: a refresh of the open list, still on its way
    // when another tab was clicked, put the old tab's rows into the new one.
    test("a refresh of the tab that was left does not land in the new one", async ({ page }) => {
        await page.goto("/mail/inbox?tab=primary");
        await shows(page, "primary");

        let release = (): void => {};
        const released = new Promise<void>((resolve) => { release = resolve; });
        const asked = page.waitForRequest((request) => undefined !== request.headers()["x-list-fragment"]);

        await page.route(LIST, async (route) => {
            if (undefined !== route.request().headers()["x-list-fragment"]) {
                await released;
            }

            await route.continue().catch(() => {});
        });

        await page.evaluate(() => document.querySelector('[data-controller~="mail--mail-pane"]')!
            .dispatchEvent(new CustomEvent("core--mercure:mail-changed", { detail: { sequence: Number.MAX_SAFE_INTEGER } })));
        await asked;
        await link(page, "social").click();
        await shows(page, "social");
        release();
        await page.waitForTimeout(1500);

        await shows(page, "social");
        await expect(mailRow(page, TAB.primary)).toHaveCount(0);
    });
});

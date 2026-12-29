import { test, expect, type Page } from "../support/test";
import { ajaxPost } from "../support/config";
import { INBOX_LINK } from "../support/sidebar";

/**
 * The sidebar has two ways of getting out of the way, and one button drives
 * both: below md it opens an overlay drawer, at md and up it collapses the
 * inline sidebar to an icon rail. The rail state lives in localStorage, so
 * these specs also cover it surviving a reload without a flash of the wide
 * sidebar.
 *
 * Runs authenticated as this worker's own user, signed in by the worker
 * fixture in support/test.ts.
 */

const DESKTOP = { width: 1280, height: 900 };
const MOBILE = { width: 420, height: 900 };

const toggle = (page: Page) =>
    page.getByRole("button", { name: /show or hide the sidebar/i });

const railed = (page: Page) =>
    page.evaluate(() =>
        document.documentElement.classList.contains("sidebar-rail"),
    );

test.beforeEach(async ({ page }) => {
    // The pill's geometry depends on the layout, which is persisted per user.
    const reset = await ajaxPost(page, "/settings/appearance/reset");
    expect(reset.ok()).toBe(true);

    // The rail is remembered per browser; start every test expanded.
    await page.goto("/mail/inbox");
    await page.evaluate(() => localStorage.removeItem("plmail:sidebarRail"));
});

test.describe("sidebar rail (desktop)", () => {
    test.use({ viewport: DESKTOP });

    test("collapses the sidebar to an icon rail and back", async ({ page }) => {
        await page.goto("/mail/inbox");

        const sidebar = page.locator("#sidebar");

        // The top-level Inbox row, not "any text reading Inbox in the
        // sidebar": an expanded account lists its own folders below, and one
        // of those is also called Inbox. Which account is expanded is a stored
        // preference that survives between tests, so a locator that matched
        // both was a strict-mode violation waiting for whichever spec ran
        // first to leave an account open.
        const inboxLabel = page
            .locator(INBOX_LINK)
            .getByText("Inbox", { exact: true });

        await expect(sidebar).toBeVisible();
        await expect(inboxLabel).toBeVisible();

        await toggle(page).click();

        // The icon survives, the label does not.
        await expect(inboxLabel).toBeHidden();
        await expect(sidebar.locator("i.sym-inbox")).toBeVisible();
        await expect(sidebar).toHaveCSS("width", "56px");

        await toggle(page).click();
        await expect(inboxLabel).toBeVisible();
    });

    test("remembers the collapsed state across a reload", async ({ page }) => {
        await page.goto("/mail/inbox");
        await toggle(page).click();
        expect(await railed(page)).toBe(true);

        await page.reload();

        // Applied by the head script, so it is already on the element the
        // first time anything renders — no flash of the wide sidebar.
        expect(await railed(page)).toBe(true);
        await expect(page.locator("#sidebar")).toHaveCSS("width", "56px");
    });

    test("keeps the collapsed state across the settings and inbox shells", async ({
        page,
    }) => {
        await page.goto("/mail/inbox");
        await toggle(page).click();

        await page.goto("/settings");
        await expect(page.locator("#sidebar")).toHaveCSS("width", "56px");

        await page.goto("/mail/inbox");
        await expect(page.locator("#sidebar")).toHaveCSS("width", "56px");
    });

    test("keeps the compose button wider than it is tall when collapsed", async ({
        page,
    }) => {
        await page.goto("/mail/inbox");
        await toggle(page).click();

        const compose = page.locator("#sidebar .compose-link");
        const box = await compose.boundingBox();

        expect(box).not.toBeNull();
        expect(box!.width).toBeGreaterThanOrEqual(box!.height);
    });

    test("runs the active row's highlight to the window edge under the flat layout", async ({
        page,
    }) => {
        await page.goto("/mail/inbox");

        const active = page.locator("#sidebar .nav-item.is-active");
        await expect(active).toHaveCount(1);

        const box = await active.boundingBox();

        // Flat puts the sidebar against the window, so the pill reaches it too
        // — only the sidebar's own (transparent) 1px border sits in between.
        expect(box!.x).toBeLessThanOrEqual(1);

        // …and it is capped on the right rather than squared off.
        await expect(active).toHaveCSS("border-top-right-radius", "9999px");
    });

    test("gives a hovered row the same shape as the active one", async ({
        page,
    }) => {
        await page.goto("/mail/inbox");

        // Any row but the active one, so the two states can't be confused.
        const hovered = page.locator("#sidebar .nav-item").nth(1);
        const active = page.locator("#sidebar .nav-item.is-active");

        await hovered.hover();

        // A clipped name anywhere in the sidebar (other specs leave long
        // labels on this worker's user) makes the hover lean the sidebar out,
        // over 160ms. Read mid-way, the hovered row and the active one, read a
        // moment later, are two different widths of the same sidebar. Wait
        // for it to stop moving.
        const sidebar = page.locator("#sidebar");
        let last = -1;
        await expect
            .poll(async () => {
                const now = (await sidebar.boundingBox())!.width;
                const settled = now === last;
                last = now;

                return settled;
            })
            .toBe(true);

        const hoveredBox = await hovered.boundingBox();
        const activeBox = await active.boundingBox();

        expect(hoveredBox!.x).toBeCloseTo(activeBox!.x, 0);
        expect(hoveredBox!.width).toBeCloseTo(activeBox!.width, 0);
        await expect(hovered).toHaveCSS("border-top-right-radius", "9999px");
    });
});

test.describe("sidebar drawer (mobile)", () => {
    test.use({ viewport: MOBILE });

    test("opens the overlay drawer instead of the rail", async ({ page }) => {
        await page.goto("/mail/inbox");

        // The drawer is parked off-screen by a transform rather than hidden,
        // so its position is what says whether it is open.
        const drawer = page.locator('[data-ui--sidebar-drawer-target="drawer"]');
        const backdrop = page.locator('[data-ui--sidebar-drawer-target="backdrop"]');

        await expect(drawer).toHaveClass(/-translate-x-full/);

        await toggle(page).click();

        await expect(drawer).toHaveClass(/translate-x-0/);
        await expect(backdrop).toHaveClass(/opacity-100/);
        await expect(page.locator("#sidebar-drawer-inner")).toBeInViewport();

        // The rail is a desktop affordance and must stay out of it.
        expect(await railed(page)).toBe(false);

        await page.keyboard.press("Escape");
        await expect(drawer).toHaveClass(/-translate-x-full/);
    });
});

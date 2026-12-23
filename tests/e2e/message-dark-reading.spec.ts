import { test, expect } from "./support/test";
import { ajaxPost, mailRow, seed } from "./support/config";
import { settled } from "./support/motion";
import type { Page } from "@playwright/test";

/**
 * The dark reading pane (#230): in a dark theme the sheet is dark too, and
 * each message is adapted to it inside its sandboxed frame — restyled when it
 * brought no colours, inverted when it did — with "Show as sent" above it.
 *
 * What is asserted is what the frame decided (data-plmail-render on its root)
 * and what that paints, measured in the frame: the decision is the part
 * nothing else can check, and the paint is the claim.
 */

/** Kept in sync with App\Command\Test\SeedRenderingCommand. */
const QUOTED = "E2E Quoted Reply";
const TABLE = "E2E Commit Table";
const REMOTE = "E2E Remote Images";

const WHITE = "rgb(255, 255, 255)";

async function appearance(page: Page, values: Record<string, string>): Promise<void> {
    const response = await ajaxPost(page, "/settings/appearance", values);
    expect(response.ok()).toBe(true);
}

async function open(page: Page, subject: string) {
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, subject).click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const host = page.locator("[data-controller='mail--message-frame']").first();
    const frame = host.locator("[data-mail--message-frame-target='frame']").contentFrame();

    return { host, frame, toggle: host.getByTestId("dark-reading-toggle") };
}

test.beforeEach(async ({ page }) => {
    seed("seed-mail", "seed-rendering");
    await appearance(page, { theme: "dark", darkReading: "1" });
});

test.afterEach(async ({ page }) => {
    // The rest of the suite reads the same account, on its default theme.
    await ajaxPost(page, "/settings/appearance/reset").catch(() => {});
});

test("a mail with no colours of its own is drawn in the theme's ink", async ({ page }) => {
    const { frame, toggle } = await open(page, QUOTED);

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "restyled");
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-dark", "on");

    // Light ink on a dark sheet: the reply text is brighter than its page.
    const [ink, sheet] = await frame.locator("body").evaluate((body) => [
        getComputedStyle(body).color,
        getComputedStyle(document.documentElement).backgroundColor,
    ]);
    expect(luminance(ink)).toBeGreaterThan(0.5);
    expect(luminance(sheet)).toBeLessThan(0.1);

    await expect(toggle).toBeVisible();
    await expect(toggle).toHaveText(/Show as sent/);
});

test("the sender's page colour gives way to the theme's sheet", async ({ page }) => {
    const { frame } = await open(page, TABLE);

    // The table only has hairlines, and the cream page is the server's
    // wrapper rather than the sender's palette: restyled, page transparent.
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "restyled");
    await expect(frame.locator("[data-plmail-page]")).toHaveCSS("background-color", "rgba(0, 0, 0, 0)");
});

test("a mail with a palette of its own is inverted, and a blocked background does not invert its text back", async ({ page }) => {
    const { frame } = await open(page, REMOTE);

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "inverted");
    await expect(frame.locator("body")).toHaveCSS("filter", /invert\(1\)/);

    // The digest sits in a box whose remote background is blocked, which
    // leaves `background-image: none` on it. That is no picture, so the box
    // is not turned back, and nor is the heading in it.
    await expect(frame.locator("[data-plmail-style]").first()).toHaveCSS("filter", "none");
    await expect(frame.locator("h2")).toHaveCSS("filter", "none");
});

test("Show as sent puts the mail on white, and Show dark brings it back", async ({ page }) => {
    const { frame, toggle } = await open(page, QUOTED);

    await toggle.click();

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    await expect(frame.locator("body")).toHaveCSS("background-color", WHITE);
    await expect(toggle).toHaveText(/Show dark/);
    await expect(toggle).toHaveAttribute("aria-pressed", "true");

    await toggle.click();

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "restyled");
    await expect(toggle).toHaveText(/Show as sent/);
});

for (const width of [1280, 390]) {
    test(`Show as sent moves beside the date of a scrolled mail, ${width}px wide`, async ({ page }) => {
        await page.setViewportSize({ width, height: 420 });

        const { host, frame, toggle } = await open(page, TABLE);

        await expect(toggle).toBeVisible();

        // Long enough to scroll whatever the seeded mail's height is.
        await frame.locator("body").evaluate((body) => {
            const filler = document.createElement("div");
            filler.style.height = "3000px";
            body.append(filler);
        });
        await expect.poll(async () => (await host.boundingBox())!.height).toBeGreaterThan(2500);

        const head = page.locator("[data-message-view]", { has: host }).locator("[data-message-head]");
        const beside = head.getByRole("button", { name: "Show as sent" });

        await expect(beside).toBeHidden();

        const scrollTo = (top: number) => host.evaluate((element, y) => {
            let scroller = element.parentElement!;

            while (!/auto|scroll/.test(getComputedStyle(scroller).overflowY) || scroller.scrollHeight <= scroller.clientHeight) {
                scroller = scroller.parentElement!;
            }

            scroller.scrollTop = y;
        }, top);

        await scrollTo(1200);

        await expect(beside).toBeVisible();

        // On the date's line, not on one of its own.
        const link = (await beside.boundingBox())!;
        const date = (await head.locator(".thread-message-date").boundingBox())!;
        expect(Math.abs(link.y + link.height / 2 - (date.y + date.height / 2))).toBeLessThan(3);

        await beside.click();
        await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
        await head.getByRole("button", { name: "Show dark" }).click();
        await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "restyled");

        // Back at the top there is one again, above the mail.
        await scrollTo(0);
        await expect(beside).toBeHidden();
        await expect(toggle).toBeVisible();
    });
}

test("Show as sent on one message is kept for that message, and Show dark undoes it", async ({ page }) => {
    let { host, frame, toggle } = await open(page, QUOTED);

    let kept = page.waitForResponse((response) => response.url().includes("/mail/as-sent/message/"));
    await toggle.click();
    expect((await kept).status()).toBe(204);

    ({ host, frame, toggle } = await open(page, QUOTED));

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    await expect(toggle).toHaveText(/Show dark/);
    // One message, not the sender: the menu offers Always, not Stop.
    await expect(host.getByTestId("dark-reading-forget")).toHaveCount(0);

    kept = page.waitForResponse((response) => response.url().includes("/mail/as-sent/message/"));
    await toggle.click();
    expect((await kept).status()).toBe(204);

    ({ frame } = await open(page, QUOTED));
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "restyled");
});

test("Always show as sent keeps the sender on white from the start, and Stop brings it back", async ({ page }) => {
    // The commit table's sender only, so no other test's message starts as sent.
    let { host, frame, toggle } = await open(page, TABLE);
    const html = () => frame.locator("html");
    const kept = () => page.waitForResponse((response) => response.url().includes("/mail/as-sent/message/"));

    // The row is the one link; the standing choices wait in its menu.
    await expect(host.getByTestId("dark-reading-always")).toBeHidden();
    await host.getByTestId("dark-reading-more").click();
    await expect(host.getByTestId("dark-reading-always")).toContainText("commits@e2e.test");
    await host.getByTestId("dark-reading-always").click();
    await expect(html()).toHaveAttribute("data-plmail-render", "original");

    ({ host, frame, toggle } = await open(page, TABLE));
    await expect(html()).toHaveAttribute("data-plmail-render", "original");
    await expect(frame.locator("body")).toHaveCSS("background-color", WHITE);
    await expect(toggle).toHaveText(/Show dark/);

    // Show dark turns this one message, and is kept although the sender is listed.
    let answer = kept();
    await toggle.click();
    expect((await answer).status()).toBe(204);
    ({ host, frame, toggle } = await open(page, TABLE));
    await expect(html()).toHaveAttribute("data-plmail-render", "restyled");

    // Stop turns the message being read, also after Show as sent on it.
    answer = kept();
    await toggle.click();
    expect((await answer).status()).toBe(204);
    await expect(html()).toHaveAttribute("data-plmail-render", "original");
    await host.getByTestId("dark-reading-more").click();
    await host.getByTestId("dark-reading-forget").click();
    await expect(host.getByTestId("dark-reading-forget")).toHaveCount(0);
    await expect(html()).toHaveAttribute("data-plmail-render", "restyled");

    ({ frame } = await open(page, TABLE));
    await expect(html()).toHaveAttribute("data-plmail-render", "restyled");
});

test("switched off, a dark theme reads mail on the light sheet as before", async ({ page }) => {
    await appearance(page, { darkReading: "0" });

    const { frame, toggle } = await open(page, REMOTE);

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    await expect(frame.locator("html")).not.toHaveAttribute("data-plmail-dark", /.*/);
    await expect(frame.locator("body")).toHaveCSS("filter", "none");
    await expect(toggle).toBeHidden();
});

test("a light theme never touches a mail", async ({ page }) => {
    await appearance(page, { theme: "paper" });

    const { frame, toggle } = await open(page, REMOTE);

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    await expect(toggle).toBeHidden();
});

/** WCAG relative luminance of a computed `rgb(…)` / `rgba(…)` colour. */
function luminance(colour: string): number {
    const [r, g, b] = (colour.match(/[\d.]+/g) ?? ["0", "0", "0"]).slice(0, 3).map((part) => {
        const c = Number(part) / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

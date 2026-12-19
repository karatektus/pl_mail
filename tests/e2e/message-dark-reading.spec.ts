import { test, expect } from "./support/test";
import { ajaxPost, mailRow, seed } from "./support/config";
import { settled } from "./support/motion";
import type { Page } from "@playwright/test";

/**
 * The dark reading pane (#230): in a dark theme the sheet is dark too, and
 * each message is adapted to it inside its sandboxed frame — restyled when it
 * brought no colours, redrawn colour by colour when it did — with "Show as sent" above it.
 *
 * What is asserted is what the frame decided (data-plmail-render on its root)
 * and what that paints, measured in the frame: the decision is the part
 * nothing else can check, and the paint is the claim.
 */

/** Kept in sync with App\Command\Test\SeedRenderingCommand. */
const QUOTED = "E2E Quoted Reply";
const TABLE = "E2E Commit Table";
const REMOTE = "E2E Remote Images";
const DESIGNED = "E2E Designed Newsletter";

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

test("a mail with a palette of its own is redrawn colour by colour, with nothing filtered", async ({ page }) => {
    const { frame } = await open(page, REMOTE);

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "remapped");
    await expect(frame.locator("body")).toHaveCSS("filter", "none");
    await expect(frame.locator("img").first()).toHaveCSS("filter", "none");

    // Every line of text reads on whatever is painted under it.
    const pairs = await frame.locator("body").evaluate((body) => {
        const painted = (element: Element | null): string => {
            for (; element; element = element.parentElement) {
                const colour = getComputedStyle(element).backgroundColor;
                if (!/, 0\)$/.test(colour)) { return colour; }
            }
            return "rgb(255, 255, 255)";
        };

        return [...body.querySelectorAll("*")]
            .filter((element) => element.nodeName !== "SCRIPT" && element.getClientRects().length > 0)
            .filter((element) => [...element.childNodes].some((node) => node.nodeType === 3 && node.textContent!.trim() !== ""))
            .map((element) => [getComputedStyle(element).color, painted(element)]);
    });
    expect(pairs.length).toBeGreaterThan(0);

    for (const [ink, paper] of pairs) {
        expect(contrast(ink, paper), `${ink} on ${paper}`).toBeGreaterThan(4.45);
    }
});

for (const theme of ["dark", "nord", "dusk"]) {
    test(`a newsletter's page is the ${theme} sheet, and its brand colours stay its own`, async ({ page }) => {
        await appearance(page, { theme, darkReading: "1" });
        const { frame } = await open(page, DESIGNED);
        const html = frame.locator("html");

        await expect(html).toHaveAttribute("data-plmail-render", "remapped");
        const sheet = await html.evaluate((root) => getComputedStyle(root).backgroundColor);
        const painted = (text: string) => frame.getByText(text, { exact: true });

        // The off-white page is the sheet, and the white card stands off it as
        // slightly as it was sent: white on #f0f0f0 is 1.14:1.
        await expect(frame.locator("body > div").first()).toHaveCSS("background-color", sheet);
        const card = await frame.locator("body > div > div").first().evaluate((element) => getComputedStyle(element).backgroundColor);
        expect(luminance(card)).toBeGreaterThan(luminance(sheet));
        expect(contrast(card, sheet)).toBeGreaterThan(1.1);
        expect(contrast(card, sheet)).toBeLessThan(1.2);

        await expect(painted("Brand button")).toHaveCSS("background-color", "rgb(255, 229, 40)");
        await expect(painted("Brand button")).toHaveCSS("color", "rgb(0, 0, 0)");
        await expect(painted("Dark footer")).toHaveCSS("background-color", "rgb(34, 34, 34)");

        const box = await painted("Tinted box").evaluate((element) => getComputedStyle(element).backgroundColor);
        expect(box).not.toBe(sheet);
        expect(luminance(box)).toBeLessThan(0.1);

        for (const text of ["a brand link", "Small print", "Tinted box", "Pastel box", "Fading text"]) {
            const [ink, paper] = await painted(text).evaluate((element, fallback) => {
                const own = getComputedStyle(element);
                return [own.color, /, 0\)$/.test(own.backgroundColor) ? fallback : own.backgroundColor];
            }, card);
            expect(contrast(ink, paper), text).toBeGreaterThan(4.45);
        }

        // What the sender hid stays hidden.
        const hidden = await painted("Hidden preheader").evaluate((element) => getComputedStyle(element).color);
        expect(contrast(hidden, card)).toBeLessThan(1.1);
    });
}

test("Show as sent gives a redrawn mail its own colours back, and Show dark redraws it the same", async ({ page }) => {
    const { frame, toggle } = await open(page, DESIGNED);
    const colours = () => frame.locator("body").evaluate((body) =>
        [...body.querySelectorAll("*")].map((element) => {
            const style = getComputedStyle(element);
            return `${style.color} ${style.backgroundColor} ${style.borderTopColor}`;
        }));

    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "remapped");
    const redrawn = await colours();

    await toggle.click();
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    expect(await frame.locator("[style*='!important']").count()).toBe(0);
    expect(await colours()).not.toEqual(redrawn);

    await toggle.click();
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "remapped");
    expect(await colours()).toEqual(redrawn);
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

/** WCAG contrast between two opaque computed colours. */
function contrast(one: string, other: string): number {
    const [low, high] = [luminance(one), luminance(other)].sort((a, b) => a - b);
    return (high + 0.05) / (low + 0.05);
}

/** WCAG relative luminance of a computed `rgb(…)` / `rgba(…)` colour. */
function luminance(colour: string): number {
    const [r, g, b] = (colour.match(/[\d.]+/g) ?? ["0", "0", "0"]).slice(0, 3).map((part) => {
        const c = Number(part) / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

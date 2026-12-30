import { test, expect } from "../support/test";
import { ajaxPost } from "../support/config";

/**
 * Settings → Custom CSS (#1304), in a browser: the CSS arrives and leaves with
 * Turbo's page changes, and what "Copy for AI" copies says nothing about the
 * person copying it.
 */

const SIDEBAR = "#sidebar";
const color = (el: Element) => getComputedStyle(el).outlineColor;

test.afterEach(async ({ page }) => {
    await page.goto("/settings/custom-css");
    await ajaxPost(page, "/settings/custom-css/save", { css: "" });
});

test("the CSS is worn everywhere but on its own page", async ({ page }) => {
    await page.goto("/settings/custom-css");
    await page.locator("#custom-css").fill(`${SIDEBAR} { outline: 1px solid rgb(1, 2, 3); }`);
    await page.locator('[data-action="settings--custom-css#save"]').click();
    await expect(page.locator("#toast-region [data-toast-message]")).toBeVisible();

    await page.locator(`${SIDEBAR} a[href$="/mail/starred"]`).first().click();
    await page.waitForURL(/\/mail\/starred/);
    await expect.poll(() => page.locator(SIDEBAR).evaluate(color)).toBe("rgb(1, 2, 3)");

    // Back in history: a page Turbo kept must not bring the CSS with it.
    await page.goBack();
    await page.waitForURL(/\/settings\/custom-css/);
    await expect.poll(() => page.locator(SIDEBAR).evaluate(color)).not.toBe("rgb(1, 2, 3)");
});

test("CSS that loads something is refused beside the field", async ({ page }) => {
    await page.goto("/settings/custom-css");
    await page.locator("#custom-css").fill("a { background: url(https://example.org/x.png); }");
    await page.locator('[data-action="settings--custom-css#save"]').click();

    await expect(page.locator("#custom-css-error")).toBeVisible();
    await expect(page.locator("#custom-css")).toHaveValue(/example\.org/);
});

test("the text for an AI has the structure and nothing of the reader's", async ({ page }) => {
    await page.goto("/settings/custom-css");
    await page.locator("#custom-css").fill("a { color: green; }");

    // No clipboard, as on a plain-http server: the text is shown instead.
    await page.evaluate(() => {
        Object.defineProperty(navigator, "clipboard", { value: undefined });
    });
    await page.locator('[data-action="settings--custom-css#copyForAi"]').click();

    const brief = page.locator("#custom-css-brief");
    await expect(brief).toBeVisible();

    const text = await brief.inputValue();
    expect(text).toContain("data-swipe-content");
    expect(text).toContain("--rgb-ink:");
    expect(text).toContain("a { color: green; }");
    expect(text).not.toMatch(/[\w.+-]+@[\w-]+\.\w+/);

    const said = await page.locator(SIDEBAR).evaluate((el) =>
        [...el.querySelectorAll("a, summary, button")].map((item) => (item.textContent ?? "").trim()).filter((item) => item.length > 5),
    );
    const markup = text.slice(text.indexOf("The inbox page"), text.indexOf("The current CSS"));
    expect(said.length).toBeGreaterThan(0);

    for (const words of said) {
        expect(markup).not.toContain(`>${words}`);
    }
});

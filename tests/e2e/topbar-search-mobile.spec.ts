import { test, expect, type Page } from "./support/test";
import { seed } from "./support/config";

/**
 * The search box on a phone, and the zoom that used to come with tapping it.
 *
 * Two faults, reported together, and they meet in this file because they met on
 * the same control:
 *
 *   • The field had about 120px of topbar to live in below md — too narrow to
 *     read a query back in, and the first thing a thumb met on the way to
 *     anything else. It is a button now, and the field drops out from under the
 *     topbar when the button asks for it.
 *
 *   • Tapping it zoomed the whole page in, and did not zoom back out. iOS does
 *     that to any focused control whose COMPUTED font-size is under 16px. That
 *     was first answered by forcing every field to 16px on a phone; since #885
 *     iOS gets `maximum-scale=1` in the viewport tag instead (see
 *     _layout/app.html.twig), and fields keep their designed size. The tests at
 *     the bottom check the tag, for iOS and for everything else.
 */

const toggle = '[data-ui--mobile-search-target="toggle"]';
const shell = "#search-shell";
const field = 'input[name="q"]';

test.beforeAll(() => {
    seed("seed-mail");
});

test.describe("the search box on a phone", () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test("is a button, with the field off the row until it is asked for", async ({ page }) => {
        await page.goto("/mail/inbox");

        await expect(page.locator(toggle)).toBeVisible();
        await expect(page.locator(shell)).toBeHidden();
    });

    /**
     * Focused in the same gesture that opened it. iOS raises the keyboard only
     * for a focus() inside the gesture that asked for it — deferred to a frame
     * or a transition callback, the field opens and waits to be tapped again.
     */
    test("opens the field and puts the cursor in it", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.locator(toggle).click();

        await expect(page.locator(shell)).toBeVisible();
        await expect(page.locator(field)).toBeFocused();
    });

    test("says whether it is open, by state and by name", async ({ page }) => {
        await page.goto("/mail/inbox");

        const button = page.locator(toggle);
        await expect(button).toHaveAttribute("aria-expanded", "false");
        await expect(button).toHaveAccessibleName("Search mail");

        await button.click();

        await expect(button).toHaveAttribute("aria-expanded", "true");
        // The name follows: "Search" on a button that closes the search is a
        // lie the icon cannot correct.
        await expect(button).toHaveAccessibleName("Close search");
    });

    /**
     * The header is laid out against `--pane-header-h` and the shell is built
     * on it, so the panel hangs UNDER the topbar rather than growing it. If
     * this ever fails, the whole app has shifted down by 58px.
     */
    test("hangs under the topbar without making it taller", async ({ page }) => {
        await page.goto("/mail/inbox");

        const header = page.locator("header").first();
        const before = (await header.boundingBox())!;

        await page.locator(toggle).click();

        const after = (await header.boundingBox())!;
        const panel = (await page.locator(shell).boundingBox())!;

        expect(after.height).toBe(before.height);
        expect(panel.y).toBeGreaterThanOrEqual(after.y + after.height - 1);
        // Full width of the topbar, not a corner of it.
        expect(panel.width).toBeGreaterThan(after.width - 4);
    });

    /**
     * The strip is opaque and runs to both screen edges, so it reads as part of
     * the topbar rather than as a card floating over the list. `left: 0` would
     * be the header's padding box — and the header is inset twice, by the
     * shell's gutter and by its own padding — so the list showed down either
     * side of it.
     */
    test("runs its background to both screen edges, with the field inset", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.locator(toggle).click();

        const panel = (await page.locator(shell).boundingBox())!;
        const input = (await page.locator(field).boundingBox())!;
        const viewport = page.viewportSize()!;

        expect(panel.x).toBeLessThanOrEqual(0);
        expect(panel.width).toBeGreaterThanOrEqual(viewport.width);

        // Opaque: the list scrolls under this.
        const alpha = await page
            .locator(shell)
            .evaluate((el) => getComputedStyle(el).backgroundColor);
        expect(alpha).not.toContain("rgba(0, 0, 0, 0)");

        // The field keeps its margin even though the background does not.
        expect(input.x).toBeGreaterThan(8);
        expect(input.x + input.width).toBeLessThan(viewport.width - 8);
    });

    test("closes on a tap outside it", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.locator(toggle).click();
        await expect(page.locator(shell)).toBeVisible();

        // Well below the panel, which overlays the top of the list — a tap
        // inside it is not "outside".
        await page.locator("#message-list").click({ position: { x: 20, y: 260 } });

        await expect(page.locator(shell)).toBeHidden();
    });

    /**
     * mail--search already spends two Escapes: the first takes the suggestion
     * list down, the second clears the box. Putting the panel away is the third
     * rung, and it must not swallow the two below it — a half-typed query is
     * not worth losing to a press aimed at the list on top of it.
     */
    test("spends Escape one rung at a time", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.locator(toggle).click();
        await page.locator(field).pressSequentially("E2E", { delay: 50 });

        const dropdown = page.locator('[data-mail--search-target="dropdown"]');
        await expect(dropdown).toBeVisible();

        // One: the list.
        await page.locator(field).press("Escape");
        await expect(dropdown).toBeHidden();
        await expect(page.locator(shell)).toBeVisible();
        await expect(page.locator(field)).toHaveValue("E2E");

        // Two: the query.
        await page.locator(field).press("Escape");
        await expect(page.locator(field)).toHaveValue("");
        await expect(page.locator(shell)).toBeVisible();

        // Three: the panel.
        await page.keyboard.press("Escape");
        await expect(page.locator(shell)).toBeHidden();
    });

    /**
     * The Escape ladder defers to mail--search only while the FIELD holds the
     * focus, because both of the rungs it defers to are spent by the field.
     * Tab into the open dropdown and `aria-expanded` stays "true" for good —
     * mail--search writes it from handlers bound to the input, which no longer
     * has the key — so a gate that read it unconditionally killed Escape from
     * that moment on and left the panel over the message list.
     */
    test("still closes on Escape after the focus has moved into the list", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.locator(toggle).click();
        await page.locator(field).pressSequentially("E2E", { delay: 50 });
        await expect(page.locator('[data-mail--search-target="dropdown"]')).toBeVisible();

        await page.locator(field).press("Tab");
        await expect(page.locator(field)).not.toBeFocused();

        await page.keyboard.press("Escape");

        await expect(page.locator(shell)).toBeHidden();
    });

    test("still searches", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.locator(toggle).click();
        await page.locator(field).fill("E2E Star Me");
        await page.locator(field).press("Enter");

        await expect(page).toHaveURL(/[?&]q=/);
    });
});

/**
 * Every boundary in this feature is 48rem, and that is load-bearing rather than
 * tidy. The button's visibility, the shell's positioning context and the row's
 * alignment are Tailwind `md:` variants — compiled to `(width < 48rem)` — while
 * the panel's geometry is a hand-written rule in app.css. rem in a media query
 * answers to the browser's default-font-size PREFERENCE, not to
 * `html { font-size }`, so a px spelling of the panel rule drifts away from the
 * other three the moment somebody changes that preference. And `html` is pinned
 * to 16px by the appearance scale, so the page still renders at a normal size:
 * there is no visual cue that a font preference is what broke it.
 */
test.describe("the search survives a browser font preference", () => {
    /** Chrome's own setting, which moves every rem media query in the app. */
    async function setDefaultFontSize(page: Page, px: number) {
        const cdp = await page.context().newCDPSession(page);
        await cdp.send("Page.setFontSizes", { fontSizes: { standard: px, fixed: px } });
    }

    /** How many ways into search are on screen: the button, the field, or both. */
    async function entryPoints(page: Page) {
        return {
            button: await page.locator(toggle).isVisible(),
            field: await page.locator(field).isVisible(),
            shellPosition: await page
                .locator(shell)
                .evaluate((el) => getComputedStyle(el).position),
        };
    }

    /**
     * 12px puts `md:` at 576px. With the panel rule in px it was still waiting
     * for 768px, so from 576 to 768 the button was hidden AND the panel was
     * hidden — and there is no other way to reach mail search in the app. It
     * was simply gone.
     */
    test("small default font: there is still a way in at 600px", async ({ page }) => {
        await page.setViewportSize({ width: 600, height: 800 });
        await setDefaultFontSize(page, 12);
        await page.goto("/mail/inbox");

        const seen = await entryPoints(page);

        expect(seen.button || seen.field).toBe(true);
    });

    /**
     * 20px puts `md:` at 960px. At 800px the button and the inline field both
     * rendered, the button was a no-op that still announced itself expanded,
     * and `md:relative` did not match — so the shell computed `static` and the
     * suggestions dropdown anchored to <header> and painted across the topbar.
     */
    test("large default font: exactly one way in at 800px, and the dropdown stays anchored", async ({ page }) => {
        await page.setViewportSize({ width: 800, height: 800 });
        await setDefaultFontSize(page, 20);
        await page.goto("/mail/inbox");

        const seen = await entryPoints(page);

        expect(seen.button && seen.field).toBe(false);
        expect(seen.button || seen.field).toBe(true);
        // Whichever shape it is in, the dropdown has something to hang off
        // other than the whole topbar.
        expect(seen.shellPosition).not.toBe("static");
    });
});

test.describe("the search box on a desktop", () => {
    test.use({ viewport: { width: 1280, height: 800 } });

    test("is still a field in the topbar row, with no button in the way", async ({ page }) => {
        await page.goto("/mail/inbox");

        await expect(page.locator(shell)).toBeVisible();
        await expect(page.locator(field)).toBeVisible();
        await expect(page.locator(toggle)).toBeHidden();

        // In the row, not hanging under it.
        const header = (await page.locator("header").first().boundingBox())!;
        const box = (await page.locator(shell).boundingBox())!;

        expect(box.y).toBeGreaterThanOrEqual(header.y);
        expect(box.y + box.height).toBeLessThanOrEqual(header.y + header.height);
    });
});

/**
 * iOS zooms the page into any focused field under 16px and leaves it there.
 * Since #885 the answer is `maximum-scale=1` in the viewport tag on iOS only:
 * Safari ignores the limit for the reader's own pinch, so all it stops there is
 * the focus zoom. Every other browser obeys it to the letter and would lose
 * pinch-zoom (WCAG 1.4.4), so it must stay out of their tag.
 *
 * Chromium cannot be iOS, so the iOS case answers the two questions the script
 * asks (`-webkit-touch-callout` and `pointer: coarse`) the way an iPhone does.
 * The Turbo visit matters: Turbo swaps the tag for the next page's on every
 * visit, and the keyword has to be put back each time.
 */
test.describe("the viewport tag and the iOS focus zoom", () => {
    test.use({ viewport: { width: 390, height: 844 } });

    const viewport = (page: Page) =>
        page.locator('meta[name="viewport"]').getAttribute("content");

    test("other browsers keep pinch-zoom", async ({ page }) => {
        await page.goto("/mail/inbox");

        expect(await viewport(page)).not.toContain("maximum-scale");
    });

    test("iOS stops the focus zoom, across Turbo visits", async ({ page }) => {
        await page.addInitScript(() => {
            const supports = CSS.supports.bind(CSS) as (property: string, value?: string) => boolean;
            const fakeSupports = (property: string, value?: string): boolean =>
                property === "-webkit-touch-callout" || supports(property, value);
            CSS.supports = fakeSupports as typeof CSS.supports;

            const media = window.matchMedia.bind(window);
            window.matchMedia = (query: string): MediaQueryList => {
                const list = media(query);
                return query === "(pointer: coarse)"
                    ? Object.create(list, { matches: { value: true } })
                    : list;
            };
        });

        await page.goto("/mail/inbox");
        expect(await viewport(page)).toContain("maximum-scale=1");

        await page.evaluate(() =>
            (window as unknown as { Turbo: { visit(u: string): void } }).Turbo.visit("/settings"),
        );
        await expect(page).toHaveURL(/\/settings/);
        await expect.poll(() => viewport(page)).toContain("maximum-scale=1");
        expect((await viewport(page))!.match(/maximum-scale/g)).toHaveLength(1);
    });
});

/**
 * An iPhone in landscape is 812 to 932 CSS pixels — above md, so the search
 * there is the topbar field, and turning the phone upright crosses into the
 * panel layout. Mid-query that used to mean the element being typed into was
 * handed `display: none`: focus fell to <body>, the keyboard dropped, and
 * nothing said why.
 */
test.describe("turning the phone upright mid-search", () => {
    test.use({ viewport: { width: 844, height: 390 } });

    test("carries the query into the panel instead of hiding it", async ({ page }) => {
        await page.goto("/mail/inbox");

        // Landscape is above md: the field is in the row, no button.
        await expect(page.locator(field)).toBeVisible();
        await page.locator(field).fill("E2E Star");

        await page.setViewportSize({ width: 390, height: 844 });

        await expect(page.locator(shell)).toBeVisible();
        await expect(page.locator(field)).toHaveValue("E2E Star");
        await expect(page.locator(toggle)).toHaveAttribute("aria-expanded", "true");
    });

    test("leaves the panel shut when nothing was being typed", async ({ page }) => {
        await page.goto("/mail/inbox");
        await page.setViewportSize({ width: 390, height: 844 });

        await expect(page.locator(shell)).toBeHidden();
        await expect(page.locator(toggle)).toHaveAttribute("aria-expanded", "false");
    });
});

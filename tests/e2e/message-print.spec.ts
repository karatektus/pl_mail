import { test, expect } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";
import { settled } from "./support/motion";

/**
 * Print, in a message's menu, opens a page that asks the browser to print.
 *
 * It did not, from the day the frame script moved from a nonce to a hash: the
 * print page still asked for that nonce, so its one script was refused and the
 * reader was left on a page that did nothing. Two policies govern that script,
 * the response header's and the page's own <meta>, and only a browser applies
 * both. The header's is Report-Only in this stack, where a refusal raises
 * `securitypolicyviolation` without blocking, so the violations are asserted as
 * well as the call.
 */
type PrintProbe = { __prints: number; __csp: string[] };

test.beforeEach(() => {
    seed("seed-mail");
});

test("Print opens the print dialog, and the page runs no other script", async ({ page }) => {
    // On the context, so the tab the menu opens has it before its first script.
    // The real window.print() would block the page on a dialog nobody closes.
    await page.context().addInitScript(() => {
        const probe = window as never as PrintProbe;
        probe.__prints = 0;
        probe.__csp = [];
        window.print = () => {
            probe.__prints += 1;
        };
        document.addEventListener("securitypolicyviolation", (event) => {
            probe.__csp.push(`${event.disposition} ${event.effectiveDirective} <- ${event.blockedURI}`);
        });
    });

    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, INBOX_SUBJECTS.read).click();
    await page.locator('[data-action*="mail--message-actions#toggle"]').first().click();

    const opened = page.waitForEvent("popup");
    await page.getByRole("link", { name: "Print", exact: true }).first().click();
    const printed = await opened;
    await printed.waitForLoadState("load");

    await expect(printed.getByRole("heading", { name: INBOX_SUBJECTS.read })).toBeVisible();
    await expect
        .poll(() => printed.evaluate(() => (window as never as PrintProbe).__prints), {
            message: "the print dialog never opened",
        })
        .toBe(1);
    expect(
        await printed.evaluate(() => (window as never as PrintProbe).__csp),
        "the print page violates a policy it is under",
    ).toEqual([]);

    // The sender's HTML is in this document, not in a frame, so the policy has
    // to refuse any other script, even one carrying the page's own nonce.
    const ran = await printed.evaluate(() => {
        const script = document.createElement("script");
        script.nonce = document.querySelector("script")?.nonce ?? "";
        script.textContent = "window.__intruder = true;";
        document.body.append(script);

        return "__intruder" in window;
    });
    expect(ran, "a script other than the print trigger ran").toBe(false);
});

/**
 * The reading frame's fault (#747), which the print page kept: `word-break:
 * break-word` lets a column get narrower than its longest word, so "Commit"
 * printed as "Commi" over "t". Paper cannot scroll as the frame does, so the
 * table must not be cut off at the page's edge in return.
 */
test("a printed table keeps whole words and is not cut off", async ({ page }) => {
    seed("seed-rendering");
    await page.addInitScript(() => {
        window.print = () => {};
    });

    await page.goto("/mail/inbox");
    await settled(page);
    // Kept in sync with App\Command\Test\SeedRenderingCommand::SUBJECT_TABLE.
    await mailRow(page, "E2E Commit Table").click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const href = await page.locator('a[href$="/print"]').first().getAttribute("href");
    await page.goto(href ?? "");

    // Wide as a sheet of paper, then narrower than the table can go.
    for (const width of [900, 390]) {
        await page.setViewportSize({ width, height: 844 });

        // A range over wrapped text has one client rect per line it sits on.
        const lines = await page.getByRole("columnheader", { name: "Commit" }).evaluate((th) => {
            const range = document.createRange();
            range.selectNodeContents(th);

            return range.getClientRects().length;
        });
        expect(lines, `"Commit" is split at ${width}px`).toBe(1);

        const cutOff = await page.locator(".body").evaluate((body) => body.scrollWidth - body.clientWidth);
        expect(cutOff, `the table is cut off at ${width}px`).toBe(0);
    }

    // What the old rule was there for: a long address outside a table wraps,
    // rather than making the page as wide as itself. In a table it is given
    // places to, which LongTextBreakerTest covers.
    const widened = await page.locator(".body").evaluate((body) => {
        const before = body.clientWidth;
        const line = document.createElement("p");
        line.textContent = `https://e2e.test/${"a".repeat(400)}`;
        body.append(line);

        return body.clientWidth - before;
    });
    expect(widened, "a long address widened the page").toBe(0);
});

/**
 * The reading frame draws a picture in the size its sender declared (#1362),
 * and the print page has the same `height: auto` without the frame's script.
 * Regression guard for #1374: a newsletter spaced with 1x1 pictures printed
 * each spacer as a blank square as wide as the mail.
 *
 * The same pictures as message-image-size.spec.ts, so the two pages are held
 * to one rule.
 */
for (const [name, width] of [["paper", 900], ["phone", 390]] as const) {
    test(`a printed picture keeps its declared size at ${name} width`, async ({ page }) => {
        seed("seed-rendering");
        await page.addInitScript(() => {
            window.print = () => {};
        });
        await page.setViewportSize({ width, height: 844 });

        await page.goto("/mail/inbox");
        await settled(page);
        // Kept in sync with App\Command\Test\SeedRenderingCommand.
        await mailRow(page, "E2E Fetchable Image").click();
        await page.waitForURL(/\/mail\/thread\/\d+/);

        const href = await page.locator('a[href$="/print"]').first().getAttribute("href");
        await page.goto(href ?? "");
        await page.waitForLoadState("load");

        const size = (alt: string) => page.locator(".body").getByAltText(alt, { exact: true })
            .evaluate((img: HTMLImageElement) => ({ width: img.offsetWidth, height: img.offsetHeight }));

        // In proportion: 20px at the full 600, less where the sheet is narrower.
        await expect.poll(async () => {
            const spacer = await size("E2E Spacer");
            return Math.abs(spacer.height - spacer.width * 20 / 600);
        }).toBeLessThanOrEqual(1);

        expect((await size("E2E Full Width Spacer")).height).toBe(24);

        const photo = await size("E2E Declared Photo");
        expect(Math.abs(photo.height - photo.width / 2)).toBeLessThanOrEqual(1);

        expect(await size("E2E Logo")).toEqual({ width: 200, height: 40 });

        const natural = await size("E2E Natural Photo");
        expect(Math.abs(natural.height - natural.width / 2)).toBeLessThanOrEqual(1);
    });
}

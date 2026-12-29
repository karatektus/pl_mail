import { settled } from "./support/motion";
import { test, expect, type Page } from "./support/test";
import { INBOX_SUBJECTS, mailRow, seed } from "./support/config";
import { paintListSettings } from "./support/message-list";

/**
 * Where a list row stops being three stacked lines and becomes one.
 *
 * The row used to go to one line at Tailwind's stock 36rem, which is a list
 * about 575px wide: with the reading pane open, or on a big phone, the avatar,
 * the sender column and the date column took ~450px of it and the subject was
 * left ~120px — "Facture pour Co…" — with a preview wrapped into two cramped
 * lines beside it. The stacked layout gives both the full width and is the one a
 * phone already gets, so one line now starts at 75rem (`--container-rowwide`
 * in app.css; the `@rowwide:` variant in _thread_row.html.twig). 58rem was the
 * first value and was still too early: a 2560px window with the reading pane
 * open gives a list of ~65rem, where real subjects were cut after ~30 chars.
 *
 * Under 75rem the row is not one shape either: three lines below 36rem, and
 * from there up two — sender and subject sharing the first line, the preview on
 * the second. "Stacked" in the tests below means the property both of those
 * have and the one-line row does not: the preview is under the subject.
 *
 * Measured on the LIST's width, not the viewport's: the row is a container
 * query on #message-list. The viewports below are chosen so the list lands on
 * each side of the line (sidebar and gutters take ~250px).
 *
 * All of that is the "Only on wide lists" layout. "As soon as they fit", the
 * default, goes to one line from 48rem, Gmail-style, with the preview after the
 * subject and a tighter row (`row-line:` / `row-snug:` in app.css). Until #608
 * the two were one setting — one preview line meant the 48rem layout — and the
 * tests still take the old count, painting the layout and preview it became
 * (the same translation the #608 migration made): 0 and 2 are wide with no
 * preview or two lines, 1 is fit with one line.
 */

const SUBJECT = INBOX_SUBJECTS.star;

const geometry = async (page: Page) => {
    const row = mailRow(page, SUBJECT);
    // The row's own hooks, the same family as `data-row-snippet`, which the
    // preview-lines setting already hangs on. None of the three is anything a
    // role or a name could find — they are spans of text in one list item —
    // and a utility class like `truncate` says how a thing is styled, not
    // what it is.
    const sender = row.locator("[data-row-sender]");
    const subject = row.locator("[data-row-subject]");
    const snippet = row.locator("[data-row-snippet]");

    return {
        list: (await page.locator("#message-list").boundingBox())!,
        row: (await row.boundingBox())!,
        sender: (await sender.boundingBox())!,
        subject: (await subject.boundingBox())!,
        snippet: (await snippet.boundingBox())!,
    };
};

/**
 * The layout and preview an old preview-lines count became, painted on <html>
 * directly so the spec does not depend on what the seed user last saved.
 */
const setPreviewLines = async (page: Page, lines: 0 | 1 | 2) => {
    await paintListSettings(page, {
        layout: 1 === lines ? "fit" : "wide",
        preview: ["none", "one", "two"][lines],
    });
};

const openInbox = async (page: Page, width: number, lines: 0 | 1 | 2 = 2) => {
    await page.setViewportSize({ width, height: 900 });
    await page.goto("/mail/inbox");
    await expect(mailRow(page, SUBJECT)).toBeVisible();
    await setPreviewLines(page, lines);
};

/** The WCAG contrast ratio of two colours, each as red, green and blue from 0 to 255. */
const contrast = (one: number[], other: number[]): number => {
    const [light, dark] = [one, other]
        .map((color) => color
            .map((value) => value / 255)
            .map((value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4)))
        .map(([r, g, b]) => 0.2126 * r + 0.7152 * g + 0.0722 * b)
        .sort((x, y) => y - x);

    return (light + 0.05) / (dark + 0.05);
};

test.describe("list row layout around the one-line breakpoint", () => {
    test.beforeAll(() => {
        seed("seed-mail");
    });

    test("a list in the middle band keeps the preview under the subject and gives the subject the width", async ({ page }) => {
        // List ≈ 850px: wider than the old 36rem line, narrower than 75rem.
        await openInbox(page, 1100);
        const g = await geometry(page);

        // Presence companion: the list really is in the band under test.
        expect(g.list.width).toBeGreaterThan(36 * 16);
        expect(g.list.width).toBeLessThan(75 * 16);

        // Stacked: the preview sits BELOW the subject, not beside it …
        expect(g.snippet.y).toBeGreaterThan(g.subject.y + g.subject.height - 2);
        // … and the subject is not squeezed into a corner of the row.
        expect(g.subject.width).toBeGreaterThan(g.row.width * 0.5);
    });

    test("between 36rem and 75rem the sender shares the first line with the subject", async ({ page }) => {
        // The in-between shape: two lines, not three. Sender and subject on the
        // first, the preview alone on the second and starting back under the
        // sender, so it has the row's whole width.
        await openInbox(page, 1100);
        const g = await geometry(page);

        expect(g.list.width).toBeGreaterThan(36 * 16);
        expect(g.list.width).toBeLessThan(75 * 16);

        expect(Math.abs(g.sender.y - g.subject.y)).toBeLessThan(4);
        expect(g.subject.x).toBeGreaterThanOrEqual(g.sender.x + g.sender.width - 2);
        expect(g.snippet.y).toBeGreaterThan(g.subject.y + g.subject.height - 2);
        expect(g.snippet.x).toBeLessThan(g.subject.x);
    });

    test("a list under 36rem keeps all three lines", async ({ page }) => {
        // A phone. Presence companion for the test above: the two-line shape is
        // a band, not simply what every list under 75rem now gets.
        await openInbox(page, 480);
        const g = await geometry(page);

        expect(g.list.width).toBeLessThan(36 * 16);

        expect(g.subject.y).toBeGreaterThan(g.sender.y + g.sender.height - 2);
        expect(g.snippet.y).toBeGreaterThan(g.subject.y + g.subject.height - 2);
    });

    test("a list past the first 58rem guess still keeps the preview under the subject", async ({ page }) => {
        // List ≈ 1050px (~65rem): the width a 2560px window with the reading
        // pane open gives. One line here cut real subjects after ~30
        // characters, which is why 58rem was raised to 75rem.
        await openInbox(page, 1300);
        const g = await geometry(page);

        // Presence companion: the list is above the OLD line, so a regression
        // to 58rem is what this fails on.
        expect(g.list.width).toBeGreaterThan(58 * 16);
        expect(g.list.width).toBeLessThan(75 * 16);

        expect(g.snippet.y).toBeGreaterThan(g.subject.y + g.subject.height - 2);
    });

    test("a wide list keeps subject and preview on one line", async ({ page }) => {
        // List ≈ 1350px.
        await openInbox(page, 1600);
        const g = await geometry(page);

        expect(g.list.width).toBeGreaterThan(75 * 16);
        // Same line: the preview starts to the right of the subject's end and
        // within a line's height of its top.
        expect(g.snippet.x).toBeGreaterThanOrEqual(g.subject.x + g.subject.width - 2);
        expect(Math.abs(g.snippet.y - g.subject.y)).toBeLessThan(8);
    });

    /**
     * The strip used to lie over the end of the text, which showed through and
     * was cut through the middle of its letters. The text on its line now ends
     * before it, the row stays as tall as it was, and on one line the subject
     * does not move either.
     */
    for (const [shape, width] of [["one line", 1500], ["two lines", 1000], ["three lines", 420]] as const) {
        test(`the text ends before the hover actions on ${shape}`, async ({ page }) => {
            await openInbox(page, width, 1);

            // By its id: the subject it is found by is replaced below.
            const row = page.locator(`#${await mailRow(page, SUBJECT).getAttribute("id")}`);
            const box = async (selector: string) => (await row.locator(selector).first().boundingBox())!;

            // Text too long for any width: what runs under the strip is the
            // end of a long line, and a short one would pass either way.
            await row.evaluate((element) => {
                for (const selector of ["[data-row-sender-name='everyone']", "[data-row-subject]", "[data-row-snippet]"]) {
                    element.querySelector(selector)!.textContent = "A long line of text ".repeat(20);
                }
            });

            const height = (await row.boundingBox())!.height;
            const subject = await box("[data-row-subject]");

            await row.hover({ position: { x: 100, y: height / 2 } });
            const strip = row.getByRole("button", { name: "Archive" });
            await expect(strip).toBeVisible();
            const left = (await strip.boundingBox())!.x;

            const beside = {
                "one line": ["[data-row-subject]", "[data-row-snippet]"],
                "two lines": ["[data-row-subject]"],
                "three lines": ["[data-row-sender] > span"],
            }[shape];

            for (const selector of beside) {
                const text = await box(selector);
                expect(text.x + text.width, `${selector} ends before the strip`).toBeLessThanOrEqual(left);
            }

            expect((await row.boundingBox())!.height, "the row keeps its height").toBe(height);

            if ("one line" === shape) {
                expect((await box("[data-row-subject]")).width, "the subject holds still").toBeCloseTo(subject.width, 0);
            }
        });
    }

    /** The swing paints the tack in the accent, which is the colour of the tile it is on. */
    test("the thumbtack stands out from its tile while it swings", async ({ page }) => {
        await openInbox(page, 1500, 1);

        const pin = mailRow(page, SUBJECT).locator("[data-row-pin]");

        await mailRow(page, SUBJECT).hover();
        await pin.hover();

        // The class the swing puts on, without the race of catching it mid-air.
        await pin.locator("i.sym").evaluate((icon) => icon.classList.add("text-accent"));
        await expect(pin).toHaveCSS("background-color", /^(?!rgba\(0, 0, 0, 0\))/);
        // Past the 150ms the tile fades in over.
        await settled(page);

        // Painted and read back: a computed colour comes as rgb() or as
        // oklab(), whichever the stylesheet arrived at it through.
        const [icon, tile] = await pin.evaluate((button) => {
            const context = document.createElement("canvas").getContext("2d", { willReadFrequently: true })!;

            return [
                getComputedStyle(button.querySelector("i.sym")!).color,
                getComputedStyle(button).backgroundColor,
            ].map((color) => {
                context.fillStyle = color;
                context.fillRect(0, 0, 1, 1);

                return [...context.getImageData(0, 0, 1, 1).data].slice(0, 3);
            });
        });

        // WCAG's figure for an icon. The two accents are not quite the same
        // brown, so "a different colour" was true of the one nobody could see.
        expect(contrast(icon, tile)).toBeGreaterThanOrEqual(3);
    });

    test("the hover actions are reachable below the one-line breakpoint", async ({ page }) => {
        // They were `hidden @xl:flex`, so moving the breakpoint without moving
        // them would have taken archive, delete and snooze away from every list
        // that is now stacked on a pointer device.
        await openInbox(page, 1100);
        const row = mailRow(page, SUBJECT);

        await row.hover();
        await expect(row.getByRole("button", { name: "Archive" })).toBeVisible();
        await expect(row.getByRole("button", { name: "Delete" })).toBeVisible();
    });

    test("the two-line preview setting wraps in the one-line layout too", async ({ page }) => {
        await openInbox(page, 1600, 1);

        const snippet = mailRow(page, SUBJECT).locator("[data-row-snippet]");
        await expect(snippet).toHaveCSS("white-space", "nowrap");

        // It stayed out until #1291, which left the choice changing nothing on
        // a wide list.
        await setPreviewLines(page, 2);
        await expect(snippet).toHaveCSS("white-space", "normal");
        await expect(mailRow(page, SUBJECT).locator("[data-row-text]")).toHaveCSS("-webkit-line-clamp", "2");

        await page.setViewportSize({ width: 1100, height: 900 });
        await expect(snippet).toHaveCSS("white-space", "normal");
        await expect(snippet).toHaveCSS("-webkit-line-clamp", "2");
    });

    test("with one preview line, a list from 48rem is one line with the preview after the subject", async ({ page }) => {
        // List ≈ 850px: inside the band the other two settings keep.
        await openInbox(page, 1100, 1);
        const g = await geometry(page);

        expect(g.list.width).toBeGreaterThan(48 * 16);
        expect(g.list.width).toBeLessThan(75 * 16);

        // Sender, subject and preview on one line, in that order.
        expect(Math.abs(g.sender.y - g.subject.y)).toBeLessThan(4);
        expect(g.subject.x).toBeGreaterThanOrEqual(g.sender.x + g.sender.width - 2);
        expect(g.snippet.x).toBeGreaterThanOrEqual(g.subject.x + g.subject.width - 2);
        expect(Math.abs(g.snippet.y - g.subject.y)).toBeLessThan(8);
    });

    test("with one preview line, the one-line row sits closer than the two-line one", async ({ page }) => {
        // Presence companion: the same list with two preview lines is the
        // two-line row, so the height compared is the setting's doing.
        await openInbox(page, 1100, 2);
        const twoLines = (await geometry(page)).row.height;

        await setPreviewLines(page, 1);
        const row = mailRow(page, SUBJECT);
        const padding = await row.locator("[data-swipe-content]").evaluate((element) => getComputedStyle(element).paddingTop);
        const oneLine = (await geometry(page)).row.height;

        expect(oneLine).toBeLessThan(twoLines);
        // 60% of Comfortable's 0.625rem.
        expect(padding).toBe("6px");
    });

    test("with one preview line, a list under 48rem keeps the two-line row", async ({ page }) => {
        // List ≈ 750px. At 36rem one line left the subject and the preview
        // about 80px each, so this setting keeps the band until 48rem.
        await openInbox(page, 1000, 1);
        const g = await geometry(page);

        expect(g.list.width).toBeGreaterThan(36 * 16);
        expect(g.list.width).toBeLessThan(48 * 16);

        expect(Math.abs(g.sender.y - g.subject.y)).toBeLessThan(4);
        expect(g.snippet.y).toBeGreaterThan(g.subject.y + g.subject.height - 2);
    });
});

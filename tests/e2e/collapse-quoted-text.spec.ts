import { test, expect } from "./support/test";
import type { Page } from "@playwright/test";
import { mailRow, seed } from "./support/config";

/**
 * "Show quoted text", checked in a real browser — because the whole feature is
 * a claim about what the sandboxed frame DOES, and none of it can be proved on
 * markup alone.
 *
 * The body renders inside an opaque-origin iframe the parent cannot reach into,
 * so the collapse is server-rendered (QuoteCollapser) and the toggle runs in
 * the frame's own nonce'd script. What matters to a reader is exactly the two
 * things asserted here: the sender's new text shows and the quoted history does
 * not, until the toggle is pressed — at which point the quote appears and the
 * frame grows to fit it (reusing the height-reporting the frame-height spec
 * covers).
 *
 * Kept in sync with App\Command\Test\SeedRenderingCommand.
 */
const SUBJECT = "E2E Quoted Reply";
const NEW_TEXT = "This is my brand-new reply text.";
const QUOTED_TEXT = "This is the original quoted history that starts hidden.";
const MIN_HEIGHT = 80;

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test.describe("collapse quoted text", () => {
    const iframe = (page: Page) => page.locator(".mail-message-body iframe").first();

    async function frameHeight(page: Page): Promise<number> {
        return (await iframe(page).boundingBox())?.height ?? 0;
    }

    test("keeps the reply history hidden until the toggle reveals it", async ({ page }) => {
        await page.goto("/mail/inbox");
        await mailRow(page, SUBJECT).click();

        await expect(iframe(page)).toBeVisible();
        const frame = page.locator(".mail-message-body iframe").first().contentFrame();

        // The sender's own words are on screen; the quoted history is in the DOM
        // but hidden behind the toggle.
        await expect(frame.getByText(NEW_TEXT)).toBeVisible();
        await expect(frame.getByText(QUOTED_TEXT)).toBeHidden();

        // A real, accessibly-named button — its name comes from aria-label,
        // since the visible affordance is only "···".
        const toggle = frame.getByRole("button", { name: "Show quoted text" });
        await expect(toggle).toBeVisible();
        await expect(toggle).toHaveAttribute("aria-expanded", "false");

        // Let the collapsed frame settle before measuring, so the growth check
        // is a fact and not a race.
        await expect
            .poll(async () => frameHeight(page), { timeout: 5000 })
            .toBeGreaterThanOrEqual(MIN_HEIGHT);
        const collapsedHeight = await frameHeight(page);

        await toggle.click();

        // The quote is now visible, the button flips its state and name, and the
        // frame has grown to make room for what was just shown.
        await expect(frame.getByText(QUOTED_TEXT)).toBeVisible();
        await expect(frame.getByRole("button", { name: "Hide quoted text" }))
            .toHaveAttribute("aria-expanded", "true");

        await expect
            .poll(async () => frameHeight(page), { timeout: 5000 })
            .toBeGreaterThan(collapsedHeight);
        const expandedHeight = await frameHeight(page);

        // And back again: hiding the quote gives the room back. The frame used
        // to keep the height it had grown to, so the message ended in a quote's
        // worth of blank sheet (#37) — scrollHeight cannot report less than the
        // frame it is measured in. Compared with the expanded height rather
        // than the first one read above: that reading can be the frame's 80px
        // floor, taken before the first report arrived.
        await frame.getByRole("button", { name: "Hide quoted text" }).click();

        await expect(frame.getByText(QUOTED_TEXT)).toBeHidden();
        await expect
            .poll(async () => frameHeight(page), { timeout: 5000 })
            .toBeLessThan(expandedHeight);
    });

    // Outlook's divider is an inline-block <hr> 98% wide. An inline pill after
    // it was pushed into the last 2% of that line, at the far right, unseen.
    // Only on a wide pane: on a narrow one 2% is too little and the pill wrapped.
    test("puts the toggle on a line of its own under Outlook's divider", async ({ page }) => {
        await page.setViewportSize({ width: 2560, height: 1200 });
        await page.goto("/mail/inbox");
        await mailRow(page, "E2E Outlook Forward").click();

        const frame = page.frameLocator(".mail-message-body iframe").first();
        await expect(frame.getByText("Get Outlook for iOS")).toBeVisible();
        await expect(frame.getByText("This is the forwarded mail under the divider.")).toBeHidden();

        const toggle = frame.getByRole("button", { name: "Show quoted text" });
        await expect(toggle).toBeVisible();

        const rule = await frame.locator("hr").first().boundingBox();
        const pill = await toggle.boundingBox();
        expect(rule).not.toBeNull();
        expect(pill).not.toBeNull();
        expect(pill!.y).toBeGreaterThanOrEqual(rule!.y + rule!.height);
        expect(pill!.x).toBeLessThan(rule!.x + 20);
        expect(pill!.width).toBeLessThan(100);
    });
});

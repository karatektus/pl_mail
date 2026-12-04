import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";
import { settled } from "./support/motion";

/**
 * A mail is drawn on the page colour it sets for itself.
 *
 * The sanitizer keeps what is inside `<body>`, not the element, so a mail's
 * `bgcolor` or `body { background-color }` was lost and the mail sat on the
 * reading sheet; on a tinted theme, a newsletter designed on white showed as
 * white boxes on grey. The seeded mail sets its colour only on the original
 * `<body>`, so the colour on screen can only have come from the renderer
 * reading it there. Measured from the browser: the claim is what is painted.
 */

/** Kept in sync with App\Command\Test\SeedRenderingCommand::SUBJECT_TABLE and PAGE_COLOUR. */
const SUBJECT = "E2E Commit Table";
const PAGE_COLOUR = "rgb(253, 246, 227)";

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test("the mail sits on the page colour its own <body> set", async ({ page }) => {
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, SUBJECT).click();
    await page.waitForURL(/\/mail\/thread\/\d+/);

    const frame = page.locator("[data-mail--message-frame-target='frame']").first().contentFrame();
    const sheet = frame.locator("[data-plmail-page]");

    await expect(sheet).toBeVisible();
    await expect(sheet).toHaveCSS("background-color", PAGE_COLOUR);

    // The colour covers the mail, not just a strip of it: the wrapper holds
    // the table the sender laid out on that page.
    await expect(sheet.locator("th", { hasText: "Message" })).toBeVisible();
});

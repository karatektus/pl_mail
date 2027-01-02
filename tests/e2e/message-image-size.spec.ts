import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";
import { settled } from "./support/motion";

/**
 * A picture in a mail is drawn in the size its sender declared (#1362).
 *
 * Newsletters are spaced with 1x1 pictures: `width="600" height="20"` is a gap
 * of 20px. The reading frame's `height: auto`, there so that a wide picture
 * shrinks in proportion, ignored the declared height and gave the gap the
 * picture's own ratio, a square of 600px. A mail with several of them was
 * mostly blank.
 *
 * That a picture which never arrives takes no height at all is
 * rendering-security.spec.ts's half of this.
 */

/** Kept in sync with App\Command\Test\SeedRenderingCommand. */
const SUBJECT = "E2E Fetchable Image";

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

for (const [name, width] of [["desktop", 1280], ["phone", 390]] as const) {
    test(`declared picture sizes are kept at ${name} width`, async ({ page }) => {
        await page.setViewportSize({ width, height: 844 });
        await page.goto("/mail/inbox");
        await settled(page);
        await mailRow(page, SUBJECT).click();
        await page.waitForURL(/\/mail\/thread\/\d+/);

        const frame = page.locator("[data-mail--message-frame-target='frame']").first().contentFrame();
        const size = (alt: string) => frame.getByAltText(alt, { exact: true })
            .evaluate((img: HTMLImageElement) => ({ width: img.offsetWidth, height: img.offsetHeight }));

        // In proportion: 20px at the full 600, less where the pane is narrower.
        await expect.poll(async () => {
            const spacer = await size("E2E Spacer");
            return Math.abs(spacer.height - spacer.width * 20 / 600);
        }).toBeLessThanOrEqual(1);

        expect((await size("E2E Full Width Spacer")).height).toBe(24);

        // A photograph still shrinks to the pane without being squashed.
        const photo = await size("E2E Declared Photo");
        expect(photo.width).toBeLessThanOrEqual(width);
        expect(Math.abs(photo.height - photo.width / 2)).toBeLessThanOrEqual(1);

        // A height alone sets the width by the picture's own ratio.
        expect(await size("E2E Logo")).toEqual({ width: 200, height: 40 });

        // `height: auto` from the sender asks for the picture's own ratio.
        const natural = await size("E2E Natural Photo");
        expect(Math.abs(natural.height - natural.width / 2)).toBeLessThanOrEqual(1);
    });
}

import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";

/** Kept in sync with App\Command\Test\SeedRenderingCommand. */
test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test("an address an HTML mail only wrote out is a link", async ({ page }) => {
    await page.goto("/mail/inbox");
    await mailRow(page, "E2E Commit Table").click();

    const link = page
        .frameLocator(".mail-message-body iframe")
        .first()
        .getByRole("link", { name: "https://example.test/repository", exact: true });

    await expect(link).toBeVisible();
    await expect(link).toHaveAttribute("href", "https://example.test/repository");
    await expect(link).toHaveAttribute("target", "_blank");
});

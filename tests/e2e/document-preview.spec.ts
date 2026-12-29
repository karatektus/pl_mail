import { test, expect, type Page } from "./support/test";
import { seed } from "./support/config";

/**
 * Word, Excel, PowerPoint, OpenDocument, RTF, CSV and text attachments open
 * in the document viewer, a zip archive shows its listing, and their chips
 * still download.
 *
 * The readers are PHPUnit's (tests/Service/Mail/Document) and the escaping
 * AttachmentDocumentPreviewTest's. What only a browser can check is here: the
 * chip opens the dialog, the page draws (a picture from inside the .docx
 * included), and a workbook's tabs swap the sheet inside the dialog without
 * leaving it.
 *
 * ⚠ Run `php bin/console asset-map:compile` (and `tailwind:build`) after
 * changing the template's classes — see pdf-preview.spec.
 */
test.beforeEach(() => {
    seed("seed-mail", "seed-attachment");
});

async function openAttachmentThread(page: Page) {
    await page.goto("/mail/inbox");
    await page
        .locator("#message-list li")
        .filter({ hasText: "E2E Attachment" })
        .first()
        .click();
}

const MODAL = "#modal";

test.describe("the document viewer", () => {
    test("a Word document opens as a page, its picture drawn", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-report\.docx/ }).click();

        const sheet = page.locator(`${MODAL} [data-document-page]`);
        await expect(sheet.getByRole("heading", { level: 1 })).toHaveText("Quarterly report");
        await expect(sheet).toContainText("Second step");
        await expect(sheet.getByRole("link", { name: "the project site" })).toHaveAttribute("href", "https://example.com/report");

        const image = sheet.locator("img");
        await expect
            .poll(() => image.evaluate((node) => (node as HTMLImageElement).naturalWidth))
            .toBeGreaterThan(0);
    });

    test("a workbook shows its first sheet and switches sheets in the dialog", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-budget\.xlsx/ }).click();

        const grid = page.locator(`${MODAL} [data-document-sheet]`);
        await expect(grid).toContainText("Budget 2027");
        await expect(grid).toContainText("1,234.50 €");

        // The hidden sheet is not offered.
        const tabs = page.locator(`${MODAL} nav a`);
        await expect(tabs).toHaveText(["Budget", "Notes"]);

        await tabs.filter({ hasText: "Notes" }).click();
        await expect(grid).toContainText("Remember the milk");
        await expect(tabs.filter({ hasText: "Notes" })).toHaveAttribute("aria-current", "page");
        // Still the dialog: the tab swapped the frame, the page stayed put.
        await expect(page).not.toHaveURL(/\/preview/);
        await expect(page.locator(MODAL)).toBeVisible();
    });

    test("a CSV that Windows labelled as Excel opens as a table", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-export\.csv/ }).click();

        await expect(page.locator(`${MODAL} [data-document-sheet]`)).toContainText("Miete; Januar");
    });

    test("OpenDocument and RTF open too", async ({ page }) => {
        await openAttachmentThread(page);

        for (const [name, text] of [
            ["e2e-minutes.odt", "Next meeting in May"],
            ["e2e-stock.ods", "3,50 €"],
            ["e2e-letter.rtf", "Grüße aus München"],
        ]) {
            await page.getByRole("button", { name: new RegExp(name.replace(".", "\\.")) }).click();
            await expect(page.locator(MODAL)).toContainText(text);
            await page.keyboard.press("Escape");
            await expect(page.locator(MODAL)).not.toContainText(text);
        }
    });

    test("a presentation opens as one card per slide, with its notes", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-deck\.pptx/ }).click();

        const slides = page.locator(`${MODAL} [data-document-slide]`);
        await expect(slides).toHaveCount(2);
        await expect(slides.first().getByRole("heading", { level: 2 })).toHaveText("Launch plan");
        await expect(slides.first()).toContainText("Mention the budget.");
        // The hidden slide 2 is skipped, and the last keeps its own number.
        await expect(slides.last()).toHaveAttribute("aria-label", "Slide 3");

        await page.keyboard.press("Escape");
        await page.getByRole("button", { name: /e2e-deck\.odp/ }).click();
        await expect(page.locator(`${MODAL} [data-document-slide]`).first()).toContainText("Roadmap");
    });

    test("a zip archive shows what is inside it", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-files\.zip/ }).click();

        const listing = page.locator(`${MODAL} [data-document-archive]`);
        await expect(listing).toContainText("6 files");
        await expect(listing).toContainText("february.pdf");
        await expect(listing).toContainText("Password-protected");
        await expect(listing).not.toContainText("__MACOSX");
    });

    test("a tar.gz and a rar list the same way", async ({ page }) => {
        await openAttachmentThread(page);

        await page.getByRole("button", { name: /e2e-site\.tar\.gz/ }).click();
        const tar = page.locator(`${MODAL} [data-document-archive]`);
        await expect(tar).toContainText("5 files");
        await expect(tar).toContainText("Ärger.txt");

        await page.keyboard.press("Escape");
        await page.getByRole("button", { name: /e2e-photos\.rar/ }).click();
        const rar = page.locator(`${MODAL} [data-document-archive]`);
        await expect(rar).toContainText("beach.jpg");
        await expect(rar).toContainText("Password-protected");
    });

    test("the chip's download half still downloads", async ({ page }) => {
        await openAttachmentThread(page);

        const download = page.waitForEvent("download");
        await page.getByRole("link", { name: "Download e2e-report.docx" }).click();

        expect((await download).suggestedFilename()).toBe("e2e-report.docx");
    });
});

import { ajaxPost, INBOX_SUBJECTS, mailRow, seed } from "../support/config";
import { settled } from "../support/motion";
import { expect, test, type Locator, type Page, type Response } from "../support/test";

const theme = {
    name: "Tokyo Night.jsonc",
    mimeType: "application/json",
    buffer: Buffer.from(`{
        // The label in Settings comes from the filename when the file has no name.
        "type": "dark",
        "colors": {
            "editor.background": "#1a1b26",
            "editor.foreground": "#a9b1d6",
            "terminal.ansiRed": "#f7768e",
        },
    }`),
};

const lightTheme = {
    name: "Ayu Light.json",
    mimeType: "application/json",
    buffer: Buffer.from(JSON.stringify({
        type: "light",
        colors: {
            "editor.background": "#fcfcfc",
            "editor.foreground": "#5c6166",
            "terminal.ansiGreen": "#86b300",
        },
    })),
};

/** Kept in sync with App\Command\Test\SeedRenderingCommand. */
const QUOTED = "E2E Quoted Reply";

const cssVar = (root: Locator, name: string) =>
    root.evaluate((element, variable) => getComputedStyle(element).getPropertyValue(variable).trim(), name);

// Named by templates the sheet renders: the parcel badges, the secure banner
// and the collapsed lock, and a quiet grey.
const sheetTailwindColours = ["--color-green-700", "--color-teal-700", "--color-emerald-600", "--color-gray-400"];

const cssVars = (root: Locator, names: string[]) => Promise.all(names.map((name) => cssVar(root, name)));

const rgb = (channels: string) => `rgb(${channels.split(/\s+/).join(", ")})`;

const WHITE = "rgb(255, 255, 255)";

/** The colour a parcel's "Ready for pickup" text takes inside `within` (_insight_strip.html.twig). */
const pickupColour = (within: Locator) =>
    within.evaluate((element) => {
        const pickup = document.createElement("span");
        pickup.className = "text-teal-700 dark:text-teal-300";
        pickup.textContent = "Ready for pickup";
        element.append(pickup);
        const colour = getComputedStyle(pickup).color;
        pickup.remove();

        return colour;
    });

function messageFrame(page: Page) {
    const host = page.locator("[data-controller='mail--message-frame']").first();

    return {
        frame: host.locator("[data-mail--message-frame-target='frame']").contentFrame(),
        toggle: host.getByTestId("dark-reading-toggle"),
    };
}

async function openSheet(page: Page, subject: string = INBOX_SUBJECTS.read): Promise<Locator> {
    await page.goto("/mail/inbox");
    await settled(page);
    await mailRow(page, subject).click();
    const sheet = page.locator(".mail-sheet").first();
    await expect(sheet).toBeVisible();

    return sheet;
}

async function appearance(page: Page, values: Record<string, string>): Promise<void> {
    expect((await ajaxPost(page, "/settings/appearance", values)).ok()).toBe(true);
}

async function importTheme(page: Page, file: typeof theme, name: string): Promise<void> {
    await page.goto("/settings/appearance");
    await page.getByLabel("Import theme", { exact: true }).setInputFiles(file);
    await expect(page.getByText(`Imported theme: ${name}`, { exact: true })).toBeVisible();
}

const isAppearanceSave = (response: Response) =>
    response.request().method() === "POST" && new URL(response.url()).pathname === "/settings/appearance";

test.beforeEach(async ({ page }) => {
    seed("seed-mail");
    expect((await ajaxPost(page, "/settings/appearance/reset")).ok()).toBe(true);
});

test.afterEach(async ({ page }) => {
    expect((await ajaxPost(page, "/settings/appearance/reset")).ok()).toBe(true);
});

test("an unrecognised theme leaves the settings page open and explains which files work", async ({ page }) => {
    await page.goto("/settings/appearance");
    const opened = await page.evaluate(() => performance.timeOrigin);
    const input = page.getByLabel("Import theme", { exact: true });

    await input.setInputFiles({ ...theme, buffer: Buffer.from("{}") });
    await expect(page.getByRole("alert")).toContainText("File not recognised. Choose a plMail export or a VS Code colour theme.");
    await expect(input).toHaveValue("");
    expect(await page.evaluate(() => performance.timeOrigin)).toBe(opened);
});

test("imports a VS Code palette and clears it on a theme pick", async ({ page }) => {
    await page.goto("/settings/appearance");
    const root = page.locator("html");
    const dark = page.getByRole("button", { name: "Dark", exact: true });

    const picked = page.waitForResponse(isAppearanceSave);
    await dark.click();
    expect((await picked).ok()).toBe(true);
    await page.reload();

    const builtInInk = await cssVar(root, "--rgb-ink");
    const builtInBackground = await cssVar(root, "--app-bg");

    const saved = page.waitForResponse((response) =>
        isAppearanceSave(response) && (response.request().postData()?.includes('"backgroundKind":"solid"') ?? false),
    );
    await page.getByLabel("Text colour", { exact: true }).and(page.locator('input[type="color"]')).fill("#aabbcc");
    await page.getByLabel("Solid colour", { exact: true }).fill("#3366cc");
    expect((await saved).ok()).toBe(true);
    await page.reload();
    expect(await cssVar(root, "--rgb-ink")).toBe("170 187 204");
    expect(await cssVar(root, "--app-bg")).toContain("#3366cc");

    await page.getByLabel("Import theme", { exact: true }).setInputFiles(theme);
    await expect(page.getByText("Imported theme: Tokyo Night", { exact: true })).toBeVisible();
    await expect(root).toHaveClass(/\bpalette\b/);
    await expect(root).toHaveCSS("--rgb-surface", "26 27 38");
    expect(await cssVar(root, "--rgb-ink")).not.toBe("170 187 204");
    expect(await cssVar(root, "--app-bg")).not.toContain("#3366cc");

    await page.reload();
    await expect(root).toHaveClass(/\bpalette\b/);
    await expect(root).toHaveCSS("--rgb-surface", "26 27 38");

    const accentText = page.getByRole("button", { name: "Auto-derive", exact: true });
    const importedAccentText = await cssVar(accentText, "color");
    const accentSaved = page.waitForResponse(isAppearanceSave);
    await page.locator('input[data-settings--appearance-field="accent"]').fill("#db2777");
    await expect.poll(() => cssVar(accentText, "color")).not.toBe(importedAccentText);
    const pickedAccentText = await cssVar(accentText, "color");
    expect((await accentSaved).ok()).toBe(true);
    await page.reload();
    await expect(accentText).toHaveCSS("color", pickedAccentText);

    // Picking the palette's own base must still clear it, even though
    // data-theme was already dark.
    const cleared = page.waitForResponse(isAppearanceSave);
    await dark.click();
    await expect(root).not.toHaveClass(/\bpalette\b/);
    await expect(root).toHaveAttribute("data-theme", "dark");
    await expect(root).not.toHaveCSS("--rgb-surface", "26 27 38");
    expect((await cleared).ok()).toBe(true);

    await page.reload();
    await expect(root).not.toHaveClass(/\bpalette\b/);
    expect(await cssVar(root, "--rgb-ink")).toBe(builtInInk);
    expect(await cssVar(root, "--app-bg")).toBe(builtInBackground);
});

test("with Always light, a dark palette leaves the sheet and its Tailwind colours as they were", async ({ page }) => {
    seed("seed-mail", "seed-rendering");
    await appearance(page, { theme: "dark", darkReading: "0" });

    const builtInSheet = await openSheet(page, QUOTED);
    const sheetBackground = await cssVar(builtInSheet, "background-color");
    const sheetInk = await cssVar(builtInSheet, "color");
    const sheetSuccess = await cssVar(builtInSheet, "--rgb-success");
    const sheetColours = await cssVars(builtInSheet, sheetTailwindColours);
    const bodyColours = await cssVars(page.locator("body"), sheetTailwindColours);

    await importTheme(page, theme, "Tokyo Night");

    const sheet = await openSheet(page, QUOTED);
    await expect(sheet).toHaveCSS("background-color", sheetBackground);
    await expect(sheet).toHaveCSS("color", sheetInk);
    expect(await cssVar(sheet, "--rgb-success")).toBe(sheetSuccess);
    // The retint reaches the app around the sheet but not the sheet itself.
    expect(await cssVars(sheet, sheetTailwindColours)).toEqual(sheetColours);
    const retinted = await cssVars(page.locator("body"), sheetTailwindColours);
    sheetTailwindColours.forEach((name, i) => expect(retinted[i], name).not.toBe(bodyColours[i]));

    const { frame, toggle } = messageFrame(page);
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    await expect(toggle).toBeHidden();
});

test("with Follow theme, a dark palette is the sheet and its mail is adapted to it", async ({ page }) => {
    seed("seed-mail", "seed-rendering");
    await appearance(page, { theme: "dark", darkReading: "1" });
    const builtInSheet = await openSheet(page, QUOTED);
    const stockColours = await cssVars(builtInSheet, sheetTailwindColours);
    const stockPickup = await pickupColour(builtInSheet);

    await importTheme(page, theme, "Tokyo Night");
    const root = page.locator("html");
    const ink = await cssVar(root, "--rgb-ink");

    const sheet = await openSheet(page, QUOTED);
    await page.waitForURL(/\/mail\/thread\/\d+/);

    // The dark reading pane builds the sheet from the main pane, which is
    // the palette's surface, the way it does for a built-in dark theme.
    expect(await cssVar(sheet, "--rgb-sheet")).toBe("26 27 38");
    expect(await cssVar(root, "--rgb-main")).toBe("26 27 38");
    await expect(sheet).toHaveCSS("background-color", "rgb(26, 27, 38)");
    await expect(sheet).toHaveCSS("color", rgb(ink));

    // Mail's Tailwind colours are stock on a dark sheet too, as they are on
    // built-in Dark's; the retint stops at the sheet's edge.
    expect(await cssVars(sheet, sheetTailwindColours)).toEqual(stockColours);
    expect(await pickupColour(sheet)).toBe(stockPickup);
    expect(await pickupColour(page.locator("body"))).not.toBe(stockPickup);

    const { frame, toggle } = messageFrame(page);
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "restyled");
    await expect(frame.locator("html")).toHaveCSS("background-color", "rgb(26, 27, 38)");
    await expect(frame.locator("body")).toHaveCSS("color", rgb(ink));
    await expect(toggle).toHaveText(/Show as sent/);

    await toggle.click();
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    await expect(frame.locator("body")).toHaveCSS("background-color", WHITE);
    await expect(toggle).toHaveText(/Show dark/);
    await expect(toggle).toHaveAttribute("aria-pressed", "true");

    await toggle.click();
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "restyled");
    await expect(frame.locator("html")).toHaveCSS("background-color", "rgb(26, 27, 38)");
    await expect(frame.locator("body")).toHaveCSS("color", rgb(ink));
    await expect(toggle).toHaveText(/Show as sent/);
});

test("a light palette leaves the sheet light", async ({ page }) => {
    seed("seed-mail", "seed-rendering");
    await appearance(page, { theme: "light", darkReading: "1" });

    const builtInSheet = await openSheet(page, QUOTED);
    const sheetBackground = await cssVar(builtInSheet, "background-color");
    const sheetInk = await cssVar(builtInSheet, "color");
    const sheetColours = await cssVars(builtInSheet, sheetTailwindColours);
    const bodyGreen = await cssVar(page.locator("body"), "--color-green-700");

    await importTheme(page, lightTheme, "Ayu Light");
    await expect(page.locator("html")).toHaveClass(/\bpalette\b/);
    await expect(page.locator("html")).not.toHaveClass(/(^|\s)dark(\s|$)/);

    const sheet = await openSheet(page, QUOTED);
    await expect(sheet).toHaveCSS("background-color", sheetBackground);
    await expect(sheet).toHaveCSS("color", sheetInk);
    expect(await cssVars(sheet, sheetTailwindColours)).toEqual(sheetColours);
    expect(await cssVar(page.locator("body"), "--color-green-700")).not.toBe(bodyGreen);

    const { frame, toggle } = messageFrame(page);
    await expect(frame.locator("html")).toHaveAttribute("data-plmail-render", "original");
    await expect(toggle).toBeHidden();
});

test("imports and clears a palette on a phone", async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto("/settings/appearance");
    const root = page.locator("html");

    await page.getByLabel("Import theme", { exact: true }).setInputFiles(theme);
    await expect(root).toHaveClass(/\bpalette\b/);

    const picked = page.waitForResponse(isAppearanceSave);
    await page.getByRole("button", { name: "Dark", exact: true }).click();
    await expect(root).not.toHaveClass(/\bpalette\b/);
    expect((await picked).ok()).toBe(true);
});

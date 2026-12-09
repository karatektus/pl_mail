import { test, expect } from "./support/test";
import { seed } from "./support/config";

/**
 * Destructive actions ask in the application, not in the browser.
 *
 * `data-turbo-confirm` calls `window.confirm()` unless Turbo is told otherwise,
 * and that dialog is the one piece of interface plMail cannot style, theme or
 * translate — it also puts the origin at the top, so "delete this label?" reads
 * like a phishing warning rather than part of the app. Twenty-eight places used
 * it, counting the forms that called confirm() from an `onsubmit` attribute.
 *
 * The fix is a single `Turbo.setConfirmMethod`, so what is worth asserting is
 * the mechanism rather than any one screen: whatever carries a confirmation
 * goes through the app's dialog, and nothing anywhere can reach the browser's.
 * A native dialog makes `page.on("dialog")` fire, so that is watched throughout.
 */
/**
 * The three cases below drive the account delete form in Settings → Accounts,
 * which `seed-mail` guarantees: it always leaves the E2E account in place.
 * They used to drive the label delete form, which needed `seed-label` to exist
 * and no longer carries a confirmation at all — deleting a label opens a dialog
 * of its own now, because for a folder on the server it also has to ask where
 * the mail goes (issue #40). Only Cancel and Escape are ever pressed here.
 */
const CONFIRMED_ACTION_URL = "/settings/accounts";

test.beforeEach(() => {
    seed("seed-mail");
});

/**
 * The first confirmed action on the page, ready to be pressed. Account removal
 * lives in the account row's "…" menu since #988, so the menu is opened first.
 */
async function confirmedAction(page: import("@playwright/test").Page) {
    await page.goto(CONFIRMED_ACTION_URL);
    await page.locator("#card-accounts [data-account-menu]").first().click();

    const action = await page.locator("form[data-turbo-confirm]:visible").first().getAttribute("action");

    return page.locator(`form[data-turbo-confirm][action="${action}"]`);
}

/** Fails loudly instead of hanging: a native confirm() blocks the page. */
function refuseNativeDialogs(page: import("@playwright/test").Page): () => number {
    let seen = 0;

    page.on("dialog", (dialog) => {
        seen++;
        void dialog.dismiss();
    });

    return () => seen;
}

test.describe("confirmations", () => {
    test("a confirmed action asks in the app, and Cancel means no", async ({ page }) => {
        const nativeDialogs = refuseNativeDialogs(page);

        const form = await confirmedAction(page);
        await expect(form, "no confirmed action on this page to exercise").toBeVisible();

        const question = await form.getAttribute("data-turbo-confirm") ?? "";
        expect(question.length, "the confirmation has no question in it").toBeGreaterThan(0);

        await form.locator('button[type="submit"], button:not([type])').first().click();

        const dialog = page.locator("#confirm-dialog");
        await expect(dialog).toBeVisible();

        // The app's dialog, carrying the app's question — not a generic one.
        await expect(dialog).toContainText(question.slice(0, 40));

        await dialog.getByRole("button", { name: "Cancel" }).click();
        await expect(dialog).toBeHidden();

        // Cancelling did not submit: the form is still there to be asked again.
        await expect(form).toBeAttached();
        await expect(page).toHaveURL(new RegExp(CONFIRMED_ACTION_URL));

        expect(nativeDialogs(), "a browser confirm() was reached").toBe(0);
    });

    /**
     * Escape means no.
     *
     * <dialog> closes on Escape by itself, which is a reason to use one — but it
     * closes with an empty returnValue, and reading an empty value as anything
     * other than "cancel" would turn the safest gesture a user has into the
     * destructive one.
     */
    test("Escape cancels rather than confirming", async ({ page }) => {
        const nativeDialogs = refuseNativeDialogs(page);

        const form = await confirmedAction(page);
        await form.locator('button[type="submit"], button:not([type])').first().click();

        const dialog = page.locator("#confirm-dialog");
        await expect(dialog).toBeVisible();

        await page.keyboard.press("Escape");
        await expect(dialog).toBeHidden();
        await expect(form, "Escape submitted the form").toBeAttached();
        await expect(page).toHaveURL(new RegExp(CONFIRMED_ACTION_URL));

        expect(nativeDialogs()).toBe(0);
    });

    /**
     * Cancel is focused, not Continue.
     *
     * Every caller of this is destructive — that is what a confirmation is for
     * — so the safe answer is the one a stray Enter or Space lands on.
     */
    test("the safe answer has the focus", async ({ page }) => {
        const form = await confirmedAction(page);
        await form.locator('button[type="submit"], button:not([type])').first().click();
        await expect(page.locator("#confirm-dialog")).toBeVisible();

        await expect(page.locator("#confirm-dialog").getByRole("button", { name: "Cancel" }))
            .toBeFocused();
    });

    /**
     * Nothing in the application still reaches window.confirm().
     *
     * The fix is one registration, so the risk is not that it stops working —
     * it is that somebody writes `onsubmit="return confirm(…)"` again, which
     * bypasses Turbo entirely and cannot be caught by any amount of correct
     * wiring elsewhere. Twenty-eight of those existed; this is what stops the
     * twenty-ninth.
     */
    test("no page still calls the browser dialog from an attribute", async ({ page }) => {
        for (const url of ["/settings/labels", "/settings/security", "/settings/filters", "/admin"]) {
            const response = await page.goto(url);

            if ((response?.status() ?? 500) >= 400) {
                continue;
            }

            const inlineConfirms = await page.evaluate(
                () => document.querySelectorAll('[onsubmit*="confirm"], [onclick*="confirm"]').length,
            );

            expect(inlineConfirms, `${url} calls confirm() from an attribute`).toBe(0);
        }
    });
});

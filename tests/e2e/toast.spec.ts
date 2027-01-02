import type { Locator, Page } from "@playwright/test";
import { test, expect } from "./support/test";

/**
 * How long a toast stays, and what makes it wait.
 *
 * Raised from the layout's own template, the way toast.js does it, so the
 * markup and the controller are the real ones and only the length is the
 * test's. Which toasts may wait is the server's decision and is pinned there:
 * UndoSendDelayTest and BulkMoveToTest.
 */
const LENGTH = 1_500;

async function raise(page: Page, pausable: boolean): Promise<Locator> {
    await page.goto("/settings/profile");
    // Away from the corner the toast appears in.
    await page.mouse.move(700, 100);

    await page.evaluate(([length, waits]) => {
        const template = document.getElementById("toast-template-info") as HTMLTemplateElement;
        const toast = template.content.firstElementChild!.cloneNode(true) as HTMLElement;

        toast.id = "the-toast";
        toast.setAttribute("data-ui--toast-duration-value", String(length));
        toast.setAttribute("data-ui--toast-pausable-value", String(waits));
        toast.querySelector("[data-toast-message]")!.textContent = "Something happened.";
        document.getElementById("toast-region")!.append(toast);
    }, [LENGTH, pausable] as const);

    const toast = page.locator("#the-toast");
    await expect(toast).toBeVisible();

    return toast;
}

/** How empty the ring is, 0 to 100. */
function emptied(toast: Locator): Promise<number> {
    return toast.locator('[data-ui--toast-target="left"]').evaluate(
        (ring) => Number.parseFloat(getComputedStyle(ring).strokeDashoffset),
    );
}

test("a toast waits under the pointer, and leaves once it is gone", async ({ page }) => {
    const toast = await raise(page, true);

    const box = (await toast.boundingBox())!;
    await page.mouse.move(box.x + 60, box.y + 20);
    await page.mouse.move(box.x + 80, box.y + 25);

    const held = await emptied(toast);
    await page.waitForTimeout(LENGTH * 2);

    await expect(toast).toBeVisible();
    expect(await emptied(toast), "the ring went on while the toast waited").toBeCloseTo(held, 0);

    await page.mouse.move(700, 100);
    await expect(toast).toHaveCount(0, { timeout: LENGTH * 2 });
});

test("a toast that may not wait leaves under the pointer", async ({ page }) => {
    const toast = await raise(page, false);

    const box = (await toast.boundingBox())!;
    await page.mouse.move(box.x + 60, box.y + 20);
    await page.mouse.move(box.x + 80, box.y + 25);

    await expect(toast).toHaveCount(0, { timeout: LENGTH * 2 });
});

test("without motion the ring steps down instead of sweeping, and the toast still leaves", async ({ page }) => {
    await page.emulateMedia({ reducedMotion: "reduce" });
    const toast = await raise(page, true);

    const easing = await toast.locator('[data-ui--toast-target="left"]').evaluate(
        (ring) => ring.getAnimations()[0]?.effect?.getTiming().easing,
    );
    expect(easing).toMatch(/^steps\(/);

    await expect(toast).toHaveCount(0, { timeout: LENGTH * 2 });
});

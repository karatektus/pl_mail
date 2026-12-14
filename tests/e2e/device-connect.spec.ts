import { createHash, randomBytes } from "node:crypto";
import { test, expect } from "./support/test";
import { SERVER_WAIT, consoleCommand, seedUser } from "./support/config";

/**
 * Signing the app in through the browser (#950), the way the app goes about
 * it: open /device/connect with a challenge, sign in on the ordinary login
 * page, which comes back to the question, confirm, and take the code — and,
 * with the keyring open in this browser, the transfer key in the link's
 * fragment — off the `plmail://pair` link the page opens.
 *
 * The fragment is the part only a browser can prove: the page finishes the
 * link with a key the server never saw (device--handoff).
 */
test.use({ storageState: { cookies: [], origins: [] } });

const PASSWORD = "a-password-for-connecting";

test("the browser sign-in hands the app a code only its own secret redeems", async ({ page }) => {
    const email = `connector-${Date.now()}-${Math.floor(Math.random() * 1e6)}@plmail.test`;

    seedUser({ email, password: PASSWORD, stretched: true });
    consoleCommand(`app:test:seed-mail --email=${email}`);

    const verifier = randomBytes(32).toString("base64url");
    const challenge = createHash("sha256").update(verifier).digest("base64url");

    // Opening the keyring once, as a person who uses the web app has; the
    // connect page then seals the keys for the new device.
    await page.goto("/login");
    await page.locator("#inputEmail").fill(email);
    await page.locator("#password").fill(PASSWORD);
    await page.getByRole("button", { name: "Sign in" }).click();
    await expect(page).toHaveURL(/\/mail\/inbox/, { timeout: SERVER_WAIT });
    await page.goto("/settings/encryption");
    await expect(page.getByText("Set up, and unlocked in this browser.")).toBeVisible({ timeout: 15000 });

    await page.goto(`/device/connect?name=Test%20phone&challenge=${challenge}`);
    await expect(page.getByTestId("device-connect-question")).toHaveText("Connect Test phone to plMail?");

    // The page opens the link itself; a browser with no app for the scheme
    // just stays, with the link on the button.
    await page.getByTestId("device-connect-confirm").click();

    const link = page.getByTestId("device-connect-open");

    await expect(link).toHaveAttribute("href", /^plmail:\/\/pair\?host=.+&code=[A-Za-z0-9_-]+#k=[A-Za-z0-9_-]{43}$/, { timeout: 15000 });

    const uri = new URL((await link.getAttribute("href"))!.replace("plmail://", "https://plmail.invalid/"));
    const code = uri.searchParams.get("code")!;

    const redeemed = await page.request.post("/device/pair", { data: { code, deviceName: "Test phone", verifier } });
    const body = await redeemed.json();

    expect(redeemed.status()).toBe(200);
    expect(body.username).toBe(email);
    expect(body.keys).toMatch(/^v1\./);
});

test("signing in on the way keeps the question waiting", async ({ page }) => {
    const email = `connector-${Date.now()}-${Math.floor(Math.random() * 1e6)}@plmail.test`;

    seedUser({ email, password: PASSWORD, stretched: true });

    const challenge = createHash("sha256").update(randomBytes(32).toString("base64url")).digest("base64url");

    await page.goto(`/device/connect?name=Test%20phone&challenge=${challenge}`);
    await expect(page).toHaveURL(/\/login/);

    await page.locator("#inputEmail").fill(email);
    await page.locator("#password").fill(PASSWORD);
    await page.getByRole("button", { name: "Sign in" }).click();

    await expect(page.getByTestId("device-connect-question")).toHaveText("Connect Test phone to plMail?", { timeout: SERVER_WAIT });
});

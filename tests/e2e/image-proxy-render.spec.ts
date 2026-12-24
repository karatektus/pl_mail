import { test, expect } from "./support/test";
import { mailRow, seed } from "./support/config";

/**
 * The spec the original rendering-security suite was missing.
 *
 * Its siblings prove a proxied image is REQUESTED through our own origin with a
 * signature, but they point at a `.invalid` host on purpose, so the proxy always
 * answers with the placeholder — they never prove a real image reaches the
 * eye. And "reaches the eye" is the whole feature: the mail body renders in a
 * sandbox with no `allow-same-origin`, an opaque origin whose `<img>` loads
 * carry NO session cookie. While the proxy route sat behind ROLE_USER those
 * cookieless requests were answered with the login page and every remote image
 * rendered broken (BUG 1); and even with a session the fetcher threw on a
 * forbidden curl option and served the placeholder for everything (BUG 2).
 *
 * So this asserts the one thing markup and top-frame fetches cannot: an opted-in
 * remote image, fetched by the proxy for a browser that sent no cookie, paints
 * real pixels INSIDE the opaque frame — naturalWidth > 0.
 *
 * Kept in sync with App\Command\Test\SeedRenderingCommand::SUBJECT_FETCHABLE.
 */
const SUBJECT = "E2E Fetchable Image";
const PROBE_ALT = "E2E Fetchable Render Probe";
const PICTURE_ALT = "E2E Picture Render Probe";
const FAILED_ALTS = ["E2E Failed Banner", "E2E Failed Declared Banner"];

test.beforeEach(() => {
    seed("seed-mail", "seed-rendering");
});

test.describe("image proxy · renders inside the opaque frame", () => {
    test("an opted-in remote image paints real pixels in the sandboxed frame", async ({ page }) => {
        // Watch the browser-visible proxy requests: the frame's origin is opaque,
        // so if these ever carried a cookie the isolation would be broken.
        const proxyRequests: string[] = [];
        page.on("request", (request) => {
            if (request.url().includes("/mail/image-proxy")) proxyRequests.push(request.url());
        });

        await page.goto("/mail/inbox");
        await mailRow(page, SUBJECT).click();

        const body = page.locator(".mail-message-body").first();
        await expect(body).toBeVisible();

        // The frame really is opaque — no allow-same-origin. This is the
        // condition that made the cookieless load necessary in the first place.
        const sandbox = await body.locator("iframe").getAttribute("sandbox");
        expect(sandbox).not.toContain("allow-same-origin");

        // Blocked by default: opt in.
        await expect(body.getByTestId("show-images")).toHaveText("Show images");
        await body.getByTestId("show-images").click();

        // The proxy was asked, over our own origin, with the minted signature.
        await expect.poll(() => proxyRequests.length, { timeout: 10_000 }).toBeGreaterThan(0);
        for (const url of proxyRequests) {
            expect(url).toMatch(/[?&]s=[0-9a-f]{32}/);
        }

        // THE assertion. Read straight off the element the browser built inside
        // the sandbox — a broken image (login HTML, or the placeholder) decodes
        // to naturalWidth 0; the real 550×368 JPEG does not.
        const probe = page
            .locator(".mail-message-body iframe")
            .first()
            .contentFrame()
            .locator(`img[alt="${PROBE_ALT}"]`);

        await expect
            .poll(async () => probe.evaluate((img: HTMLImageElement) => img.naturalWidth), {
                timeout: 15_000,
                message: "the proxied image must decode to real pixels inside the opaque frame",
            })
            .toBeGreaterThan(0);
    });

    /**
     * #1168: a bar with a sentence and three long links wrapped into a block
     * in a narrow pane. It is one row of short links now, with the standing
     * choices in a menu that stays on the screen.
     */
    for (const width of [1280, 390]) {
        test(`the images link and its menu fit, ${width}px wide`, async ({ page }) => {
            await page.setViewportSize({ width, height: 800 });
            await page.goto("/mail/inbox");
            await mailRow(page, SUBJECT).click();

            const row = page.locator(".mail-message-body").first().getByTestId("view-choices");
            await expect(row).toBeVisible();
            expect((await row.boundingBox())!.height).toBeLessThanOrEqual(30);

            await expect(row.getByTestId("always-show-images")).toBeHidden();
            await row.getByTestId("images-more").click();
            await expect(row.getByTestId("always-show-images-domain")).toBeVisible();

            const item = (await row.getByTestId("always-show-images-domain").boundingBox())!;
            expect(item.x).toBeGreaterThanOrEqual(0);
            expect(item.x + item.width).toBeLessThanOrEqual(width);
        });
    }

    /**
     * Regression guard: a `<picture>` source went to the frame with the
     * sender's URL on it, because only `<img src>` was proxied. The browser
     * draws a matching source instead of the `<img>`, the frame's `img-src`
     * refused the sender's host, and the picture was a broken icon with images
     * shown, on newsletters that build their header that way. The fallback `<img>`
     * here points at a host the proxy cannot reach, so real pixels can only
     * have come from the proxied source.
     */
    test("an opted-in <picture> source paints through the proxy, not the fallback", async ({ page }) => {
        await page.goto("/mail/inbox");
        await mailRow(page, SUBJECT).click();

        const body = page.locator(".mail-message-body").first();
        await expect(body).toBeVisible();
        await body.getByTestId("show-images").click();

        const probe = page
            .locator(".mail-message-body iframe")
            .first()
            .contentFrame()
            .locator(`img[alt="${PICTURE_ALT}"]`);

        await expect
            .poll(async () => probe.evaluate((img: HTMLImageElement) => [img.currentSrc, img.naturalWidth]), {
                timeout: 15_000,
                message: "the picture must be drawn from its proxied source",
            })
            .toEqual([expect.stringMatching(/\/mail\/image-proxy\?u=https[^&]*gstatic[^&]*&s=[0-9a-f]{32}$/), 550]);
    });

    /**
     * Regression guard: an image the proxy could not fetch was answered with a
     * 1×1 GIF, and a banner styled `width: 100%` stretched it into a square as
     * tall as the mail is wide, a screenful of blank above the text. The second
     * banner declares `width` and `height`, whose box the browser reserves for
     * an image with no ratio of its own.
     */
    test("an image that could not be fetched takes no height", async ({ page }) => {
        await page.goto("/mail/inbox");
        await mailRow(page, SUBJECT).click();

        const body = page.locator(".mail-message-body").first();
        await expect(body).toBeVisible();
        await body.getByTestId("show-images").click();

        const frame = page.locator(".mail-message-body iframe").first().contentFrame();

        for (const alt of FAILED_ALTS) {
            const banner = frame.locator(`img[alt="${alt}"]`);

            await expect
                .poll(
                    async () =>
                        banner.evaluate(
                            (img: HTMLImageElement) =>
                                img.complete && img.currentSrc.includes("/mail/image-proxy") && img.offsetHeight,
                        ),
                    { timeout: 15_000, message: `"${alt}" must collapse once its fetch failed` },
                )
                .toBe(0);
        }
    });

    /**
     * Regression guard: the frame was measured by its root's scrollHeight, which
     * is never less than the frame itself. Content that got shorter, as it does
     * here when the blocked banners' boxes give way to images that failed, left
     * the frame at the height it had and blank sheet under the mail.
     */
    test("the frame is as tall as its content after the content got shorter", async ({ page }) => {
        await page.goto("/mail/inbox");
        await mailRow(page, SUBJECT).click();

        const body = page.locator(".mail-message-body").first();
        await expect(body).toBeVisible();

        const iframe = body.locator("iframe");
        const frame = page.locator(".mail-message-body iframe").first().contentFrame();
        const contentHeight = () => frame.locator("html").evaluate((html) => html.getBoundingClientRect().height);
        const frameHeight = async () => (await iframe.boundingBox())?.height ?? 0;

        await expect.poll(async () => Math.abs((await frameHeight()) - (await contentHeight()))).toBeLessThanOrEqual(1);
        const blockedHeight = await frameHeight();

        await body.getByTestId("show-images").click();

        await expect
            .poll(async () => frame.locator(`img[alt="${FAILED_ALTS[1]}"]`).evaluate((img: HTMLImageElement) => img.offsetHeight))
            .toBe(0);
        await expect.poll(contentHeight, { timeout: 15_000 }).toBeLessThan(blockedHeight);
        await expect
            .poll(async () => Math.abs((await frameHeight()) - (await contentHeight())), {
                message: "the frame must give back the room its content no longer needs",
            })
            .toBeLessThanOrEqual(1);
    });

    /**
     * The cookieless leg, stated on its own. A context with no storage state
     * makes the same request the opaque frame does — no session — and the route
     * must answer it as an image, never bounce it to the login form. Behind
     * ROLE_USER this came back as a 302 (or the login HTML at 200): BUG 1.
     */
    test("a request with no session gets an image answer, not a login redirect", async ({ browser }, testInfo) => {
        const context = await browser.newContext({
            baseURL: testInfo.project.use.baseURL,
        });
        try {
            const anon = await context.newPage();

            const signed = await anon.request.get(
                "/mail/image-proxy?u=" +
                    encodeURIComponent("https://www.gstatic.com/webp/gallery/1.jpg") +
                    "&s=deadbeef",
                { maxRedirects: 0 },
            );

            // A forged signature is refused with the placeholder — but crucially
            // as an IMAGE, at 200, with no redirect to /login. That is the whole
            // of BUG 1: the anonymous frame is served, not challenged.
            expect(signed.status()).toBe(200);
            expect(signed.headers()["content-type"]).toBe("image/svg+xml");
        } finally {
            await context.close();
        }
    });
});

import { expect, type APIResponse, type BrowserContext, type Locator, type Page } from "@playwright/test";
import { execSync } from "node:child_process";

/**
 * Which parallel slot this process is.
 *
 * Playwright sets TEST_PARALLEL_INDEX in every worker before it loads a test
 * file, so a module-level constant here is already worker-specific.
 *
 * Deliberately the *parallel* index and not TEST_WORKER_INDEX: the latter keeps
 * counting up when a worker is replaced after a crash, which would seed an
 * unbounded number of users over a long run. The parallel index is bounded by
 * the worker count, so the pool of fixture users stays small and fixed.
 *
 * E2E_SLOT exists because TEST_PARALLEL_INDEX cannot be borrowed from outside:
 * Playwright SETS it in every worker, so exporting it in the shell is silently
 * overwritten and a second concurrent run of the suite lands on `e2e-w0` — the
 * same fixture user, whose mailbox `seed-mail` wipes. That is not theoretical.
 * It cost three separate investigations a round of results each: rows vanishing
 * mid-click, tests failing in one run and passing seconds later, all of it one
 * run deleting another's mail rather than any defect in the app.
 *
 * So the override goes FIRST, and it is the one thing Playwright does not
 * assign. Two suites can then share a stack — `E2E_SLOT=9 npx playwright test
 * ...` — without sharing a mailbox. Unset, which is every ordinary run and all
 * of CI, nothing changes: the parallel index still decides.
 */
/**
 * The origin the suite talks to.
 *
 * Exported so it has exactly one definition. playwright.config.ts puts this on
 * `use.baseURL`, which covers the page fixture — but NOT a context a spec
 * builds itself with `browser.newContext()`, and those have to be handed the
 * value. A spec once did that by reading `process.env.E2E_BASE_URL`
 * raw, without the fallback the config applies, so the whole spec failed with
 * "Cannot navigate to invalid URL" for anyone who had not exported that
 * variable — `npx playwright test` on a stock checkout, in other words, where
 * every other spec works fine off the default.
 *
 * Same default as compose.test.yaml's port mapping, from the same variable, so
 * the two cannot drift.
 */
export const BASE_URL =
    process.env.E2E_BASE_URL ?? `http://127.0.0.1:${process.env.TEST_HTTP_PORT ?? "8001"}`;

/**
 * How long to wait for something only the server can answer, in milliseconds.
 *
 * `expect.timeout` (5 s) is for a locator that will never match. A response is
 * a different question: it comes, and how soon depends on what else the one app
 * container is doing. Four workers on a Mac with another stack running had a
 * page that takes 0.2 s alone take more than five, and the wait for it failed
 * with everything working. Short of the 30 s a test has, so that a server that
 * never answers still fails here, with this wait named.
 */
export const SERVER_WAIT = 20_000;

export const WORKER_SLOT = process.env.E2E_SLOT ?? process.env.TEST_PARALLEL_INDEX ?? "0";

const SLOT = WORKER_SLOT;

/**
 * The user this worker owns.
 *
 * One user per parallel slot, not one user for the suite. `app:test:seed-mail`
 * deletes every thread on the account it seeds — harmless when a worker only
 * ever wipes its own mailbox, and destructive the moment two workers share one.
 * Giving each slot its own user is what makes `workers > 1` safe, and it is why
 * the seed commands grew an `--email` option (see App\Command\Test\TargetsTestUser).
 *
 * A side effect worth having: the suite becomes re-runnable against a warm
 * database, because nothing depends on a fixed address whose rows accumulate.
 */
/**
 * The zone the SERVER renders wall-clock times in.
 *
 * Mirrors `app.fallback_timezone` in config/services.yaml. The seeded users
 * leave `User::$timezone` null, so every time on a rendered page is formatted in
 * this zone regardless of where the browser or the runner think they are.
 *
 * A test that reads an hour off a page must therefore convert into THIS zone,
 * never with Node's `new Date().getHours()` — that is the runner's zone, which
 * is Europe/Berlin on a developer's machine and UTC on a GitHub runner. Tests
 * that get it wrong pass locally and fail only in CI, two hours out, looking
 * like a timing flake.
 */
export const APP_TIMEZONE = "Europe/Berlin";

export const TEST_USER = {
    email: `e2e-w${SLOT}@plmail.test`,
    password: process.env.APP_DEV_USER_PASSWORD ?? "e2e-password-change-me",
};

/**
 * The admin this worker owns, for the specs that need ROLE_ADMIN.
 *
 * Per-slot for the same reason: admin-panels.spec.ts and integrations.spec.ts
 * both used one hardcoded address, so with file-level parallelism they could
 * land on different workers and overwrite each other's setup.
 *
 * Note this is NOT the `e2e-admin@plmail.test` the PHPUnit controller tests
 * look for — that one is seeded by the test stack itself (compose.test.yaml),
 * so those tests no longer depend on the browser suite having run first.
 */
export const TEST_ADMIN = {
    email: `e2e-admin-w${SLOT}@plmail.test`,
    password: "e2e-admin-password",
};

/**
 * The two people in the README's pictures, who are nobody else.
 *
 * `app:test:seed-demo` does not add a mailbox to a user, it replaces what they
 * have: the calendar is wiped and rewritten, the address book goes, and every
 * custom label that is not the demo's own is removed. screenshots.spec.ts used
 * to do that to TEST_USER and TEST_ADMIN, which every regression spec on the
 * same slot then signed in as — an inbox badge one higher than live-counts
 * expected, an all-day birthday that became the first chip calendar-narrow-week
 * looked at, and all of it dated relative to the day of the seed, so the
 * failures arrived a day later and moved about.
 *
 * Nothing can clean that up afterwards, because what was deleted is not there
 * to put back. So the demo gets users of its own, and the command refuses
 * anyone who already owns a mailbox (see SeedDemoMailboxCommand).
 *
 * The admin is a second person rather than a flag on the first: an
 * administrator's chrome carries an Admin entry, and seven of the eight
 * pictures are of what an ordinary user sees.
 */
export const TEST_DEMO = {
    email: `e2e-demo-w${SLOT}@plmail.test`,
    password: "e2e-demo-password",
};

export const TEST_DEMO_ADMIN = {
    email: `e2e-demo-admin-w${SLOT}@plmail.test`,
    password: "e2e-demo-admin-password",
};

/**
 * Subjects seeded by `app:test:seed-mail` (kept in sync with the PHP command).
 * Each maps to one row the mail-UI specs act on independently.
 */
export const INBOX_SUBJECTS = {
    star: "E2E Star Me",
    archive: "E2E Archive Me",
    trash: "E2E Trash Me",
    read: "E2E Read Me",
} as const;

/**
 * How to invoke the Symfony console. Override E2E_CONSOLE when `php` is not on
 * PATH or the app runs elsewhere, e.g.
 *
 *   E2E_CONSOLE="docker compose exec -T php php bin/console"
 *   E2E_CONSOLE="symfony console"
 *
 * Each spec names the seed tasks it needs, so the override stays orthogonal to
 * *which* seeds run — a single "whole command" override could not express that,
 * and silently dropped label seeding when the label spec used it.
 */
const CONSOLE = process.env.E2E_CONSOLE ?? "php bin/console";

/**
 * Runs `app:test:<task>` for each task, in order, against this worker's user.
 *
 * The `--email` is not optional decoration: without it every worker would seed
 * the same mailbox, and `seed-mail` wipes the account it seeds.
 */
export function seed(...tasks: string[]): void {
    for (const task of tasks) {
        execSync(`${CONSOLE} app:test:${task} --email=${TEST_USER.email}`, {
            stdio: "inherit",
            env: { ...process.env, APP_ENV: "test" },
        });
    }
}

/**
 * Creates (or refreshes) a fixture user, defaulting to this worker's own.
 *
 * `--pending-onboarding` leaves the setup wizard unfinished; everything else
 * gets it marked complete, because the wizard opens over a backdrop that
 * swallows every click.
 *
 * `stretched` stores the password the way an account that has moved over to
 * browser-side stretching holds it; without it the account is on a hash of the
 * password itself and its first sign-in moves it. `changeRequired` makes the
 * password a one-time one, as an administrator's is. `withoutPassword` leaves
 * no usable password at all, as single sign-on creates an account; such a
 * person is signed in with rememberedSession(), never through the form.
 */
export function seedUser(
    options: {
        email?: string;
        password?: string;
        admin?: boolean;
        pendingOnboarding?: boolean;
        stretched?: boolean;
        changeRequired?: boolean;
        withoutPassword?: boolean;
    } = {},
): void {
    const email = options.email ?? TEST_USER.email;
    const password = options.password ?? TEST_USER.password;

    consoleCommand(
        [
            `app:test:seed-user --email=${email} --password=${password}`,
            options.admin ? "--admin" : "",
            options.pendingOnboarding ? "--pending-onboarding" : "",
            options.stretched ? "--stretched" : "",
            options.changeRequired ? "--change-required" : "",
            options.withoutPassword ? "--without-password" : "",
        ]
            .filter(Boolean)
            .join(" "),
    );
}

/**
 * Runs an arbitrary console command, for the few specs that need one which is
 * not an `app:test:` seed — currently only the two-factor spec, which has to
 * be able to put the shared test user back the way it found them even when the
 * test that enabled 2FA failed halfway.
 */
export function consoleCommand(command: string): void {
    execSync(`${CONSOLE} ${command}`, {
        stdio: "inherit",
        env: { ...process.env, APP_ENV: "test" },
    });
}

/** A console command's output, for the few specs that read what the server holds. */
export function consoleOutput(command: string): string {
    return execSync(`${CONSOLE} ${command}`, {
        env: { ...process.env, APP_ENV: "test" },
        encoding: "utf8",
    });
}

/**
 * The inbox row (`<li id="thread_{id}">`) carrying the given subject.
 */
export function mailRow(page: Page, subject: string): Locator {
    return page
        .locator('#message-list li[data-controller="mail--message-row"]')
        .filter({ hasText: subject });
}

/**
 * POSTs to an endpoint that takes the layout's `ajax` token in X-CSRF-Token,
 * the way the Stimulus controllers do. The token is read from a rendered
 * settings page rather than /mail/inbox, which would mark list rows as seen.
 */
/**
 * Presses one of the bulk actions that live under "More" in the toolbar above
 * a selection: Star, Mark as read, Mark as unread, Snooze, Label as, Mark as
 * spam. Archive, Delete and Move to are buttons of their own and need no help.
 *
 * Here rather than in each spec because nine files press these, and the day
 * the toolbar is rearranged again it should be one function that learns of it.
 */
export async function bulkMore(page: Page, name: string): Promise<void> {
    const actions = page.locator('[data-mail--list-toolbar-target="actions"]');

    await actions.getByRole("button", { name: "More", exact: true }).click();
    await actions.getByRole("menuitem", { name, exact: true }).click();
}

export async function ajaxPost(page: Page, url: string, data?: unknown): Promise<APIResponse> {
    const html = await (await page.request.get("/settings/appearance")).text();
    const token = /<meta name="csrf-token" content="([^"]*)"/.exec(html)?.[1] ?? "";

    return page.request.post(url, {
        headers: { "X-CSRF-Token": token },
        ...(undefined === data ? {} : { data }),
    });
}

/**
 * Signs out the way the user menu does: logout takes a CSRF token, so a plain
 * `page.goto("/logout")` is refused. Submits the page's own logout form, which
 * the topbar and the code prompt both render, so the request is same-origin.
 */
export async function logout(page: Page): Promise<void> {
    await page.locator('form[action="/logout"]').first().evaluate((form) => (form as HTMLFormElement).submit());
    await expect(page).toHaveURL(/\/login/);
}

/**
 * Drives the real login form at /login and waits for the authenticated
 * shell to land on the inbox.
 */
export async function login(
    page: Page,
    email: string = TEST_USER.email,
    password: string = TEST_USER.password,
): Promise<void> {
    await page.goto("/login");

    // The template may prefill from APP_DEV_USER_*; fill explicitly so the
    // test exercises real input regardless.
    await page.locator("#inputEmail").fill(email);
    await page.locator("#password").fill(password);

    await page.getByRole("button", { name: "Sign in" }).click();

    // The whole of SERVER_WAIT and not the five seconds a locator gets: this
    // waits for the server to check a password and draw the inbox, and with
    // every worker signing in at once on a busy machine it takes longer.
    await expect(page).toHaveURL(/\/mail\/inbox/, { timeout: SERVER_WAIT });
    await expect(
        page.getByRole("button", { name: `User menu for ${email}` }),
    ).toBeVisible();
}

/**
 * Signs a browser context in the way a single sign-on sign-in or a returning
 * "keep me signed in" visitor arrives: a REMEMBERME cookie and no session.
 * Minted by the firewall's own handler (app:test:remember-me), so it works for
 * an account that has no password the form could take.
 */
export async function rememberedSession(context: BrowserContext, email: string = TEST_USER.email): Promise<void> {
    const value = consoleOutput(`app:test:remember-me --email=${email}`).trim();

    await context.addCookies([{ name: "REMEMBERME", value, url: BASE_URL, httpOnly: true, sameSite: "Lax" }]);
}

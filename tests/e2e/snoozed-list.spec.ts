import { test, expect } from "./support/test";
import { APP_TIMEZONE, INBOX_SUBJECTS, mailRow, seed } from "./support/config";
import { rowAction } from "./support/rows";

/**
 * The Snoozed list says when each conversation comes back, and lets you cancel.
 *
 * Reported together with the menu findings, and the combination is what made it
 * serious: a conversation could be snoozed to a date the reader could not see,
 * in a folder they believed offered no way out — so it looked like mail that
 * had been put somewhere and lost.
 *
 * Half of that was already true and unfound: the menu does offer "wake now" on
 * an already-snoozed row. What was genuinely missing is the wake time. The row
 * showed the ARRIVAL time, which every other list shows and which is the one
 * thing this list is not about — there was no way to tell a mail returning in
 * an hour from one returning in a fortnight.
 */
test.beforeEach(() => {
    seed("seed-mail");
});

async function openSnoozeMenu(page: import("@playwright/test").Page, subject: string) {
    const row = mailRow(page, subject);
    await expect(row).toBeVisible();

    // Through the shared helper rather than a second copy of it. This file used
    // to hover and force-click by hand, which is how the snooze button came to
    // be pressed while invisible: the click landed on the row instead, and the
    // failure read as "the menu did not open" with nothing to say why.
    await rowAction(row, /snooze/i);

    // The list's one shared snooze menu (#496), opened for this row. It used
    // to be THIS row's own copy, found by scoping to the row: a page-wide
    // `.first()` then handed back whichever row's menu came first in the
    // document. There is one now, so its id is the whole answer, and the
    // assertion below is what proves it opened for this click.
    const menu = page.locator("#row-snooze-menu");

    // And the helper does not hand back a menu it has not seen open: callers go
    // straight to looking for an entry inside it, so a click that opened nothing
    // surfaced as "the snoozed row offers no way to cancel the snooze" — a
    // sentence about a missing feature, describing a menu that was not up.
    await expect(menu, `the ${subject} row's snooze menu did not open`).toBeVisible();

    return menu;
}

test("a snoozed conversation shows its wake time and can be woken", async ({ page }) => {
    // Long by nature rather than slow by accident: it seeds, opens two menus,
    // waits on two writes and walks three lists. On a two-vCPU runner carrying
    // five hundred other tests that legitimately outgrew the default budget and
    // timed out as a whole — no single assertion was wrong. test.slow() is the
    // sanctioned way to say a test needs more room, and it leaves every
    // assertion inside it on its own honest timeout.
    test.slow();

    await page.goto("/mail/inbox");

    const menu = await openSnoozeMenu(page, INBOX_SUBJECTS.read);
    await expect(menu).toBeVisible();

    // Whatever the menu is offering first — the soonest, by definition.
    const option = menu.locator("[data-snooze-key]:not([hidden])").first();
    const wakeAt = await option.getAttribute("data-mail--row-menus-until-param") ?? "";

    // Waited for AND asserted. Navigating before the write lands reads the
    // next list from before it, which fails as "the conversation is not there"
    // — indistinguishable from the feature being broken, and only on some runs.
    // A refused write answers just as promptly as a successful one, so the
    // status is checked rather than assumed.
    const snoozed = page.waitForResponse(
        (response) => response.url().includes("/snooze") && response.request().method() === "POST",
    );

    // NOT force. `force` skips the hit-target check, and skipping it here is
    // what produced a 90s timeout on a full run: the menu was still animating
    // open, so the click went to the option's centre while something else was
    // still over that point, and the event landed on the ROW instead. The trace
    // shows it exactly -- no POST to /snooze at all, and a POST to
    // /status/thread/<id>/read, which is the conversation being opened by a
    // click the test believed it had aimed at a menu entry. An honest click
    // waits for the option to be stable and actually hittable; if something
    // ever does cover it, the failure says so instead of quietly pressing
    // whatever is underneath.
    await option.click();

    expect((await snoozed).status(), "the snooze was refused").toBe(200);

    // Deliberately NOT asserting the row leaves the inbox here. It does not,
    // and that is its own reported finding — the row is removed locally by some
    // actions and not others, and the pager and empty state do not follow
    // either. Folding it into this test would make a snooze failure and a list
    // refresh failure indistinguishable.
    await page.goto("/mail/snoozed");

    const row = mailRow(page, INBOX_SUBJECTS.read);
    await expect(row).toBeVisible({ timeout: 10_000 });

    // The wake time, not the arrival time — compared against the instant the
    // menu actually posted, because "contains a digit" is satisfied by the
    // arrival time too and would pass with this fix reverted. Both clock
    // formats are accepted: which one renders is a user setting, and the claim
    // here is about WHICH TIME is shown rather than how it is written.
    // Read in the zone the PAGE renders in, not the one Node is running in.
    //
    // The row is formatted server-side in the user's zone, which falls back to
    // Europe/Berlin; `getHours()` answers in the runner's. Those are the same
    // thing on a developer's machine and two hours apart on a GitHub runner, so
    // this passed here and failed only on the tag: the mail came back at 18:00,
    // the row said 20:00, and the assertion reported the wrong TIME being shown
    // rather than the wrong CLOCK being read.
    //
    // See APP_TIMEZONE, and compose-scheduled-send's wallClockIn, which is the
    // same lesson learned in the same place.
    const hour = Number(
        new Intl.DateTimeFormat("en-GB", {
            timeZone: APP_TIMEZONE,
            hour: "2-digit",
            hour12: false,
        }).format(new Date(wakeAt)),
    ) % 24;
    const shown = await row.innerText();

    // `0?` because the hour is zero-padded on screen and not in a Date: at
    // 18:00 the menu's first option is "later today" and the row reads "18:00",
    // but a run that crosses 18:00 gets "tomorrow" instead and the row reads
    // "08:00" while this computed 8. Without the optional zero the test passes
    // all afternoon and fails in the evening, which is the worst shape a test
    // can have.
    expect(
        shown,
        `the row shows the arrival time rather than the ${hour}:00 it comes back at`,
    ).toMatch(new RegExp(`\\b0?(${hour}:00|${hour % 12 || 12}:00\\s*[AP]M)`, "i"));

    // And the way out exists.
    const snoozedMenu = await openSnoozeMenu(page, INBOX_SUBJECTS.read);

    // By its name, not `.last()`: if the entry were missing — which is the
    // thing being asserted — `.last()` would silently be "next week" and the
    // test would snooze the mail further while reporting success.
    // A menuitem: the rows' shared menu is a proper `role="menu"` (#496).
    const wakeNow = snoozedMenu.getByRole("menuitem", { name: /unsnooze/i });

    await expect(
        wakeNow,
        "the snoozed row offers no way to cancel the snooze",
    ).toBeVisible();

    const woken = page.waitForResponse(
        (response) => response.url().includes("/snooze") && response.request().method() === "POST",
    );

    // Not force, for the reason given at the first menu click above: an entry
    // in a menu that has been asserted visible does not need the hit-target
    // check disabled, and disabling it turns "something was over it" into a
    // click on whatever was underneath.
    await wakeNow.click();
    await woken;

    await page.goto("/mail/inbox");
    await expect(
        mailRow(page, INBOX_SUBJECTS.read),
        "waking it did not put it back in the inbox",
    ).toBeVisible({ timeout: 10_000 });
});

/**
 * The first snooze brings the Snoozed row, and the open conversation says
 * until when (#1142).
 *
 * The sidebar draws no Snoozed row while nothing is snoozed, and before #1142
 * it decided that once, when the page was drawn: the snooze patched a count
 * onto a row that was not there, and the only way to reach the snoozed mail
 * was a reload. Asserted without one, with More open, which the redraw has to
 * leave open: the Snoozed row is behind it for everybody who has not moved it.
 */
test("snoozing the first conversation adds the Snoozed row without a reload", async ({ page }) => {
    test.slow();

    await page.goto("/mail/inbox");

    const snoozedRow = page.locator('#sidebar a[href="/mail/snoozed"]');
    await expect(snoozedRow, "the seed already has something snoozed").toHaveCount(0);

    // More opened by hand first: the redraw has to leave it open, since the
    // row it is redrawn for is behind it. It came back shut at first.
    const more = page.locator("#sidebar [data-sidebar-more]");
    await more.locator("summary").click();
    await expect(more).toHaveAttribute("open", "");

    const menu = await openSnoozeMenu(page, INBOX_SUBJECTS.read);
    const snoozed = page.waitForResponse(
        (response) => response.url().includes("/snooze") && response.request().method() === "POST",
    );

    await menu.locator("[data-snooze-key]:not([hidden])").first().click();
    expect((await snoozed).status(), "the snooze was refused").toBe(200);

    await expect(snoozedRow, "the Snoozed row only appears after a reload").toHaveCount(1, { timeout: 10_000 });
    await expect(snoozedRow, "the redraw shut More, hiding the row it was redrawn for").toBeVisible();

    // Through the row that just appeared, not a fresh visit, and then the
    // conversation: it says it is snoozed.
    await snoozedRow.click();
    await mailRow(page, INBOX_SUBJECTS.read).click();

    const note = page.locator("[data-snooze-note]");
    await expect(note, "the open snoozed conversation says nothing about it").toBeVisible();
    await expect(note).toContainText(/snoozed until/i);

    // And Unsnooze on the note wakes it, and the note goes.
    const woken = page.waitForResponse(
        (response) => response.url().includes("/snooze") && response.request().method() === "POST",
    );

    await note.getByRole("button", { name: /unsnooze/i }).click();
    expect((await woken).status(), "the wake was refused").toBe(200);
    await expect(note, "the note stayed after the conversation was woken").toHaveCount(0);
});

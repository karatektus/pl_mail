import { test, expect, type Page } from "./support/test";
import { settled } from "./support/motion";
import { seed } from "./support/config";

/**
 * Addressing a message.
 *
 * The recipient fields are the part of compose that silently loses data: a
 * chip that never committed is an address the message will not go to, and the
 * form submits the underlying <select>, not what is on screen. So every
 * assertion here reads the committed chips rather than the text in the box.
 *
 * Suggestions come from the contact book, which the suite seeds none of —
 * contacts are learned from mail. They are made the way the application makes
 * them, by addressing a draft, which is also the round trip worth having.
 */

const DOCK = "#compose_dock";
const KNOWN = "recipients-known@example.test";
const OTHER = "recipients-other@example.test";

// The To field's own suggestion panel. A bare `.ts-dropdown` matches five
// elements in this window — the typeface and size pickers are Tom Selects too.
const TO_PANEL = "#compose_toAddresses-ts-dropdown";

test.beforeAll(() => {
    seed("seed-mail", "clear-drafts");
});

async function openCompose(page: Page): Promise<void> {
    await page.goto("/mail/inbox");
    await page.getByRole("link", { name: "Compose" }).first().click();
    await expect(page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control`).first()).toBeVisible();
}

/** The "To" field's committed chips. */
function chips(page: Page) {
    return page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control`).first().locator(".item");
}

async function addRecipient(page: Page, address: string): Promise<void> {
    const input = page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();

    await input.fill(address);
    await input.press("Enter");
}

test.describe("compose recipients", () => {
    test("a typed address becomes a chip, and several stay several", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, KNOWN);
        await addRecipient(page, OTHER);

        await expect(chips(page)).toHaveCount(2);
        await expect(chips(page).first()).toContainText(KNOWN);
    });

    /**
     * Removing one must remove that one. Tom Select renders chips and the
     * <select> separately, so a remove that only takes the chip away leaves
     * the address on the message.
     */
    test("removing a chip removes the address, not just the chip", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, KNOWN);
        await addRecipient(page, OTHER);

        await chips(page).first().locator(".remove").click();

        await expect(chips(page)).toHaveCount(1);
        await expect(chips(page).first()).toContainText(OTHER);

        // Read as values, not as text: Tom Select mints these options itself
        // and gives them no label, so their text content is empty while the
        // value is the address the form would submit.
        // By id, not position: the first <select> in the dock is the account
        // to send from, and Tom Select leaves the real recipient field hidden
        // beside the chips it renders.
        // Typed as HTMLSelectElement: `evaluate` infers SVGElement | HTMLElement
        // from a bare locator, and neither has selectedOptions — so this line
        // was the one thing in the repo that failed `npm run typecheck`.
        const selected = await page
            .locator(`${DOCK} select[id$="toAddresses"]`)
            .evaluate((node: HTMLSelectElement) =>
                Array.from(node.selectedOptions).map((option) => option.value),
            );

        expect(selected).toContain(OTHER);
        expect(selected).not.toContain(KNOWN);
    });

    /**
     * A typo in a chip is corrected in place: a double click puts the address
     * back in the box, Enter commits the fix, and it comes back where it was —
     * the first To recipient is who a template greets.
     */
    test("a double-clicked chip is corrected in place", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, "recipients-typo@exmaple.test");
        await addRecipient(page, OTHER);

        await chips(page).first().dblclick();

        const input = page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();
        await expect(input).toHaveValue("recipients-typo@exmaple.test");
        await expect(chips(page)).toHaveCount(1);

        await input.fill(KNOWN);
        await input.press("Enter");

        await expect(chips(page)).toHaveCount(2);
        await expect(chips(page).first()).toContainText(KNOWN);
        await expect(chips(page).nth(1)).toContainText(OTHER);
    });

    /** Leaving the box without Enter puts the chip back rather than losing it. */
    test("a chip opened for correction and left alone comes back", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, KNOWN);
        await chips(page).first().dblclick();
        await page.locator(`${DOCK} [data-compose--compose-target="subject"]`).click();

        await expect(chips(page)).toHaveCount(1);
        await expect(chips(page).first()).toContainText(KNOWN);
    });

    /**
     * Ctrl+A then Ctrl+C on the chips copies the recipients as a list another
     * client reads — and Ctrl+X takes them off, which is how a list moves to
     * Bcc from the keyboard.
     */
    test("selected chips copy and cut as a semicolon list", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, KNOWN);
        await addRecipient(page, OTHER);

        await page.evaluate(() => {
            const seen: string[] = [];
            (window as unknown as { copied: string[] }).copied = seen;
            for (const type of ["copy", "cut"]) {
                document.addEventListener(type, (event) => {
                    seen.push((event as ClipboardEvent).clipboardData?.getData("text/plain") ?? "");
                });
            }
        });

        const input = page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();
        await input.focus();

        // Two different "Ctrl"s. Selecting every chip is Tom Select's own
        // shortcut, and it picks Cmd or Ctrl from the user agent — which
        // Playwright's Desktop Chrome profile sets to Windows on every host.
        // Copying is the browser's, and follows the machine it runs on. So on
        // a Mac, ControlOrMeta+A pressed Cmd at a page waiting for Ctrl:
        // nothing was selected and the copy came out empty. A real Mac
        // browser says Macintosh, and Cmd+A works there.
        const selectAll = await page.evaluate(() => (/Mac/.test(navigator.userAgent) ? "Meta+a" : "Control+a"));
        await page.keyboard.press(selectAll);
        await page.keyboard.press("ControlOrMeta+c");

        const copied = () => page.evaluate(() => (window as unknown as { copied: string[] }).copied);

        // Matched loosely: an earlier spec may have given the contact a name,
        // and then the chip copies as `Name <address>`.
        await expect.poll(copied).toHaveLength(1);
        expect((await copied())[0]).toMatch(new RegExp(`${KNOWN}>?; .*${OTHER}`));
        await expect(chips(page)).toHaveCount(2);

        await page.keyboard.press("ControlOrMeta+x");

        await expect.poll(copied).toHaveLength(2);
        expect((await copied())[1]).toBe((await copied())[0]);
        await expect(chips(page)).toHaveCount(0);
    });

    /**
     * A chip dragged from To onto Cc moves there: it leaves To, and Cc holds
     * the same recipient. Pointer events, because Tom Select cancels the
     * mousedown a native drag would need.
     */
    test("a chip dragged from To to Cc moves there", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, KNOWN);
        await addRecipient(page, OTHER);

        await page.locator(DOCK).getByRole("button", { name: /^Cc$/ }).click();

        const cc = page.locator(`${DOCK} [data-compose--compose-target='ccField'] .ts-control`).first();
        const chip = chips(page).filter({ hasText: OTHER });
        const from = await chip.boundingBox();
        const to = await cc.boundingBox();

        if (null === from || null === to) {
            throw new Error("the chip or the Cc field is not on screen");
        }

        await page.mouse.move(from.x + 8, from.y + from.height / 2);
        await page.mouse.down();
        await page.mouse.move(to.x + to.width / 2, to.y + to.height / 2, { steps: 10 });
        await expect(page.locator(`${DOCK} .ts-wrapper.ts-drop-target`)).toHaveCount(1);
        await page.mouse.up();

        await expect(chips(page)).toHaveCount(1);
        await expect(chips(page).first()).toContainText(KNOWN);
        await expect(cc.locator(".item")).toHaveCount(1);
        await expect(cc.locator(".item")).toContainText(OTHER);
        await expect(page.locator(".ts-drag-ghost")).toHaveCount(0);
    });

    /** Cc and Bcc are their own fields, and must not collect the To address. */
    test("Cc and Bcc address separately", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, KNOWN);

        await page.locator(DOCK).getByRole("button", { name: /^Cc$/ }).click();

        const cc = page.locator(`${DOCK} [data-compose--compose-target='ccField'] .ts-control`).first();
        await cc.locator("input").fill(OTHER);
        await cc.locator("input").press("Enter");

        await expect(chips(page)).toHaveCount(1);
        await expect(cc.locator(".item")).toHaveCount(1);
        await expect(cc.locator(".item")).toContainText(OTHER);
    });

    /**
     * A list copied out of another client is several recipients, not one
     * search string: `;` from Outlook, `Name <address>,` from Gmail, or just
     * spaces. What is not an address stays in the box and is reported.
     */
    // The labels share one column, as wide as the widest shown: a translation
    // never has to fit a width chosen for English. A long text stands in for
    // one, so this does not hang on what any language says today.
    test("a long label widens the label column, and the fields stay in one line", async ({ page }) => {
        await openCompose(page);
        await page.locator(DOCK).getByRole("button", { name: "Cc", exact: true }).click();

        const cc = page.locator(`${DOCK} [data-compose--compose-target='ccField']`);
        await expect(cc).toBeVisible();

        const left = (selector: string): Promise<number> =>
            page.locator(selector).first().evaluate((node) => Math.round(node.getBoundingClientRect().left));
        const to = `${DOCK} [data-compose--compose-target='toField'] .ts-control`;
        const before = await left(to);

        const label = cc.locator("label");
        await label.evaluate((node) => {
            node.textContent = "A label far wider than forty pixels";
        });

        expect(await label.evaluate((node) => node.scrollWidth <= node.clientWidth)).toBe(true);
        expect(await left(to)).toBeGreaterThan(before);
        expect(await left(`${DOCK} [data-compose--compose-target='ccField'] .ts-control`)).toBe(await left(to));
        expect(await left(`${DOCK} [data-compose--compose-target='subject']`)).toBe(await left(to));
    });

    test("a pasted list becomes one chip per address", async ({ page }) => {
        await openCompose(page);

        await page.locator(DOCK).getByRole("button", { name: /^Cc$/ }).click();

        const cc = page.locator(`${DOCK} [data-compose--compose-target='ccField'] .ts-control`).first();
        const input = cc.locator("input");

        await input.focus();
        await input.evaluate((node, text) => {
            const data = new DataTransfer();
            data.setData("text/plain", text);
            node.dispatchEvent(new ClipboardEvent("paste", { clipboardData: data, bubbles: true, cancelable: true }));
        }, `${KNOWN}; "Doe, Jane" <${OTHER}> recipients-third@example.test, not-an-address; ${KNOWN}`);

        await expect(cc.locator(".item")).toHaveCount(3);
        await expect(input).toHaveValue("not-an-address");
        await expect(page.locator(`${DOCK} [data-compose--compose-target="errors"]`)).toContainText("not-an-address");
    });

    /**
     * Autocomplete over the contact book — which is the point of it, and the
     * reason a draft is saved first: contacts are learned, not seeded.
     */
    test("a known correspondent is suggested and committed by Tab", async ({ page }) => {
        await openCompose(page);
        await addRecipient(page, KNOWN);

        const saved = page.waitForResponse(
            (r) => r.url().includes("/compose/draft") && r.request().method() === "POST",
        );
        await page.locator(`${DOCK} [data-compose--compose-toolbar-target="editor"]`).fill("Learning a contact");
        await saved;

        await openCompose(page);

        const input = page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();
        await input.fill("recipients-known");

        await expect(page.locator(`${TO_PANEL} .active`)).toContainText(KNOWN);
        await input.press("Tab");

        await expect(chips(page)).toContainText(KNOWN);
    });

    /**
     * Enter in the recipient field commits a chip. It must not submit the
     * form — pressing it while addressing would send a message with no body,
     * and there is no taking that back beyond the undo window.
     */
    test("Enter commits a recipient rather than sending", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, KNOWN);

        await expect(chips(page)).toHaveCount(1);
        await expect(page.locator(`${DOCK} [data-compose--compose-toolbar-target="editor"]`)).toBeVisible();
    });
});

/**
 * What the To field does when it is unhappy, and what it does once it is happy
 * again.
 *
 * All of these came out of a minute of manual use, and none were things the
 * tests above could see: they assert what is COMMITTED, and these are about
 * what is SHOWN — a message that outlives its cause, a message that names the
 * wrong cause, text thrown away without being mentioned, and a suggestion panel
 * that reopens over the rest of the form.
 */
test.describe("the To field's feedback", () => {
    const ERRORS = `${DOCK} [data-compose--compose-target="errors"]`;

    function toInput(page: Page) {
        return page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();
    }

    /**
     * The complaint ends when the thing complained about is fixed.
     *
     * It used to stay indefinitely — cleared only by the next Send attempt —
     * holding the Subject row about 19px lower than it belongs the whole time.
     */
    test("the no-recipient message clears as soon as a recipient is added", async ({ page }) => {
        await openCompose(page);

        await page.locator(DOCK).getByRole("button", { name: "Send", exact: true }).click();

        const errors = page.locator(ERRORS);
        await expect(errors).toBeVisible();
        await expect(errors).toContainText(/at least one recipient/i);

        // The row it displaces is the point of the complaint, so measure the
        // displacement itself rather than the Subject row's absolute position —
        // committing a chip grows the To row by about as much as the message
        // shrinks it, and the two cancel out to no movement at all.
        const pushed = (await errors.boundingBox())!.height;
        expect(pushed, "the message takes up room while it is shown").toBeGreaterThan(0);

        await addRecipient(page, KNOWN);

        await expect(errors).toBeHidden();
        await expect(chips(page)).toHaveCount(1);
        expect(await errors.boundingBox(), "and gives it all back").toBeNull();
    });

    /**
     * Send with a malformed address in the box: say what is actually wrong, and
     * KEEP THE TEXT.
     *
     * It used to report "add at least one recipient" — true of the committed
     * chips, useless to someone looking at an address they had just typed — and
     * Tom Select then dropped the uncommittable string on blur, so the thing
     * that needed fixing vanished while being complained about.
     */
    test("Send on an invalid address says so, and does not throw the text away", async ({
        page,
    }) => {
        await openCompose(page);

        await toInput(page).fill("keine-gueltige-adresse");
        await page.locator(DOCK).getByRole("button", { name: "Send", exact: true }).click();

        const errors = page.locator(ERRORS);

        await expect(errors).toBeVisible();
        await expect(errors).toContainText(/not a valid email address/i);
        await expect(errors).not.toContainText(/at least one recipient/i);

        // Still there to be corrected.
        await expect(toInput(page)).toHaveValue("keine-gueltige-adresse");
        await expect(chips(page)).toHaveCount(0);
    });

    /**
     * A valid address typed but never confirmed is still an address the user
     * entered. Send commits it rather than reporting an empty field.
     */
    test("Send commits an address that was typed but not confirmed", async ({ page }) => {
        await openCompose(page);

        await toInput(page).fill(OTHER);
        await page
            .locator(`${DOCK} [data-compose--compose-target="subject"]`)
            .fill("Uncommitted recipient");
        await page
            .locator(`${DOCK} [data-compose--compose-toolbar-target="editor"]`)
            .fill("Body text long enough to matter.");

        await page.locator(DOCK).getByRole("button", { name: "Send", exact: true }).click();

        await expect(page.locator(ERRORS)).toBeHidden();
        await expect(page.locator(`${DOCK} .compose-window`)).toHaveCount(0, { timeout: 10_000 });
    });

    /**
     * The suggestion panel does not reopen over the rest of the form.
     *
     * After Enter it used to spring back — covering the Subject row and the top
     * of the body — and to return on every subsequent focus, so Subject was
     * repeatedly unreachable with a mouse.
     */
    test("the suggestion panel stays shut after a chip is committed", async ({ page }) => {
        await openCompose(page);

        const dropdown = page.locator(`${DOCK} .ts-dropdown`).first();

        await addRecipient(page, KNOWN);
        await expect(chips(page)).toHaveCount(1);
        await expect(dropdown).toBeHidden();

        // And it stays shut when focus comes back — what made Subject
        // unreachable was the reopening, not the first opening.
        await toInput(page).click();
        await expect(dropdown).toBeHidden();

        // Measured rather than inferred: the Subject row can actually be
        // clicked, which is the complaint in its original form.
        const subject = page.locator(`${DOCK} [data-compose--compose-target="subject"]`);

        // Click and assert TOGETHER, retried. Tom Select settles its own focus
        // asynchronously after a chip commits, so a single click followed by a
        // single assertion races it — under a full-suite load the click landed
        // while the control was still handing focus back and the assertion read
        // the state mid-flight.
        //
        // This does not paper over the bug it was written for. If the panel
        // really were stealing focus back, every attempt would lose it again
        // and the poll would still fail — what it tolerates is the settling,
        // not a thief. Clicking a text input twice is idempotent.
        await expect(async () => {
            await subject.click();

            await expect(subject).toBeFocused({ timeout: 1_000 });
        }).toPass({ timeout: 10_000 });
    });

    /**
     * The refusal is tied to the field it is about.
     *
     * It was announced (`role="alert"`) and otherwise orphaned: the combobox
     * reported `aria-invalid` null and `aria-describedby` null, so anyone
     * arriving at the input afterwards had no way to know it was the thing
     * being complained about. The calendar form does this properly; compose was
     * the outlier.
     */
    test("the refusal is wired to the input, and unwired again when it clears", async ({
        page,
    }) => {
        await openCompose(page);

        const input = toInput(page);
        const errors = page.locator(ERRORS);

        await page.locator(DOCK).getByRole("button", { name: "Send", exact: true }).click();
        await expect(errors).toBeVisible();

        await expect(input).toHaveAttribute("aria-invalid", "true");

        const describedBy = await input.getAttribute("aria-describedby");
        expect(describedBy, "the input points at the message").toBeTruthy();
        expect(await errors.getAttribute("id")).toBe(describedBy);

        await addRecipient(page, KNOWN);

        await expect(errors).toBeHidden();
        await expect(input).not.toHaveAttribute("aria-invalid", "true");
    });
});

/**
 * Clicking out of the To field with the mouse.
 *
 * Driven with real mouse clicks at real coordinates, deliberately: the keyboard
 * path (Enter, then Tab) is what every spec above uses, and it was never broken.
 * The reported fault exists only for a pointer, because it is about what is
 * PAINTED where the user aims.
 *
 * The bug: `.ts-dropdown` is absolutely positioned, so the suggestion panel took
 * up no room and hung over the rows below it. Measured on the dock window, the
 * Subject input sat at y=346..366 and the open panel at y=331..412 — covering it
 * completely, label and all, so `document.elementFromPoint` at the centre of the
 * Subject field answered `.option` / `.create` rather than the input.
 *
 * Both reported symptoms are that one fact:
 *
 *   • the click lands on the "Add <typed>" row, which commits the address and
 *     leaves focus in the control — so the subject typed next went into the
 *     recipient box, and a second click was needed to get out of it;
 *   • or it lands on a highlighted SUGGESTION, which enrols a contact nobody
 *     chose onto a message the user believes they are still addressing. That is
 *     the mis-addressing risk, and it is why these click by coordinate rather
 *     than by locator: a locator click REFUSES when something covers the
 *     target, which is exactly the condition under test, so it would have
 *     reported this bug as a timeout instead of as the wrong recipient.
 */
/**
 * A panel nobody asked for is not a suggestion.
 *
 * Tom Select reopens its dropdown on every focus, and after Enter it refreshes
 * it against the query it has just turned into a chip — so the window used to
 * grow an empty panel over the Subject row whenever the field was touched,
 * offering "No results found" about nothing. The dock is the calmer of the two
 * cases (the inline forward opens with the caret already in To, which is where
 * this was loudest — see compose-inline-header.spec.ts), and the rule is the
 * same in both: the panel opens on a query, and a query means typing.
 */
test.describe("the suggestion panel opens on typing and nothing else", () => {
    function toInput(page: Page) {
        return page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();
    }

    test("focusing the field does not open it", async ({ page }) => {
        await openCompose(page);

        await toInput(page).click();
        await expect(toInput(page)).toBeFocused();
        await page.waitForTimeout(500);

        await expect(page.locator(TO_PANEL)).toBeHidden();
    });

    test("typing opens it, and committing the chip closes it again", async ({ page }) => {
        await openCompose(page);

        await toInput(page).pressSequentially(OTHER, { delay: 20 });
        await expect(page.locator(TO_PANEL)).toBeVisible();

        await toInput(page).press("Enter");
        await expect(chips(page)).toHaveCount(1);

        // The query that produced the chip is spent, and the field still has
        // focus — which is precisely when the panel used to spring back.
        await expect(page.locator(TO_PANEL)).toBeHidden();
    });
});

test.describe("clicking out of the To field", () => {
    const SUBJECT = `${DOCK} input[id$="subject"]`;

    function toInput(page: Page) {
        return page.locator(`${DOCK} [data-compose--compose-target='toField'] .ts-control input`).first();
    }

    /** The tag name of whatever is actually on top at the Subject input's centre. */
    async function whatCoversSubject(page: Page): Promise<string | null> {
        return page.evaluate(() => {
            const subject = document.querySelector('#compose_dock input[id$="subject"]');

            if (subject === null) {
                return null;
            }

            const box = subject.getBoundingClientRect();
            const top = document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2);

            return top === null ? null : top.tagName;
        });
    }

    /**
     * The reported one: the suggestion list must not move the window.
     *
     * The dock is anchored bottom-right and the window used to be
     * content-sized, so the list appearing grew it and the whole thing climbed
     * the screen — then dropped back when the list closed. Typing a recipient
     * made the dialog jump.
     *
     * The obvious fix is to take the list out of the flow, and it is wrong: the
     * test below this one says why, and it cost a mis-addressed mail the first
     * time. So the list stays in the flow and the window stops resizing, which
     * is what this pins.
     *
     * Both halves are asserted together on purpose. Either one alone is
     * satisfiable by breaking the other — a fixed window with an overlaid list
     * passes this and covers Subject; an in-flow list in a growing window
     * passes the next test and moves the dialog.
     */
    test("the suggestion panel does not move the compose window", async ({ page }) => {
        await openCompose(page);

        // After the entrance: a box measured mid-animation is not the settled
        // one, and every later comparison would inherit the difference.
        await settled(page);

        const window_ = page.locator(`${DOCK} .compose-window`);
        const before = await window_.boundingBox();

        const input = toInput(page);
        await input.click();
        await input.pressSequentially(OTHER, { delay: 20 });

        await expect(page.locator(TO_PANEL)).toBeVisible();

        const after = await window_.boundingBox();

        expect(after, "the window vanished").not.toBeNull();
        expect(after!.height, "the window grew to make room for the panel").toBe(before!.height);
        expect(after!.y, "the window moved up the screen").toBe(before!.y);
    });

    /**
     * The root cause, asserted on its own: whatever else the panel does, it may
     * not be over the next field. Separate from the behavioural tests below
     * because it fails with the actual fault ("a DIV is on top of the Subject
     * input") rather than with a downstream symptom.
     */
    test("the suggestion panel never covers the Subject field", async ({ page }) => {
        await openCompose(page);

        const input = toInput(page);
        await input.click();
        await input.pressSequentially(OTHER, { delay: 20 });

        await expect(page.locator(TO_PANEL)).toBeVisible();

        expect(
            await whatCoversSubject(page),
            "the Subject input must be the topmost element at its own centre",
        ).toBe("INPUT");
    });

    /**
     * 1a. One click, one focus change, and the text goes where it was aimed.
     * The tester's `document.activeElement` read `compose_toAddresses-ts-control`
     * after this click, and the subject they then typed appeared as recipient text.
     */
    test("one click on Subject moves focus there, and what is typed next lands in it", async ({
        page,
    }) => {
        await openCompose(page);

        const input = toInput(page);
        await input.click();
        await input.pressSequentially(OTHER, { delay: 20 });
        await expect(page.locator(TO_PANEL)).toBeVisible();

        await page.locator(SUBJECT).click();

        await expect(page.locator(SUBJECT)).toBeFocused();

        await page.keyboard.type("Quarterly numbers");

        await expect(page.locator(SUBJECT)).toHaveValue("Quarterly numbers");
    });

    /**
     * 1c. Moving on straight after Enter. Tom Select refreshes the panel 300ms
     * after the last keystroke, and that refresh opens the panel and focuses
     * the field — wherever the caret had gone by then. Writing the message at
     * 40ms a key spans that moment, and before the fix the caret jumped back
     * into To after "The eng"; the rest became a refused address.
     */
    test("a refresh still pending when To is left does not pull the caret back", async ({ page }) => {
        await openCompose(page);

        await addRecipient(page, OTHER);

        const editor = page.locator(`${DOCK} [data-compose--compose-toolbar-target="editor"]`);
        await editor.press("Control+Home");
        await editor.pressSequentially("The engine works, quietly.", { delay: 40 });

        await expect(editor).toContainText("The engine works, quietly.");
        await expect(toInput(page)).toHaveValue("");
        await expect(chips(page)).toHaveCount(1);
    });

    /**
     * 1b. The mis-addressing one: a suggestion that is merely HIGHLIGHTED is not
     * a suggestion that was CHOSEN, and clicking elsewhere must not enrol it. In
     * the report this silently added `Paul Lützner <mail@pluetzner.de>` to a
     * message addressed to somebody else.
     *
     * Asserted on the <select> rather than on the chips: the chips are Tom
     * Select's rendering, and the <select> is what the form actually submits.
     */
    test("a highlighted suggestion is not committed by clicking away", async ({ page }) => {
        // Contacts are learned, not seeded — address a draft to make one.
        await openCompose(page);
        await addRecipient(page, KNOWN);

        const saved = page.waitForResponse(
            (r) => r.url().includes("/compose/draft") && r.request().method() === "POST",
        );
        await page
            .locator(`${DOCK} [data-compose--compose-toolbar-target="editor"]`)
            .fill("Learning a contact");
        await saved;

        await openCompose(page);

        const input = toInput(page);
        await input.click();
        await input.pressSequentially("recipients-known", { delay: 20 });

        // The condition under test: a suggestion is highlighted, and nothing has
        // been clicked or Tab-ed to accept it.
        await expect(page.locator(`${TO_PANEL} .active`)).toContainText(KNOWN);

        await page.locator(SUBJECT).click();
        await expect(page.locator(SUBJECT)).toBeFocused();

        const selected = await page
            .locator(`${DOCK} select[id$="toAddresses"]`)
            .evaluate((node: HTMLSelectElement) =>
                Array.from(node.selectedOptions).map((option) => option.value),
            );

        expect(selected, "clicking Subject must not enrol the highlighted contact").toHaveLength(0);
    });

    /**
     * The same onto the message body, which the panel also overhung — in the
     * report that one added `Amazon.de <shipment-tracking@amazon.de>`.
     */
    test("a highlighted suggestion is not committed by clicking into the body", async ({
        page,
    }) => {
        await openCompose(page);

        const input = toInput(page);
        await input.click();
        await input.pressSequentially("recipients-known", { delay: 20 });
        await expect(page.locator(`${TO_PANEL} .active`)).toContainText(KNOWN);

        await page.locator(`${DOCK} [data-compose--compose-toolbar-target="editor"]`).click();

        const selected = await page
            .locator(`${DOCK} select[id$="toAddresses"]`)
            .evaluate((node: HTMLSelectElement) =>
                Array.from(node.selectedOptions).map((option) => option.value),
            );

        expect(selected, "clicking the body must not enrol the highlighted contact").toHaveLength(0);
    });
});

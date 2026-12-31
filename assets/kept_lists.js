import { rowType } from "./mail_selection.js";

/**
 * The inbox's tabs, kept: a click on one shows the list the browser last had
 * of it, at once, and the list is brought up to date behind it (#1302). A
 * setting, off by default: User::$instantTabs.
 *
 * What is kept is the server's own answer for each tab, in this page's memory.
 * When Turbo asks for one of them it is answered from here, so the click is an
 * ordinary frame navigation in every other respect. mail--mail-pane then
 * re-reads the list in place (isCopy()), as it does after a sync.
 *
 * The tabs that are not open are read one at a time while the page is looked
 * at, and again about once a minute if mail has changed.
 *
 * A copy may be a little old, and the refresh half a second later puts that
 * right. The one thing taken care of is the reader's own action: a copy that
 * holds the conversation is dropped, so what was archived, deleted or read a
 * moment ago does not come back as it was.
 */

const FRAME_ID  = "inbox-list-frame";
const FRAME_TAG = `<turbo-frame id="${FRAME_ID}"`;
const TAB_LINK  = `#${FRAME_ID} a[data-category-tab-link]`;

/** Quiet time before the next tab is read. */
const IDLE_MS = 1200;

/** Between two reads of a tab after a change. */
const RECHECK_MS = 60_000;

/** Read again before a copy gets to MAX_AGE_MS, past which it is not shown. */
const RENEW_MS   = 4 * 60_000;
const MAX_AGE_MS = 5 * 60_000;

/** What the page reports or saves by itself, and no list shows. */
const HARMLESS = /^\/(mail\/(sidebar\/|threads\/listed)|mail\/thread\/\d+\/(presence|summary)|mail\/message\/\d+\/translation|layout\/news|client-error$|compose\/(draft|assist|attachments?|inline-image|image-size))/;

/** @type {Map<string, {html: string, read: number, changes: number}>} by address */
const copies = new Map();

/** Moves with every action of the reader's: an answer asked for before it is not kept. */
let actions = 0;

/** How often the page has been told that mail changed. */
let changes = 0;

/** Counts the lists somebody asked for: only the last one is drawn. */
let asked = 0;

let on = false;
let send = null;
let timer = null;
let reading = false;

const keyOf = (url) => {
    const { pathname, search } = new URL(url, window.location.href);

    return pathname + search;
};

/**
 * The tabs on screen that are kept. Only the unified inbox's: an account's own
 * page holds the session's lock while it is made, so reading its tabs unasked
 * would make every click wait. And none that names an order, which opening it
 * would store.
 */
const tabs = () => [...document.querySelectorAll(TAB_LINK)]
    .map((link) => keyOf(link.href))
    .filter((key) => key.startsWith("/mail/inbox") && false === /[?&]sort=/.test(key));

const age = (key) => Date.now() - (copies.get(key)?.read ?? 0);

/** Whether a list that is about to be shown came from here, and so has to be re-read. */
export function isCopy(frame) {
    return undefined !== frame?.dataset.copy;
}

/** Mail changed, by whatever route: the copies are read again when there is time. */
export function listsMayHaveChanged() {
    changes++;
    schedule();
}

/** A copy, as the answer to Turbo's request. `url` is where Turbo reads the new address from. */
function answerFrom({ html }, key) {
    const response = new Response(html.replace(FRAME_TAG, `${FRAME_TAG} data-copy`), {
        headers: { "Content-Type": "text/html; charset=UTF-8" },
    });

    Object.defineProperty(response, "url", { value: window.location.origin + key });

    return response;
}

/** Ask the server, and keep what it says about a tab. */
async function ask(key, resource, options) {
    const before   = { actions, changes };
    const response = await send(resource, options);

    if (true === response.ok && keyOf(response.url) === key && true === tabs().includes(key)) {
        response.clone().text().then((html) => {
            if (before.actions === actions && true === html.includes(FRAME_TAG)) {
                copies.set(key, { html, read: Date.now(), changes: before.changes });
            }
        }).catch(() => {});
    }

    return response;
}

/** The conversations an action is about, or null when that cannot be told. */
function conversationsIn(path, body) {
    const one = /^\/status\/thread\/(\d+)\//.exec(path);

    if (null !== one) {
        return [one[1]];
    }

    try {
        const { ids, all } = JSON.parse(body);

        // A row of the email view wears an email's id.
        return path.startsWith("/status/bulk/") && true !== all && "thread" === rowType() ? ids.map(String) : null;
    } catch {
        return null;
    }
}

/** An action of the reader's: before it leaves, and once more when the server has done it. */
async function act(path, resource, options) {
    const ids  = conversationsIn(path, options?.body);
    const drop = () => {
        actions++;

        for (const [key, { html }] of copies) {
            if (null === ids || ids.some((id) => html.includes(`id="thread_${id}"`))) {
                copies.delete(key);
            }
        }
    };

    drop();

    try {
        return await send(resource, options);
    } finally {
        drop();
        schedule();
    }
}

/** Read one tab that has no copy or an old one, then come back for the next. */
async function readNext() {
    timer = null;

    if (false === on || true === document.hidden || true === reading) {
        return;
    }

    const wanted = tabs();

    // Of another inbox, or another view.
    [...copies.keys()].filter((key) => false === wanted.includes(key)).forEach((key) => copies.delete(key));

    const next = wanted.find((key) => age(key) >= RENEW_MS || (copies.get(key).changes !== changes && age(key) >= RECHECK_MS));

    if (undefined === next) {
        schedule(RECHECK_MS / 4);

        return;
    }

    reading = true;

    // As a prefetch, which the server does not count as having been seen.
    const response = await ask(next, next, {
        headers: { "Turbo-Frame": FRAME_ID, "X-Sec-Purpose": "prefetch", Accept: "text/html, application/xhtml+xml" },
        priority: "low",
    }).catch(() => null);

    reading = false;

    // Signed out, offline or an error: a minute's rest. Otherwise the next one.
    schedule(true === response?.ok && false === response.redirected ? IDLE_MS : RECHECK_MS);
}

function schedule(after = IDLE_MS) {
    if (true === on && null === timer) {
        timer = setTimeout(readNext, after);
    }
}

/**
 * Installed by mail--mail-pane, once per page and only with the setting on.
 * Turbo asks through window.fetch each time, so it is reached here.
 */
export function keepLists(wanted) {
    on = wanted;

    if (false === on) {
        copies.clear();

        return;
    }

    schedule();

    if (null !== send) {
        return;
    }

    send = window.fetch.bind(window);

    window.fetch = async (resource, options) => {
        const url    = new URL(resource instanceof Request ? resource.url : resource, window.location.href);
        const method = (options?.method ?? resource.method ?? "GET").toUpperCase();

        if (false === on || url.origin !== window.location.origin) {
            return send(resource, options);
        }

        if ("GET" !== method && "HEAD" !== method) {
            return true === HARMLESS.test(url.pathname) ? send(resource, options) : act(url.pathname, resource, options);
        }

        const headers = new Headers(options?.headers);

        if (headers.get("Turbo-Frame") !== FRAME_ID) {
            return send(resource, options);
        }

        const key  = keyOf(url);
        // A look ahead is nobody's click, and may still become one.
        const mine = "prefetch" === headers.get("X-Sec-Purpose") ? null : ++asked;

        if (true === copies.has(key) && age(key) < MAX_AGE_MS) {
            return answerFrom(copies.get(key), key);
        }

        const response = await ask(key, resource, options);

        // Turbo loses track of a slow request when a later click is answered at
        // once, and would draw it over the newer list.
        if (null !== mine && mine !== asked) {
            throw new DOMException("Another list was asked for since.", "AbortError");
        }

        return response;
    };

    document.addEventListener("visibilitychange", () => schedule());
}

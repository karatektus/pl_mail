import { csrfToken } from "./csrf.js";

/**
 * Tells the server about a one-off choice on a message, "Show images" or
 * "Show as sent", so the message opens that way next time too. The page has
 * already done what was asked by the time this is sent; the request only
 * records it. An element without a `data-keep-url` (a body decrypted in the
 * browser, a message in Spam) records nothing.
 */
export function keepChoice(element, fields = {}) {
    const url = element?.dataset.keepUrl;
    if (!url) return;

    const body = new FormData();
    for (const [name, value] of Object.entries(fields)) body.append(name, value);

    fetch(url, {
        method:    "POST",
        body,
        headers:   { "X-Requested-With": "XMLHttpRequest", "X-CSRF-Token": csrfToken() },
        keepalive: true,
    }).catch((error) => console.warn("plMail: the choice was not kept for this message", error));
}

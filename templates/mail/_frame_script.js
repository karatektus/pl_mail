(function () {
    "use strict";
    // This script is the ONLY script that can run in here. `script-src
    // 'nonce-…'` in the CSP above means markup arriving in an email cannot
    // execute even if it somehow survived the sanitizer — it has no nonce, and
    // it cannot read this one, because reading it would require running.
    var send = function (message) { parent.postMessage(message, "*"); };

    // A sender's viewport units, taken back out. The inline styles are the
    // mail's design and survive the sanitizer, so `min-height: 100vh` arrives
    // intact — and in here "the viewport" is this frame, whose height is
    // whatever was last reported from in here. A wrapper that is one viewport
    // tall with a footer under it measures viewport + footer, the frame grows
    // to fit, the wrapper is a viewport tall again, and the message runs away
    // down the page a footer at a time, taking everything below it along.
    // Nothing sized by the viewport can mean anything in a frame sized by its
    // content, so those declarations go and the element takes its own height.
    var VIEWPORT_UNIT = /[\d.](?:[sld]?v(?:h|b|min|max))\b/i;
    var dropViewportUnits = function () {
        document.querySelectorAll("[style]").forEach(function (element) {
            var style = element.style;
            for (var i = style.length - 1; i >= 0; i--) {
                var property = style[i];
                if (VIEWPORT_UNIT.test(style.getPropertyValue(property))) { style.removeProperty(property); }
            }
        });
    };
    dropViewportUnits();

    var lastHeight = -1;
    var lastWidth = window.innerWidth;
    var measure = function () {
        return Math.max(
            document.body.scrollHeight,
            document.documentElement.scrollHeight
        );
    };
    var reportHeight = function (force) {
        var height = measure();
        if (force === true || height !== lastHeight) { lastHeight = height; send({ plmail: "height", height: height }); }
    };
    // Set while a collapse is waiting for the parent to shrink the frame — see
    // the quote toggle below, which is the only thing that sets it.
    var shrinking = false;
    var changed = function () { if (shrinking) { return; } reportHeight(false); };

    // The backstop for the same loop by any other route — a stylesheet rule
    // rather than an inline style, which dropViewportUnits() does not reach.
    // What a loop looks like from in here: the parent made the frame taller,
    // the width did not change, and the content grew by exactly as much as the
    // frame did. That is the content following the frame, not the content
    // changing, so it is taken as read and not reported: reporting it is what
    // closes the loop. Resize steps run before ResizeObserver callbacks, so
    // the observer below then finds nothing new either.
    //
    // "By exactly as much" is the whole test, and it has to be. A first version
    // swallowed ANY height it found after a resize, and an image that happened
    // to arrive between the parent's resize and this handler was swallowed
    // with it — the message was cut off at the height it had before the image.
    // An image adds its own height; only a viewport-sized element adds the
    // frame's.
    var lastFrameHeight = window.innerHeight;
    var resized = function () {
        shrinking = false;
        var grewBy = window.innerHeight - lastFrameHeight;
        lastFrameHeight = window.innerHeight;

        if (window.innerWidth !== lastWidth) { lastWidth = window.innerWidth; changed(); return; }

        var height = measure();
        if (grewBy !== 0 && Math.abs((height - lastHeight) - grewBy) <= 1) { lastHeight = height; return; }

        changed();
    };

    window.addEventListener("load", changed);
    document.addEventListener("DOMContentLoaded", changed);
    // Images settle after layout, and a mail is mostly images.
    window.addEventListener("resize", resized);
    if (window.ResizeObserver) { new ResizeObserver(changed).observe(document.documentElement); }

    // ── Dark reading (#230) ─────────────────────────────────────────────
    // Whether the sheet is dark, which message this is in colour terms, and
    // so how it is drawn — the stylesheet above draws each answer, keyed on
    // data-plmail-render on the root. The phone apps' decision
    // (MessageColorProfile), made here rather than on the server because an
    // encrypted message's body only ever exists in the browser.
    //
    // The sheet's darkness starts as the server rendered it, so a dark theme
    // does not flash white, and the parent's theme message has the last word.
    var root = document.documentElement;
    var dark = root.getAttribute("data-plmail-dark") === "on"
        || (root.getAttribute("data-plmail-dark") === "auto"
            && !!window.matchMedia && window.matchMedia("(prefers-color-scheme: dark)").matches);
    var original = false;
    var lastReport = "";

    // Whether the mail brought colours of its own: any element that paints a
    // text colour, a background colour or a background picture, read from
    // the elements themselves. The phones read the markup as text; here the
    // DOM is to hand, so `border-left-color` on a quoted reply's hairline, or
    // a mail ABOUT css, cannot be mistaken for a palette.
    //
    // No third, "has its own dark mode" answer as on the phones: the
    // sanitizer flattens a mail's <style> into inline styles and drops the
    // rest, so a `prefers-color-scheme` rule never reaches this frame.
    //
    // The page colour (#858) and the "show quoted text" pill are the server's
    // own markup, not the sender's palette. A blocked background picture
    // waits in data-plmail-style and counts as the picture it is.
    var paints = function (element) {
        if (element.nodeName === "SCRIPT" || element.hasAttribute("data-plmail-page") || element.hasAttribute("data-plmail-quote-toggle")) { return false; }
        if (element.hasAttribute("bgcolor") || element.hasAttribute("background") || element.hasAttribute("data-plmail-style")) { return true; }
        if (element.nodeName === "FONT" && element.hasAttribute("color")) { return true; }
        var style = element.style;
        return !!style && (style.color !== "" || style.backgroundColor !== "" || (style.backgroundImage !== "" && style.backgroundImage !== "none"));
    };
    var colours = null;
    var hasColours = function () {
        if (colours === null) { colours = Array.prototype.some.call(document.body.querySelectorAll("*"), paints); }
        return colours;
    };

    // `force` re-sends an unchanged answer. The first one is sent while the
    // parent may not be listening yet (see "measure" below), so the parent's
    // theme message, proof it is, is answered whether or not anything changed.
    var render = function (force) {
        var treatment = "original";
        if (dark && !original) { treatment = hasColours() ? "inverted" : "restyled"; }

        if (dark) { root.setAttribute("data-plmail-dark", "on"); } else { root.removeAttribute("data-plmail-dark"); }
        root.setAttribute("data-plmail-render", treatment);

        // Told to the parent, which offers "Show as sent" wherever the mail
        // was changed and "Show dark" while it is shown as sent.
        var adapted = treatment !== "original";
        var report = (adapted ? "a" : "") + (dark && original ? "o" : "");
        if (force === true || report !== lastReport) {
            lastReport = report;
            send({ plmail: "render", adapted: adapted, original: dark && original });
        }
    };
    render();

    // Link preview. Detected in here because this is where the links are;
    // DRAWN by the parent, because a status bar the message could paint over
    // is a status bar that can lie about where a link goes.
    document.addEventListener("mouseover", function (event) {
        var anchor = event.target && event.target.closest ? event.target.closest("a[href]") : null;
        if (anchor) { send({ plmail: "link", href: anchor.href }); }
    });
    document.addEventListener("mouseout", function (event) {
        var anchor = event.target && event.target.closest ? event.target.closest("a[href]") : null;
        if (anchor) { send({ plmail: "link", href: null }); }
    });

    // A mailto: link, handed to the parent to open in plMail's own composer.
    // Left alone, the sanitizer's target=_blank and this frame's
    // allow-popups sent it to whatever mail program the system has — away
    // from the app the reader is writing mail in. Only a plain click: a
    // modified one (new tab, new window, the context menu's choices) keeps
    // meaning what the browser says it means. Only the href crosses, and the
    // parent checks it is a mailto: before acting on it.
    document.addEventListener("click", function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) { return; }

        var anchor = event.target && event.target.closest ? event.target.closest("a[href]") : null;
        if (!anchor || !/^mailto:/i.test(anchor.href)) { return; }

        event.preventDefault();
        send({ plmail: "mailto", href: String(anchor.href).slice(0, 8192) });
    });

    // A press anywhere in the message, so that a menu open in the page around
    // it can close (#807). Nothing about the press crosses but the fact of it.
    // Capture phase: a mail's own markup cannot stop it on the way down,
    // because no script of the mail's can run.
    document.addEventListener("pointerdown", function () { send({ plmail: "pointerdown" }); }, true);

    // Keys, handed to the parent. This document is a frame of its own, so a
    // key pressed after clicking into a message goes nowhere near the page
    // around it — and the keyboard shortcuts stopped working the moment a mail
    // was clicked on. Only the facts of the key cross, never the event, and
    // never one typed into a field a mail brought with it. Whether it means
    // anything is the parent's to decide.
    document.addEventListener("keydown", function (event) {
        var target = event.target;
        if (target && target.closest && target.closest("input, textarea, select, [contenteditable]")) { return; }
        send({
            plmail: "key",
            key: String(event.key).slice(0, 16),
            shiftKey: event.shiftKey === true,
            ctrlKey: event.ctrlKey === true,
            metaKey: event.metaKey === true,
            altKey: event.altKey === true
        });
    });

    // "Show quoted text". The wrapper and its toggle are server-rendered by
    // QuoteCollapser (a [data-plmail-quote] hidden by default, its button the
    // immediately-preceding sibling). Flipping [hidden] here — inside the frame,
    // under this nonce — keeps the toggle within the one script that may run:
    // the button is inert markup an email could forge, but forging it only
    // reveals a quote, and the height is re-reported forcibly so the frame grows
    // to fit what was just shown.
    document.addEventListener("click", function (event) {
        var toggle = event.target && event.target.closest
            ? event.target.closest("[data-plmail-quote-toggle]") : null;
        if (!toggle) { return; }

        var quote = toggle.nextElementSibling;
        if (!quote || !quote.hasAttribute("data-plmail-quote")) {
            quote = document.querySelector("[data-plmail-quote]");
        }
        if (!quote) { return; }

        var nowHidden = !quote.hasAttribute("hidden");
        if (nowHidden) { quote.setAttribute("hidden", ""); } else { quote.removeAttribute("hidden"); }

        toggle.setAttribute("aria-expanded", nowHidden ? "false" : "true");
        var label = nowHidden
            ? toggle.getAttribute("data-label-show")
            : toggle.getAttribute("data-label-hide");
        if (label) { toggle.setAttribute("aria-label", label); toggle.setAttribute("title", label); }

        // Hiding is the one change measure() cannot see. scrollHeight is never
        // less than the viewport, and in here the viewport is the frame — which
        // is as tall as the quote it was just grown for. So the measurement
        // after a collapse was the height before it, and the message kept a
        // quote's worth of blank sheet under it (#37).
        //
        // The root element's own box is not held up by the viewport, so that is
        // what is reported instead. It can come out too small — content that
        // overflows its box is not in it — and that corrects itself: the parent
        // shrinks the frame, the resize handler measures again, and scrollHeight
        // now has a viewport small enough to say so.
        //
        // `shrinking` holds every other report until the parent has answered.
        // Without it the ResizeObserver, which fires for the very box that just
        // got smaller, measured the old way while the frame was still tall and
        // sent the old height straight after this one. The timer is for a frame
        // already at its floor, which the parent does not resize at all.
        if (nowHidden) {
            var collapsed = document.documentElement.offsetHeight;
            if (collapsed > 0 && collapsed < lastHeight) {
                lastHeight = collapsed;
                shrinking = true;
                send({ plmail: "height", height: collapsed });
                setTimeout(function () { if (shrinking) { shrinking = false; changed(); } }, 500);
                return;
            }
        }

        reportHeight(true);
    });

    window.addEventListener("message", function (event) {
        // The parent is the only window that can reach us.
        if (event.source !== parent || !event.data || typeof event.data !== "object") { return; }

        // A message from the parent is proof its listener is live NOW. This
        // frame's first height report is parsed and sent synchronously, before
        // the parent's Stimulus controller connects — on a full page load the
        // app's module script is deferred — so that first report lands with no
        // listener and is dropped, and the dedupe above then never re-sends the
        // unchanged height. The frame stays at its 80px minimum with the whole
        // message scrolling inside it. The parent asks for a measurement once
        // it is listening; answer it unconditionally.
        if (event.data.plmail === "measure") { reportHeight(true); }

        if (event.data.plmail === "show-images") {
            document.querySelectorAll("img[data-plmail-src]").forEach(function (img) {
                // The stored value is already a proxy URL on our own origin —
                // built server-side. There is no path from here back to the
                // sender's host, whatever this code does.
                img.src = img.getAttribute("data-plmail-src");
                img.removeAttribute("data-plmail-src");
                img.removeAttribute("data-plmail-blocked");
                // The shaped placeholder has done its job; the real image
                // brings its own ratio. Left behind, this attribute is inert —
                // every rule that reads it is scoped to data-plmail-blocked,
                // which has just gone — but a stale claim about a box is the
                // kind of thing that is true until somebody writes one rule.
                img.removeAttribute("data-plmail-box");
            });
            // A picture's sources, proxied server-side like the src above. Put
            // back as well, or the browser goes on drawing the <img> fallback
            // where the sender asked for a different picture at this width.
            document.querySelectorAll("[data-plmail-srcset]").forEach(function (element) {
                element.setAttribute("srcset", element.getAttribute("data-plmail-srcset"));
                element.removeAttribute("data-plmail-srcset");
                element.removeAttribute("data-plmail-blocked");
            });
            document.querySelectorAll("[data-plmail-style]").forEach(function (element) {
                element.setAttribute("style", element.getAttribute("data-plmail-style"));
                element.removeAttribute("data-plmail-style");
                element.removeAttribute("data-plmail-blocked");
            });
            // The restored styles are the sender's originals, units and all.
            dropViewportUnits();
            reportHeight();
        }

        if (event.data.plmail === "theme" && event.data.vars) {
            // Custom properties on this root, which the stylesheet above reads
            // in every treatment. Each value is reduced to the characters a
            // colour is written with before it goes anywhere near a style.
            var vars = event.data.vars;
            var colour = function (value) { return String(value || "").replace(/[^a-zA-Z0-9(),.%# ]/g, ""); };
            [["sheet", "--plmail-sheet"], ["ink", "--plmail-ink"], ["link", "--plmail-link"]].forEach(function (pair) {
                var value = colour(vars[pair[0]]);
                if (value) { root.style.setProperty(pair[1], value); } else { root.style.removeProperty(pair[1]); }
            });
            if (typeof event.data.dark === "boolean") { dark = event.data.dark; }
            render(true);
        }

        // "Show as sent" and back, from the button the parent draws above the
        // frame. The parent only ever asks; what is shown is decided here.
        if (event.data.plmail === "original") {
            original = event.data.on === true;
            render();
        }
    });

    reportHeight();
})();

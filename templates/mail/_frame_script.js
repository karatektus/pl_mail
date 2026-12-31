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

    // A picture in the size its sender declared (#1362). The stylesheet's `height: auto`
    // lets a wide one shrink in proportion, but takes the proportion from the
    // file: a 1x1 spacer declared 600x20 became a square of 600. Only a picture
    // that arrived is given a shape, because `height: auto` is also what makes
    // one that failed take no room. Its own `load` says so and nothing earlier:
    // just after "Show images" it still answers with its placeholder's size.
    var arrived = new WeakSet();
    var pixels = function (value) {
        var m = /^\s*(\d+(?:\.\d+)?)(?:px)?\s*$/i.exec(value || "");
        return m ? +m[1] : 0;
    };
    var keepDeclaredSize = function (img) {
        var height = pixels(img.getAttribute("height"));
        if (!height || !arrived.has(img) || img.style.height !== "") { return; }

        var width = pixels(img.style.width) || pixels(img.getAttribute("width"));
        if (width) {
            img.style.aspectRatio = width + " / " + height;
        } else if (!img.hasAttribute("width") && img.style.width === "") {
            img.style.width = height * img.naturalWidth / img.naturalHeight + "px";
        } else if (img.naturalHeight < height) {
            // As wide as its column: no proportion to keep. Smaller than the
            // height it is given, so a spacer and not a photograph.
            img.style.height = height + "px";
        }
    };
    var keepDeclaredSizes = function () { document.querySelectorAll("img[height]").forEach(keepDeclaredSize); };
    var loaded = function (img) {
        if (!img.naturalWidth || !img.naturalHeight || img.hasAttribute("data-plmail-blocked")) { return; }
        arrived.add(img);
        keepDeclaredSize(img);
    };
    // `load` does not bubble, but it can be caught on the way down.
    document.addEventListener("load", function (event) {
        if (event.target.nodeName === "IMG") { loaded(event.target); }
    }, true);
    document.querySelectorAll("img[height]").forEach(function (img) { if (img.complete) { loaded(img); } });

    var lastHeight = -1;
    var lastWidth = window.innerWidth;

    // Accessibility-first scaling and smooth in-frame pinch-to-zoom (#1325).
    // Responsive emails whose max-width rules fit the frame stay at scale 1.
    // Fixed-width emails that only overflow slightly (>= AUTO_FIT_FLOOR) shrink
    // gently to fit without hurting readability. Wider fixed-width emails that
    // would shrink text below AUTO_FIT_FLOOR stay at 100% readable size with
    // horizontal scrolling by default, while reporting overflow to the parent
    // so the reader can toggle Fit to width / Actual size or pinch-zoom freely.
    var AUTO_FIT_FLOOR = 0.85;
    var MIN_ZOOM = 0.35;
    var MAX_ZOOM = 2.5;
    var zoomMode = "auto";
    var customScale = 1;
    var currentScale = 1;
    var lastZoomReport = "";

    var applyScale = function (forceReport) {
        var docEl = document.documentElement;
        var body = document.body;
        if (!body) { return; }

        if (Math.abs(currentScale - 1) >= 0.001) {
            body.style.removeProperty("transform");
            body.style.removeProperty("transform-origin");
            body.style.removeProperty("width");
            docEl.style.removeProperty("overflow-x");
            docEl.style.removeProperty("overflow-y");
            currentScale = 1;
        }

        var available = docEl.clientWidth;
        if (available <= 0) { return; }

        var natural = Math.ceil(body.scrollWidth);
        var overflows = natural > available + 1;
        var fitScale = overflows ? Math.max(MIN_ZOOM, available / natural) : 1;

        var target = 1;
        if (zoomMode === "fit") {
            target = fitScale;
        } else if (zoomMode === "custom") {
            target = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, customScale));
            if (Math.abs(target - 1) < 0.04) { target = 1; }
        } else if (overflows && available / natural >= AUTO_FIT_FLOOR) {
            target = available / natural;
        }

        currentScale = target;

        if (Math.abs(currentScale - 1) >= 0.001) {
            var layoutW = currentScale < 1 ? natural : Math.max(natural, available);
            body.style.width = layoutW + "px";
            body.style.transformOrigin = "top left";
            body.style.transform = "scale(" + currentScale.toFixed(4) + ")";
            docEl.style.overflowY = "hidden";
            docEl.style.overflowX = layoutW * currentScale > available + 1 ? "auto" : "hidden";
        }

        var report = currentScale.toFixed(3) + ":" + fitScale.toFixed(3) + ":" + (overflows ? "1" : "0") + ":" + zoomMode;
        if (forceReport === true || report !== lastZoomReport) {
            lastZoomReport = report;
            send({
                plmail: "zoom",
                scale: currentScale,
                fitScale: fitScale,
                overflows: overflows,
                mode: zoomMode,
            });
        }
    };

    // What the content needs, never what the frame has. The root's scrollHeight
    // is not that: it is at least the viewport, and in here the viewport is the
    // frame, so a mail measured tall once (an image that failed, a narrow pane
    // since widened, a quote folded away) kept the blank sheet below it (#37).
    // The root's own box shrinks with its content, and the body's scrollHeight
    // adds what overflows that box. Rounded up: rounded down, a fraction of a
    // pixel is left over and the frame grows a scrollbar for it.
    var measure = function () {
        var rootRect = document.documentElement.getBoundingClientRect();
        var bodyRect = document.body.getBoundingClientRect();
        if (Math.abs(currentScale - 1) >= 0.001) {
            var scaled = Math.max(bodyRect.bottom - rootRect.top, (bodyRect.top - rootRect.top) + document.body.scrollHeight * currentScale);
            var hScroll = window.innerHeight - document.documentElement.clientHeight;
            return Math.ceil(scaled + (hScroll > 0 ? hScroll : 0));
        }
        return Math.ceil(Math.max(rootRect.height, bodyRect.top - rootRect.top + document.body.scrollHeight));
    };
    var reportHeight = function (force) {
        applyScale(force);
        var height = measure();
        if (force === true || height !== lastHeight) { lastHeight = height; send({ plmail: "height", height: height }); }
    };
    var changed = function () { reportHeight(false); };

    // Two-finger pinch-to-zoom on the email body. Measures natural width once
    // on touchstart and only updates the GPU transform + horizontal scroll
    // offset per frame so pinching stays smooth and anchored between the
    // reader's fingers, then finalizes iframe height once fingers lift.
    var pinchStartDist = 0;
    var pinchStartScale = 1;
    var pinchLayoutW = 0;
    var pinchAvailableW = 0;
    var pinchContentX = 0;
    var pinchRaf = 0;
    var pinchPendingScale = 1;
    var pinchMidX = 0;
    var touchDistance = function (touches) {
        var dx = touches[1].clientX - touches[0].clientX;
        var dy = touches[1].clientY - touches[0].clientY;
        return Math.sqrt(dx * dx + dy * dy);
    };
    document.addEventListener("touchstart", function (event) {
        if (!event.touches || event.touches.length !== 2 || !document.body) { return; }
        var docEl = document.documentElement;
        var body = document.body;
        pinchStartDist = touchDistance(event.touches);
        if (pinchStartDist <= 10) { pinchStartDist = 0; return; }
        pinchStartScale = currentScale;
        pinchAvailableW = docEl.clientWidth;
        pinchLayoutW = Math.max(pinchAvailableW, Math.ceil(body.offsetWidth), Math.ceil(body.scrollWidth));
        pinchMidX = (event.touches[0].clientX + event.touches[1].clientX) / 2;
        pinchContentX = (docEl.scrollLeft + pinchMidX) / (currentScale || 1);
        body.style.width = pinchLayoutW + "px";
        body.style.transformOrigin = "top left";
        docEl.style.overflowY = "hidden";
    }, { passive: true });
    document.addEventListener("touchmove", function (event) {
        if (!event.touches || event.touches.length !== 2 || pinchStartDist <= 10) { return; }
        event.preventDefault();
        var dist = touchDistance(event.touches);
        pinchMidX = (event.touches[0].clientX + event.touches[1].clientX) / 2;
        pinchPendingScale = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, pinchStartScale * (dist / pinchStartDist)));
        if (!pinchRaf) {
            pinchRaf = window.requestAnimationFrame(function () {
                pinchRaf = 0;
                var docEl = document.documentElement;
                var body = document.body;
                if (!body) { return; }
                zoomMode = "custom";
                customScale = pinchPendingScale;
                currentScale = pinchPendingScale;
                body.style.transform = "scale(" + currentScale.toFixed(4) + ")";
                docEl.style.overflowX = pinchLayoutW * currentScale > pinchAvailableW + 1 ? "auto" : "hidden";
                docEl.scrollLeft = Math.max(0, pinchContentX * currentScale - pinchMidX);
            });
        }
    }, { passive: false });
    var endPinch = function (event) {
        if (pinchStartDist > 0 && (!event.touches || event.touches.length < 2)) {
            pinchStartDist = 0;
            if (pinchRaf) { window.cancelAnimationFrame(pinchRaf); pinchRaf = 0; }
            if (Math.abs(customScale - 1) < 0.04) { customScale = 1; }
            reportHeight(true);
        }
    };
    document.addEventListener("touchend", endPinch, { passive: true });
    document.addEventListener("touchcancel", endPinch, { passive: true });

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
    //
    // Nor is once enough. Two images of a height, or two 1px ones, arriving
    // either side of a resize are a match by coincidence, and taking it as read
    // left the frame short and the mail with a scrollbar of its own. A loop
    // matches every time, so it is stopped at the third in a row.
    var lastFrameHeight = window.innerHeight;
    var followed = 0;
    var resized = function () {
        var grewBy = window.innerHeight - lastFrameHeight;
        lastFrameHeight = window.innerHeight;

        if (window.innerWidth !== lastWidth) { lastWidth = window.innerWidth; changed(); return; }

        var height = measure();
        var follows = grewBy !== 0 && height !== lastHeight && Math.abs((height - lastHeight) - grewBy) <= 1;
        followed = follows ? followed + 1 : 0;
        if (followed > 2) { lastHeight = height; return; }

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
    // Shown as sent from the start for a sender on the reader's list.
    var original = root.hasAttribute("data-plmail-as-sent");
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

    // ── Colour remap ────────────────────────────────────────────────────
    // A mail with a palette of its own, redrawn colour by colour against the
    // theme's sheet. Nothing is filtered, so a picture is exactly as sent;
    // `invert` + `hue-rotate` clips every saturated colour twice on its way
    // there and back, and knows nothing of the theme.
    //
    // Worked out in OKLab, where equal steps look equal: in HSL a yellow and
    // a blue of one lightness are nowhere near each other.
    var remapped = null;

    var parse = function (value) {
        var m = /^rgba?\(([\d.]+), ([\d.]+), ([\d.]+)(?:, ([\d.]+))?\)$/.exec(value);
        return m ? { r: m[1] / 255, g: m[2] / 255, b: m[3] / 255, alpha: m[4] === undefined ? 1 : +m[4] } : null;
    };
    var linear = function (c) { return c <= 0.04045 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4); };
    var gamma = function (c) { return c <= 0.0031308 ? 12.92 * c : 1.055 * Math.pow(c, 1 / 2.4) - 0.055; };
    var clamp = function (value) { return Math.min(1, Math.max(0, value)); };
    var mix = function (from, to, t) { return from + (to - from) * t; };
    var toLab = function (c) {
        var r = linear(c.r), g = linear(c.g), b = linear(c.b);
        var l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
        var m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
        var s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
        return {
            l: 0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s,
            a: 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s,
            b: 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s
        };
    };
    var toRgb = function (lab) {
        var l = Math.pow(lab.l + 0.3963377774 * lab.a + 0.2158037573 * lab.b, 3);
        var m = Math.pow(lab.l - 0.1055613458 * lab.a - 0.0638541728 * lab.b, 3);
        var s = Math.pow(lab.l - 0.0894841775 * lab.a - 1.291485548 * lab.b, 3);
        return {
            r: clamp(gamma(clamp(4.0767416621 * l - 3.3077115913 * m + 0.2309699292 * s))),
            g: clamp(gamma(clamp(-1.2684380046 * l + 2.6097574011 * m - 0.3413193965 * s))),
            b: clamp(gamma(clamp(-0.0041960863 * l - 0.7034186147 * m + 1.707614701 * s))),
            alpha: 1
        };
    };
    var css = function (c) {
        return "rgba(" + [c.r, c.g, c.b].map(function (v) { return Math.round(v * 255); }).join(", ") + ", " + c.alpha + ")";
    };
    var over = function (top, under) {
        return {
            r: mix(under.r, top.r, top.alpha), g: mix(under.g, top.g, top.alpha), b: mix(under.b, top.b, top.alpha), alpha: 1
        };
    };
    var chroma = function (lab) { return Math.sqrt(lab.a * lab.a + lab.b * lab.b); };
    var WHITE = { r: 1, g: 1, b: 1, alpha: 1 };

    // 0 for a grey or a tint, 1 for a colour somebody chose: a button, a brand.
    // A tint may be stronger than that in a box than in a line of text.
    var vivid = function (lab, tint) { return clamp((chroma(lab) - tint) / 0.05); };
    var luminance = function (c) { return 0.2126 * linear(c.r) + 0.7152 * linear(c.g) + 0.0722 * linear(c.b); };
    var contrast = function (one, other) {
        var a = luminance(one), b = luminance(other);
        return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    };

    // Whether white reads better on it than black does: where the two contrasts
    // cross on the WCAG scale.
    var isDark = function (colour) { return luminance(colour) < 0.179; };

    // White lands on the sheet, a tint on the sheet tinted the same way, and
    // the steps in between keep their order. A dark or a vivid one stays, and
    // so does one that would stop half way: no ink reads well on a middle tone
    // the sender did not choose.
    var mapBackground = function (colour, sheet) {
        var lab = toLab(colour);
        if (lab.l < 0.5) { return colour; }
        var base = toLab(sheet);
        var white = clamp((lab.l - 0.5) / 0.5);
        var keep = vivid(lab, 0.1);
        var mapped = toRgb({
            l: mix(mix(0.5, base.l, white), lab.l, keep),
            a: lab.a + base.a * white * (1 - keep),
            b: lab.b + base.b * white * (1 - keep)
        });
        return isDark(mapped) ? mapped : colour;
    };

    // What white becomes on a page that is not white itself. A card on a pale
    // grey page stands off it by very little, and stands off the sheet by as
    // much: the page is the sheet, and the card is lifted from it.
    var liftFrom = function (sheet, page) {
        var wanted = Math.min(1.3, contrast(WHITE, page));
        var lab = toLab(sheet);
        var lifted = sheet;
        while (contrast(lifted, sheet) < wanted) {
            lab.l += 0.002;
            lifted = toRgb(lab);
        }
        return lifted;
    };

    // Ink and hairlines. On paper that turned dark, a grey swaps ends and a
    // vivid colour keeps its lightness; anywhere else it stays as it was. So
    // does ink lighter than its paper, white on a mid grey: it already reads
    // the way round the dark sheet needs.
    var mapInk = function (colour, was, now, ink, reading) {
        var paper = toLab(was);
        if (isDark(was) || !isDark(now)) { return colour; }
        var lab = toLab(colour);
        if (lab.l > paper.l && contrast(colour, was) >= 2) { return colour; }
        var light = toLab(ink);
        var base = toLab(now);
        var depth = clamp(lab.l / paper.l);
        // Near-black is what most mail is written in and has to come out as
        // the ink, not a grey on the way to it. A hairline stays faint.
        if (reading) { depth = depth * depth; }
        var keep = vivid(lab, 0.06);
        return toRgb({
            // The hue goes from the ink's to the paper's the same way, or text
            // hidden in its background shows faintly on a coloured sheet.
            l: mix(mix(light.l, base.l, depth), lab.l, keep),
            a: lab.a + mix(light.a, base.a - paper.a, depth) * (1 - keep),
            b: lab.b + mix(light.b, base.b - paper.b, depth) * (1 - keep)
        });
    };

    // Lightened only as far as reading needs. Text the sender hid in its own
    // background (a preheader, mostly) was never legible and stays hidden.
    var legible = function (colour, now, before) {
        if (before < 2 || !isDark(now)) { return colour; }
        var lab = toLab(colour);
        while (contrast(colour, now) < 4.5 && lab.l < 1) {
            lab.l = Math.min(1, lab.l + 0.02);
            colour = toRgb(lab);
        }
        return colour;
    };

    var COLOUR = /rgba?\([^)]*\)/g;
    var SIDES = ["top", "right", "bottom", "left"];
    // How much there is to read in an element. A preheader is padded with
    // hundreds of characters nobody sees, which can outnumber the mail itself.
    var UNSEEN = /[\s\u00ad\u034f\u061c\u180e\u200b-\u200f\u2060-\u2064\ufeff]+/g;
    // Nor is a stylesheet read: a mail built for the phone first gets one in
    // front of it (WideScreenLayout), often longer than the mail.
    var lengthOf = function (element) {
        return Array.prototype.reduce.call(element.querySelectorAll("style"), function (sum, sheet) {
            return sum - sheet.textContent.replace(UNSEEN, "").length;
        }, element.textContent.replace(UNSEEN, "").length);
    };

    // What each element becomes, read off the mail as sent: nothing is written
    // until everything is read, or a child would be read in its parent's new
    // colours. `was` and `now` are the paper under an element, before and after.
    // `page` is the sender's page colour, `white` what white becomes on it, and
    // `outer` whether the page is all that has been painted so far. `mail` is
    // what holds for every element: the sheet, its ink, how much text there is,
    // and the list being filled.
    var plan = function (element, was, now, page, white, outer, picture, mail) {
        if (/^(?:SCRIPT|STYLE|BR|VIDEO|CANVAS|svg)$/.test(element.nodeName)) { return; }
        if (element.hasAttribute("data-plmail-quote-toggle")) { return; }

        var style = getComputedStyle(element);
        var set = [];
        var paper = parse(style.backgroundColor);
        var image = style.backgroundImage;

        if (element.nodeName === "IMG") {
            // The ink is its alt text, read while the picture is missing. What
            // is painted behind a see-through logo stays: it was chosen for it.
        } else if (element.hasAttribute("data-plmail-page")) {
            // The stylesheet clears this one: the sheet is the page.
            if (paper && paper.alpha > 0) {
                was = page = over(paper, was);
                white = liftFrom(mail.sheet, page);
            }
        } else if (paper && paper.alpha > 0) {
            was = over(paper, was);
            // A pale grey wrapper round most of the mail is the sender's page,
            // and the page is the sheet. One lighter than the page is a card on
            // it, and round a few words the same grey is a box: both show.
            var lab = toLab(was);
            if (outer && lab.l > 0.85 && chroma(lab) < 0.02 && luminance(was) <= luminance(page)
                && lengthOf(element) * 2 >= mail.length) {
                page = was;
                white = liftFrom(mail.sheet, page);
            } else {
                outer = false;
            }
            now = css(was) === css(page) ? mail.sheet : mapBackground(was, white);
            picture = false;
            set.push(["background-color", css(now)]);
        }

        if (element.nodeName === "IMG") {
            image = "none";
        }
        if (image.indexOf("url(") !== -1) {
            // What the picture looks like cannot be known from here, so the
            // ink the sender chose for it is the best guess there is.
            picture = true;
        } else if (image.indexOf("gradient(") !== -1) {
            var stops = (image.match(COLOUR) || []).map(parse).filter(Boolean);
            if (stops.length) {
                var under = was;
                var average = { r: 0, g: 0, b: 0, alpha: 1 };
                stops.forEach(function (stop) {
                    var solid = over(stop, under);
                    average.r += solid.r / stops.length;
                    average.g += solid.g / stops.length;
                    average.b += solid.b / stops.length;
                });
                was = average;
                now = mapBackground(average, white);
                picture = false;
                set.push(["background-image", image.replace(COLOUR, function (stop) {
                    var parsed = parse(stop);
                    if (!parsed) { return stop; }
                    var mapped = mapBackground(parsed, white);
                    return css({ r: mapped.r, g: mapped.g, b: mapped.b, alpha: parsed.alpha });
                })]);
            }
        }

        var adapt = function (colour, reading) {
            if (picture) { return colour; }
            var solid = over(colour, was);
            var mapped = mapInk(solid, was, now, mail.ink, reading);
            return reading ? legible(mapped, now, contrast(solid, was)) : mapped;
        };

        var text = parse(style.color);
        if (text) { set.push(["color", css(text.alpha > 0 ? adapt(text, true) : text)]); }

        SIDES.forEach(function (side) {
            var line = parse(style.getPropertyValue("border-" + side + "-color"));
            if (!line || line.alpha === 0 || style.getPropertyValue("border-" + side + "-style") === "none") { return; }
            // Padding made of border, as buttons are built for Outlook, is the
            // button's own colour and has to stay it.
            var same = paper && css(line) === css(paper);
            set.push(["border-" + side + "-color", css(same ? now : adapt(line, false))]);
        });

        mail.out.push([element, set]);
        Array.prototype.forEach.call(element.children, function (child) {
            plan(child, was, now, page, white, outer, picture, mail);
        });
    };

    var unremap = function () {
        if (!remapped) { return; }
        remapped.styles.forEach(function (entry) {
            if (entry[1] === null) { entry[0].removeAttribute("style"); } else { entry[0].setAttribute("style", entry[1]); }
        });
        remapped = null;
    };

    // Whether it could be done. The theme's colours are read from the sheet as
    // it is drawn, so whatever the parent posted has been resolved to rgb.
    var remap = function () {
        // A mail that fades its colours would be read half way between two of
        // them, and has no :hover left to fade for: the sanitizer drops those.
        document.querySelectorAll("[style*='transition' i]").forEach(function (element) {
            element.style.removeProperty("transition");
        });

        root.setAttribute("data-plmail-render", "remapped");
        var sheet = parse(getComputedStyle(root).backgroundColor);
        var ink = parse(getComputedStyle(document.body).color);
        if (!sheet || !ink) { return false; }

        var key = css(sheet) + css(ink);
        if (remapped && remapped.key === key) { return true; }
        unremap();

        var out = [];
        root.setAttribute("data-plmail-render", "original");
        // This script is in the body too, and is longer than most mail.
        var length = Array.prototype.reduce.call(document.body.children, function (sum, child) {
            return /^(?:SCRIPT|STYLE)$/.test(child.nodeName) ? sum : sum + lengthOf(child);
        }, 0);
        Array.prototype.forEach.call(document.body.children, function (child) {
            plan(child, WHITE, sheet, WHITE, sheet, true, false, { sheet: sheet, ink: ink, length: length, out: out });
        });
        root.setAttribute("data-plmail-render", "remapped");

        remapped = { key: key, styles: out.map(function (entry) { return [entry[0], entry[0].getAttribute("style")]; }) };
        out.forEach(function (entry) {
            entry[1].forEach(function (pair) { entry[0].style.setProperty(pair[0], pair[1], "important"); });
        });
        return true;
    };

    // `force` re-sends an unchanged answer. The first one is sent while the
    // parent may not be listening yet (see "measure" below), so the parent's
    // theme message, proof it is, is answered whether or not anything changed.
    var render = function (force) {
        var treatment = "original";
        if (dark && !original) { treatment = hasColours() ? "inverted" : "restyled"; }

        if (dark) { root.setAttribute("data-plmail-dark", "on"); } else { root.removeAttribute("data-plmail-dark"); }
        // Inversion is what is left when the colours cannot be worked out.
        if (treatment === "inverted" && remap()) { treatment = "remapped"; } else { unremap(); }
        root.setAttribute("data-plmail-render", treatment);

        // Told to the parent, which offers "Show as sent" wherever the mail
        // was changed and "Show dark" while it is shown as sent.
        var adapted = treatment !== "original";
        var report = (adapted ? "a" : "") + (dark && original ? "o" : "");
        if (force === true || report !== lastReport) {
            lastReport = report;
            send({ plmail: "render", adapted: adapted, original: dark && original });
        }
        // Putting the sender's styles back takes the sizes with them.
        keepDeclaredSizes();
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
            // The sender's styles go back on the mail as sent, then are read again.
            unremap();
            document.querySelectorAll("[data-plmail-style]").forEach(function (element) {
                element.setAttribute("style", element.getAttribute("data-plmail-style"));
                element.removeAttribute("data-plmail-style");
                element.removeAttribute("data-plmail-blocked");
            });
            // The restored styles are the sender's originals, units and all.
            dropViewportUnits();
            render();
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

        // Fit-to-width / Actual size toggle from the parent view-choices bar (#1325).
        if (event.data.plmail === "zoom") {
            var action = event.data.action;
            if (action === "fit") {
                if (Math.abs(currentScale - 1) >= 0.04 || zoomMode === "fit") {
                    zoomMode = "custom";
                    customScale = 1;
                } else {
                    zoomMode = "fit";
                }
                reportHeight(true);
            } else if (action === "reset") {
                zoomMode = "custom";
                customScale = 1;
                reportHeight(true);
            }
        }
    });

    reportHeight();
})();

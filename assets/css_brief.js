/**
 * What an AI needs to write CSS for this plMail (#1304): the rules, the theme
 * variables with their values, the markup, and the CSS there is now.
 *
 * It is meant to be pasted into somebody else's service, so it is built from
 * an allow list. The markup is read from the reader's own inbox, because that
 * is the only description of it that cannot go out of date, and nothing of
 * theirs comes along: every piece of text becomes "…", and of the attributes
 * only class, role, a few known ids and the NAMES of data attributes are
 * kept. A data attribute's value is kept for the ones that hold a setting.
 */

const DROPPED = "script, style, template, noscript, iframe, link, meta, turbo-stream-source, input[type=hidden]";
const VALUES = /^data-(row-labels|theme|motion)$/;
const IDS = new Set(["sidebar", "workspace-sidebar", "account-list", "shared-account-list", "label-list", "main-pane"]);

/** How many alike siblings are written out before "more like it". */
const ALIKE = 2;

function openTag(element) {
    const parts = [element.localName];

    if (IDS.has(element.id)) {
        parts.push(`id="${element.id}"`);
    }

    for (const { name, value } of element.attributes) {
        if (name === "class" || name === "role") {
            const text = value.trim().replace(/\s+/g, " ");

            if (text !== "") {
                parts.push(`${name}="${text}"`);
            }
        } else if (name.startsWith("data-") && !/^data-(controller|action|turbo|.*--)/.test(name)) {
            parts.push(VALUES.test(name) ? `${name}="${value}"` : name);
        }
    }

    return `<${parts.join(" ")}>`;
}

/** The markup under an element, one tag a line, without anything it says. */
export function outline(element, depth = 0) {
    if (element.matches(DROPPED)) {
        return "";
    }

    const tag = "  ".repeat(depth) + openTag(element);

    if (element.localName === "svg") {
        return `${tag}\n`;
    }

    const hasText = [...element.childNodes].some((node) => node.nodeType === 3 && node.data.trim() !== "");
    const seen = new Map();
    let inside = "";

    for (const child of element.children) {
        const kind = openTag(child);
        const count = (seen.get(kind) ?? 0) + 1;

        seen.set(kind, count);

        if (count <= ALIKE) {
            inside += outline(child, depth + 1);
        } else if (count === ALIKE + 1) {
            inside += `${"  ".repeat(depth + 1)}<!-- more like it -->\n`;
        }
    }

    return `${tag}${hasText ? "…" : ""}\n${inside}`;
}

/** plMail's theme variables and what each is worth right now. */
export function themeVariables(doc = document) {
    const names = new Set();

    const walk = (rules) => {
        for (const rule of rules) {
            if (rule.style && /(^|[\s,]):root|(^|,)\s*html/.test(rule.selectorText ?? "")) {
                for (const name of rule.style) {
                    if (/^--(rgb|app|pane|popover|radius|main|scrim|ink|row|action|list|sidebar|density|font-app|app-font)/.test(name)) {
                        names.add(name);
                    }
                }
            }

            if (rule.cssRules) {
                walk(rule.cssRules);
            }
        }
    };

    for (const sheet of doc.styleSheets) {
        try {
            walk(sheet.cssRules);
        } catch {
            // Another origin's, an extension's as a rule. Not plMail's.
        }
    }

    for (const name of doc.documentElement.style) {
        if (name.startsWith("--")) {
            names.add(name);
        }
    }

    const computed = getComputedStyle(doc.documentElement);

    return [...names].sort()
        // A background's address names an uploaded file.
        .map((name) => `${name}: ${computed.getPropertyValue(name).trim().replace(/url\([^)]*\)/g, "url(…)")};`)
        .join("\n");
}

const RULES = `You are writing CSS for plMail, a webmail app. The person pastes your answer into
Settings → Custom CSS, where it applies to them alone.

How to answer
- Return the COMPLETE stylesheet in one code block: the current CSS below with your
  changes made in it. It replaces what is there.
- Give each rule a short comment saying what it is for, so it can be mended later.
- If one of the settings listed below already does what is asked, say so instead of
  writing CSS for it.
- If the request is unclear, ask first.

How plMail's CSS works
- plMail uses Tailwind, in cascade layers. This CSS is loaded last and outside any
  layer, so it beats the utility classes without !important. Some of plMail's own
  rules are outside the layers too; there, use a selector at least as specific.
- The variables on <html> are set in its style attribute. To change one everywhere,
  write html { --name: value !important; }. To change one for a part of the page,
  set it on that part, without !important.
- The --rgb-* variables hold three numbers: rgb(var(--rgb-ink) / 0.8).
- <html> has the class "dark" while a dark theme shows, "layout-flat" or another
  layout-* class, and data-theme with the theme's name.
- Prefer variables, ids and data-* attributes as selectors. Utility classes such as
  "text-ink-muted" work, but change more often between versions.
- Plain CSS only: no Tailwind syntax (@apply, @variant), no Sass, no JavaScript.
- Nothing can be loaded: @import and url() are refused, except url(data:...), in
  comments too. The
  person's own background picture is var(--app-bg).
- Icons are <i class="sym sym-NAME">, drawn by a font.
- The list changes from one line to two by the width of its container, not of the
  window; phones are below 48rem.
- Keep text readable on its background (at least 4.5:1), keep the focus outline, and
  do not hide the way to Settings.
- The text of a received mail is in a frame of its own that this CSS cannot reach.
- Below is the inbox. For another page, or an open conversation, ask the person for the
  markup of the element in question, with private text taken out.`;

/**
 * @param {Object} facts
 * @param {string} facts.version  plMail's version
 * @param {Object} facts.look     the settings in force
 * @param {string} facts.css      the CSS in the field, saved or not
 * @param {Document} facts.inbox  the inbox page
 * @param {Document} facts.rows   the page with the sample rows
 */
export function cssBrief({ version, look, css, inbox, rows }) {
    // The rows come from the samples instead: they show every state a row has,
    // whatever happens to be in the inbox.
    for (const row of inbox.querySelectorAll("[data-swipe-content]")) {
        (row.closest("li") ?? row).remove();
    }

    // On a phone the sidebar is a drawer, a second copy of the same markup.
    for (const drawer of inbox.querySelectorAll('[id$="-drawer"]')) {
        drawer.replaceChildren();
    }

    const samples = rows.querySelector('[data-testid="list-preview"] ul');

    return [
        RULES,
        `plMail version: ${version}`,
        `Settings in force (Settings → Appearance and → Message list):\n${JSON.stringify(look, null, 1)}`,
        `Classes on <html>: ${document.documentElement.className}`,
        `Theme variables, with their values now:\n${themeVariables()}`,
        `The inbox page, without the rows. Text is replaced by "…":\n${outline(inbox.body)}`,
        `Rows of the message list (made-up mails: unread with a label, starred, read, unread with two labels):\n${samples ? outline(samples) : ""}`,
        `The current CSS:\n\`\`\`css\n${css.trim() || "/* none yet */"}\n\`\`\``,
        "What I would like changed:\n",
    ].join("\n\n---\n\n");
}

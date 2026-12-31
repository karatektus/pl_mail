/**
 * What an AI needs to write CSS for this plMail (#1304): the rules, where to
 * read the markup, and this person's theme, settings and CSS.
 *
 * It is meant to be pasted into somebody else's service. So nothing is read
 * from a page of theirs: the markup is public, and the AI is sent there.
 */

const REPOSITORY = "https://github.com/karatektus/pl_mail";

/** plMail's theme variables and what each is worth right now. */
function themeVariables(doc = document) {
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

const rules = (code) => `You are writing CSS for plMail, a webmail app. The person pastes your answer into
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
- Nothing can be loaded: @import and url() are refused, in comments too. Only
  url(data:...) works, and the whole stylesheet may be 64 KB. The person's own
  background picture is var(--app-bg).
- Icons are <i class="sym sym-NAME">, drawn by a font.
- The list changes from one line to two by the width of its container, not of the
  window; phones are below 48rem.
- Keep text readable on its background (at least 4.5:1), keep the focus outline, and
  do not hide the way to Settings.
- The text of a received mail is in a frame of its own that this CSS cannot reach.
- On a phone the sidebar is a drawer, a second copy of the same markup:
  #sidebar on a wide window, #sidebar-drawer-inner on a phone.

Where to read the markup
- It is public. Read what a request is about before you write a selector for it:
  ${code}
- templates/_layout/ and templates/_partials/: the sidebar is _sidebar.html.twig, the
  top bar _topbar.html.twig, a row of the message list _thread_row.html.twig.
- assets/styles/app.css: plMail's CSS. Look there first, there may be a variable for it.
- If you cannot open these links, say so. Do not guess class names.`;

/**
 * @param {Object} facts
 * @param {string} facts.version  plMail's version, as shown to people
 * @param {string} facts.ref      the commit or tag that version was built from
 * @param {Object} facts.look     the settings in force
 * @param {string} facts.css      the CSS in the field, saved or not
 */
export function cssBrief({ version, ref, look, css }) {
    return [
        rules(`${REPOSITORY}/tree/${ref}`),
        `plMail version: ${version}`,
        `Settings in force (Settings → Appearance and → Message list):\n${JSON.stringify(look, null, 1)}`,
        `Classes on <html>: ${document.documentElement.className}`,
        `Theme variables, with their values now:\n${themeVariables()}`,
        `The current CSS:\n\`\`\`css\n${css.trim() || "/* none yet */"}\n\`\`\``,
        "What I would like changed:\n",
    ].join("\n\n---\n\n");
}

/**
 * Two kinds of quote share the <blockquote>: the message being answered, and
 * one the writer made with the Quote button. The writer's own carries
 * data-pl-quote and is their text like any other line, so nothing that folds,
 * skips or strips the answered message may take it.
 */
export const OWN_QUOTE = 'blockquote[data-pl-quote]';

/** What Chromium and Safari write for Indent: this margin on a blockquote. */
export const INDENT = 'blockquote[style*="0 0 0 40px"]';

/** A blockquote that is the answered message, as drafts from before data-quoted have it. */
export const HISTORY_QUOTE = `blockquote:not([data-pl-quote], [data-pl-quote] *, ${INDENT}, ${INDENT} *)`;

/** What the bar looks like to the recipient, whose client has none of our CSS. */
export const OWN_QUOTE_STYLE = 'border-left:3px solid #ccc;margin:0.5em 0;padding-left:0.75em';

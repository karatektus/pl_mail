/** What Chromium and Safari write for Indent: this margin on a blockquote. */
export const INDENT = 'blockquote[style*="0 0 0 40px"]';

/**
 * A blockquote that is the answered message, as drafts from before data-quoted
 * have it. Indented text is the writer's own, so nothing that folds, skips or
 * strips the answered message may take it.
 */
export const HISTORY_QUOTE = `blockquote:not(${INDENT}, ${INDENT} *)`;

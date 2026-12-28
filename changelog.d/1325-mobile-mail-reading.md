**Opened HTML emails now adapt to phone screens instead of staying in desktop layout.** Desktop-first
templates that switch to a single-column layout inside `@media (max-width: ...)` queries now keep
those layout rules in `data-plmail-narrow`, applied as media queries when the message is rendered.
Wide fixed-width emails that still overflow a narrow frame scale down to fit the viewport width
(floored at 45% so extreme tables remain readable and scroll sideways), and unscale again on wide
screens. Stored messages with `max-width` media queries can be re-sanitized via
`app:backfill safe-html-narrow-screen-media` (or Admin -> Backfills). No schema change.
[#1325](https://github.com/karatektus/pl_mail/issues/1325), by @theoabw.

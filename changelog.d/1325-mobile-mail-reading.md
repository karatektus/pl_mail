**Opened HTML emails adapt to phones with readability first.** Desktop-first
`@media (max-width: ...)` layout rules now survive sanitization so responsive
emails stack on narrow screens, while wide fixed-width messages stay at a
readable text size by default with a `Fit to width` / `Actual size` toggle and
in-frame pinch-to-zoom (#1325).

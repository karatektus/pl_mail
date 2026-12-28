**Opened HTML emails adapt to phones with readability first.** Desktop-first
`@media (max-width: ...)` layout rules now survive sanitization so responsive
emails stack on narrow screens, while wide fixed-width messages stay at a
readable text size by default with fit-to-width, zoom controls, and in-frame
pinch-to-zoom (#1325).

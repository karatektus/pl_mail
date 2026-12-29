**Hovering the sidebar no longer flickers its background when a row is clipped by a single pixel.**
On the early frames of the hover-peek transition, the truncation check measured the aside before it
had widened past the closed-width tolerance, saw the 1px overflow disappear, dropped
`data-sidebar-truncated`, and snapped the sidebar back to its closed width and background in a loop.
Truncation re-measurement now waits out the active width transition, checks open state at sub-pixel
precision, and reads the border-box width so a max-width sidebar no longer arms the peek hover
surface without widening. No schema change.
[#1324](https://github.com/karatektus/pl_mail/issues/1324), by @theoabw.

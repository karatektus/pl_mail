<?php

declare(strict_types=1);

namespace App\Domain\Enum\Layout;

/**
 * What a pane of a workspace is on one device right now (DeviceLayout).
 *
 * Open is the pane as the layout draws it. Minimised keeps its place but
 * folds it to a bar — a strip across a column of panes, a rail down a row of
 * them — with its name and, where the pane has one, a line of what it holds
 * (Happening soon's "3 coming up · next: …"). Hidden takes no room at all:
 * the panes beside it fill its share until it is asked for again. A pane
 * shown on demand (LayoutPane::$demand) is hidden until then.
 *
 * Stored by its one-letter value in the device's cookie, which has 3.5 KiB
 * for every workspace's sizes.
 */
enum PaneState: string
{
    case Open      = 'o';
    case Minimised = 'm';
    case Hidden    = 'h';

    /** The attribute value the page carries, data-pane-state. */
    public function attribute(): string
    {
        return match ($this) {
            self::Open      => 'open',
            self::Minimised => 'min',
            self::Hidden    => 'hidden',
        };
    }
}

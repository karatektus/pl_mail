<?php

declare(strict_types=1);

namespace App\Tests\Domain\DTO\Layout;

use App\Domain\DTO\Layout\LayoutNode;
use App\Domain\DTO\Layout\LayoutPane;
use App\Domain\Enum\Layout\PaneKind;
use PHPUnit\Framework\TestCase;

/**
 * A pane without its header row (#1176): the layout manager's "No header".
 *
 * Happening soon does without one unless the layout asks for it back, and the
 * asking is the one thing stored — so every workspace saved before the switch
 * existed gets the new default, and one that ticked it off keeps its header
 * through a save. Every other kind's header is its toolbar and cannot be
 * dropped, so a `header` on one means nothing and is not written back.
 */
final class PaneHeaderTest extends TestCase
{
    public function testHappeningSoonHasNoHeaderUntilTheLayoutAsksForItBack(): void
    {
        $plain = LayoutPane::parse(['t' => 'pane', 'kind' => 'insights']);

        self::assertNotNull($plain);
        self::assertFalse($plain->showsHeader());
        self::assertSame(['t' => 'pane', 'kind' => 'insights'], $plain->toArray(), 'The default is not stored');

        $asked = LayoutPane::parse(['t' => 'pane', 'kind' => 'insights', 'header' => true]);

        self::assertNotNull($asked);
        self::assertTrue($asked->showsHeader());
        self::assertSame(['t' => 'pane', 'kind' => 'insights', 'header' => true], $asked->toArray());
    }

    /** Only `true` asks for it; anything else the page did not send does not. */
    public function testTheHeaderIsAskedBackForWithTrueOrNotAtAll(): void
    {
        self::assertFalse(LayoutPane::parse(['t' => 'pane', 'kind' => 'insights', 'header' => 'yes'])?->showsHeader());
        self::assertFalse(LayoutPane::parse(['t' => 'pane', 'kind' => 'insights', 'header' => 1])?->showsHeader());
    }

    public function testAPaneWhoseHeaderIsItsToolbarAlwaysHasOneAndStoresNothing(): void
    {
        foreach ([PaneKind::List, PaneKind::Message, PaneKind::Contacts, PaneKind::Tasks] as $kind) {
            self::assertTrue(LayoutNode::pane($kind)->showsHeader(), $kind->value);

            $parsed = LayoutPane::parse(['t' => 'pane', 'kind' => $kind->value, 'header' => true]);

            self::assertNotNull($parsed);
            self::assertTrue($parsed->showsHeader(), $kind->value);
            self::assertSame(['t' => 'pane', 'kind' => $kind->value], $parsed->toArray(), $kind->value);
        }

        $calendar = LayoutPane::parse(['t' => 'pane', 'kind' => 'calendar', 'id' => 'c1', 'header' => true]);

        self::assertSame(['t' => 'pane', 'kind' => 'calendar', 'id' => 'c1'], $calendar?->toArray());
    }

    public function testTheHeaderAndOnDemandAreStoredSideBySide(): void
    {
        $pane = LayoutPane::parse(['t' => 'pane', 'kind' => 'insights', 'demand' => true, 'header' => true]);

        self::assertSame(['t' => 'pane', 'kind' => 'insights', 'demand' => true, 'header' => true], $pane?->toArray());
    }
}

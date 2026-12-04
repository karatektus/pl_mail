<?php

declare(strict_types=1);

namespace App\Tests\Domain\DTO\Layout;

use App\Domain\DTO\Layout\DeviceLayout;
use App\Domain\DTO\Layout\LayoutNode;
use App\Domain\DTO\Layout\LayoutPane;
use App\Domain\DTO\Layout\Sidebar;
use App\Domain\Enum\Layout\PaneKind;
use App\Domain\Enum\Layout\PaneState;
use PHPUnit\Framework\TestCase;

/**
 * Minimised, hidden and on demand (#791).
 *
 * On demand is the layout's, stored with the workspace; what a pane is right
 * now is the device's, in its cookie, and only where it differs from what the
 * layout makes the pane. Both are read here as the untrusted input they are.
 */
final class PaneStateTest extends TestCase
{
    public function testOnDemandSurvivesTheRoundTripAndIsLeftOutWhenNotSet(): void
    {
        $pane = LayoutPane::parse(['t' => 'pane', 'kind' => 'contacts', 'demand' => true]);

        self::assertNotNull($pane);
        self::assertTrue($pane->demand);
        self::assertSame(['t' => 'pane', 'kind' => 'contacts', 'demand' => true], $pane->toArray());

        // A document from before it reads and writes exactly as it did.
        self::assertSame(['t' => 'pane', 'kind' => 'list'], LayoutPane::parse(['t' => 'pane', 'kind' => 'list'])?->toArray());
    }

    /** Only `true` is on demand; anything else the page did not send is not. */
    public function testOnDemandIsTrueOrNothing(): void
    {
        self::assertFalse(LayoutPane::parse(['t' => 'pane', 'kind' => 'tasks', 'demand' => 'yes'])?->demand);
        self::assertTrue(LayoutPane::parse(['t' => 'pane', 'kind' => 'calendar', 'id' => 'c1', 'demand' => true])?->demand);
    }

    public function testWithoutAWordFromTheDeviceAPaneIsWhatTheLayoutMakesIt(): void
    {
        $device = DeviceLayout::fromCookie(null);

        self::assertSame(PaneState::Open, $device->paneState('w1', LayoutNode::pane(PaneKind::List)));
        self::assertSame(PaneState::Hidden, $device->paneState('w1', new LayoutPane(PaneKind::Calendar, null, true)));
    }

    public function testTheDevicesWordWins(): void
    {
        $device = DeviceLayout::fromCookie('{"w1":{"p":{"calendar":"o","list":"m","tasks":"h"}}}');

        self::assertSame(PaneState::Open, $device->paneState('w1', new LayoutPane(PaneKind::Calendar, null, true)));
        self::assertSame(PaneState::Minimised, $device->paneState('w1', LayoutNode::pane(PaneKind::List)));
        self::assertSame(PaneState::Hidden, $device->paneState('w1', LayoutNode::pane(PaneKind::Tasks)));

        // Another workspace's word is not this one's.
        self::assertSame(PaneState::Open, $device->paneState('w2', LayoutNode::pane(PaneKind::List)));
    }

    /** A further calendar is named by its key, as everywhere else. */
    public function testAFurtherCalendarIsNamedByItsKey(): void
    {
        $device = DeviceLayout::fromCookie('{"w1":{"p":{"calendar~c1":"m"}}}');

        self::assertSame(PaneState::Minimised, $device->paneState('w1', new LayoutPane(PaneKind::Calendar, 'c1')));
        self::assertSame(PaneState::Open, $device->paneState('w1', LayoutNode::pane(PaneKind::Calendar)));
    }

    public function testWhatIsNotAStateIsIgnored(): void
    {
        foreach (['{"w1":{"p":{"list":"x"}}}', '{"w1":{"p":"m"}}', '{"w1":{"p":{"list":3}}}'] as $cookie) {
            self::assertSame(PaneState::Open, DeviceLayout::fromCookie($cookie)->paneState('w1', LayoutNode::pane(PaneKind::List)), $cookie);
        }
    }

    public function testASidebarRowShowsAndHidesAPaneButNotTheMail(): void
    {
        self::assertSame(['t' => 'pane', 'kind' => 'contacts'], Sidebar::entry(['t' => 'pane', 'kind' => 'contacts']));
        self::assertNull(Sidebar::entry(['t' => 'pane', 'kind' => 'list']));
        self::assertNull(Sidebar::entry(['t' => 'pane', 'kind' => 'nonsense']));
    }
}

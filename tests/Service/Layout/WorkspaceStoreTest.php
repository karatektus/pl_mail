<?php

declare(strict_types=1);

namespace App\Tests\Service\Layout;

use App\Domain\DTO\Layout\LayoutSplit;
use App\Domain\DTO\Layout\Workspaces;
use App\Domain\Enum\Layout\PaneKind;
use App\Domain\Enum\Layout\SplitDirection;
use App\Entity\User\User;
use App\Service\Layout\WorkspaceStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The first workspace is the layout the user had before #755.
 *
 * Nobody's screen should change on the day workspaces arrive: the panes that
 * were docked are the panes in the first workspace, in the order the old row
 * drew them, at proportions taken from the widths they were dragged to. These
 * read the old settings by their stored keys, because the constants and
 * properties that named them are gone — so a test that set them through the
 * entity could not exist, and one that did not set them would prove nothing.
 *
 * Against the real container for the translator: the first workspace's name is
 * stored as text in the user's language.
 */
final class WorkspaceStoreTest extends KernelTestCase
{
    private WorkspaceStore $store;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->store = self::getContainer()->get(WorkspaceStore::class);
    }

    public function testANewAccountStartsWithTheMailAndTheCalendarBesideIt(): void
    {
        $workspace = $this->store->initial(new User())->active();

        self::assertSame([PaneKind::List, PaneKind::Calendar], $workspace->root->kinds());
        self::assertSame('w1', $workspace->id);
    }

    public function testACalendarSomebodyShutStaysShut(): void
    {
        foreach ([['calendar.pane_mode', 'mail'], ['calendar.pane_open', false]] as [$key, $value]) {
            $user = new User();
            $user->setSetting($key, $value);

            self::assertSame([PaneKind::List], $this->store->initial($user)->active()->root->kinds(), $key);
        }
    }

    public function testTheReadingPaneBesideTheListIsAMessagePaneAtItsShare(): void
    {
        $user = new User();
        $user->setSetting('calendar.pane_mode', 'mail');
        $user->setSetting('reading.pane_mode', 'right');
        $user->setSetting('reading.pane_width_pct', 40);

        $root = $this->store->initial($user)->active()->root;

        self::assertInstanceOf(LayoutSplit::class, $root);
        self::assertSame([PaneKind::List, PaneKind::Message], $root->kinds());
        self::assertEqualsWithDelta([0.6, 0.4], $root->sizes, 0.0001);
    }

    public function testEveryDockedPaneFollowsTheMailInTheOldRowsOrder(): void
    {
        $user = new User();
        $user->setSetting('calendar.pane_mode', 'calendar');
        $user->setSetting('contacts.pane_mode', 'split');
        $user->setSetting('tasks.pane_open', true);

        self::assertSame(
            [PaneKind::List, PaneKind::Calendar, PaneKind::Contacts, PaneKind::Tasks],
            $this->store->initial($user)->active()->root->kinds(),
        );
    }

    public function testDocksTooWideToShareARowLeaveTheMailAThird(): void
    {
        $user = new User();
        $user->setSetting('calendar.pane_width', 900);
        $user->setSetting('contacts.pane_open', true);
        $user->setSetting('contacts.pane_width', 900);
        $user->setSetting('tasks.pane_open', true);
        $user->setSetting('tasks.pane_width', 900);

        $root = $this->store->initial($user)->active()->root;

        self::assertInstanceOf(LayoutSplit::class, $root);
        self::assertEqualsWithDelta(0.34, $root->sizes[0], 0.0001);
    }

    public function testAStoredDocumentWinsOverTheOldSettings(): void
    {
        $user = new User();
        $user->setSetting('tasks.pane_open', true);
        $user->setSetting(User::SETTING_WORKSPACES, [
            'workspaces' => [['id' => 'mine', 'name' => 'Mine', 'layout' => ['t' => 'pane', 'kind' => 'contacts']]],
            'active'     => 0,
        ]);

        self::assertSame([PaneKind::Contacts], $this->store->load($user)->active()->root->kinds());
    }

    public function testAStoredDocumentThatNoLongerParsesFallsBackToTheOldLayout(): void
    {
        $user = new User();
        $user->setSetting('calendar.pane_mode', 'mail');
        $user->setSetting(User::SETTING_WORKSPACES, ['workspaces' => 'garbage']);

        // The old layout, and the insights pane above its list as for anybody
        // starting out (withInsights).
        self::assertSame([PaneKind::Insights, PaneKind::List], $this->store->load($user)->active()->root->kinds());
    }

    // ── The insights pane (PaneKind::Insights) ───────────────────────────

    public function testANewAccountGetsTheInsightsPaneAboveItsList(): void
    {
        $root = $this->store->load(new User())->active()->root;

        self::assertInstanceOf(LayoutSplit::class, $root);
        self::assertSame(SplitDirection::Row, $root->direction);
        self::assertSame([PaneKind::Insights, PaneKind::List, PaneKind::Calendar], $root->kinds());

        $column = $root->children[0];
        self::assertInstanceOf(LayoutSplit::class, $column);
        self::assertSame(SplitDirection::Column, $column->direction);
        self::assertEqualsWithDelta([0.2, 0.8], $column->sizes, 0.0001);
    }

    /** Saved before the pane existed: the strip was above every list, and the pane goes there. */
    public function testADocumentFromBeforeThePaneGetsItAboveEveryList(): void
    {
        $user = new User();
        $user->setSetting(User::SETTING_WORKSPACES, [
            'workspaces' => [
                ['id' => 'a', 'name' => 'Mail', 'layout' => ['t' => 'split', 'id' => 's1', 'dir' => 'row', 'sizes' => [0.5, 0.5], 'children' => [
                    ['t' => 'pane', 'kind' => 'list'],
                    ['t' => 'pane', 'kind' => 'message'],
                ]]],
                ['id' => 'b', 'name' => 'Plan', 'layout' => ['t' => 'pane', 'kind' => 'calendar']],
            ],
            'active' => 0,
        ]);

        $all = $this->store->load($user)->all;

        self::assertSame([PaneKind::Insights, PaneKind::List, PaneKind::Message], $all[0]->root->kinds());
        self::assertSame([PaneKind::Calendar], $all[1]->root->kinds(), 'a workspace without a list had no strip, and gets no pane');
    }

    /** A list already in a column: the pane joins that column rather than a column inside it. */
    public function testAListAlreadyInAColumnSharesItWithThePane(): void
    {
        $user = new User();
        $user->setSetting(User::SETTING_WORKSPACES, [
            'workspaces' => [['id' => 'a', 'name' => 'Mail', 'layout' => ['t' => 'split', 'id' => 's1', 'dir' => 'col', 'sizes' => [0.5, 0.5], 'children' => [
                ['t' => 'pane', 'kind' => 'list'],
                ['t' => 'pane', 'kind' => 'tasks'],
            ]]]],
            'active' => 0,
        ]);

        $root = $this->store->load($user)->active()->root;

        self::assertInstanceOf(LayoutSplit::class, $root);
        self::assertSame(SplitDirection::Column, $root->direction);
        self::assertSame([PaneKind::Insights, PaneKind::List, PaneKind::Tasks], $root->kinds());
        self::assertEqualsWithDelta([0.1, 0.4, 0.5], $root->sizes, 0.0001);
    }

    /** Saved since: what the user arranged is what they get, the pane closed included. */
    public function testADocumentSavedSinceIsLeftAsItIs(): void
    {
        $user = new User();
        $user->setSetting(User::SETTING_WORKSPACES, [
            'workspaces' => [['id' => 'a', 'name' => 'Mail', 'layout' => ['t' => 'pane', 'kind' => 'list']]],
            'active'     => 0,
            'v'          => Workspaces::VERSION,
        ]);

        self::assertSame([PaneKind::List], $this->store->load($user)->active()->root->kinds());
    }

    /** Somebody who had switched the strip off does not find a pane they said no to. */
    public function testNoPaneForSomebodyWhoSwitchedTheStripOff(): void
    {
        $user = new User();
        $user->setSetting(User::SETTING_INSIGHT_PANE_DISABLED, true);

        self::assertSame([PaneKind::List, PaneKind::Calendar], $this->store->load($user)->active()->root->kinds());
    }

    public function testASavedDocumentSaysWhichShapeItIs(): void
    {
        $user = new User();
        $this->store->save($user, $this->store->load($user));

        self::assertSame(Workspaces::VERSION, $user->getSetting(User::SETTING_WORKSPACES)['v'] ?? null);
        self::assertSame(
            [PaneKind::Insights, PaneKind::List, PaneKind::Calendar],
            $this->store->load($user)->active()->root->kinds(),
            'read back, it is the same arrangement, not upgraded a second time',
        );
    }
}

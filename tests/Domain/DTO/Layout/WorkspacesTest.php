<?php

declare(strict_types=1);

namespace App\Tests\Domain\DTO\Layout;

use App\Domain\DTO\Layout\LayoutPane;
use App\Domain\DTO\Layout\LayoutSplit;
use App\Domain\DTO\Layout\Workspaces;
use App\Domain\Enum\Layout\PaneKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The workspaces document as the server reads it (#755): what is refused, and
 * the two things that are repaired rather than refused.
 *
 * The browser posts the whole document on every change, so this parser is the
 * one gate between what a page (or anybody with a token) sends and what every
 * later page is drawn from. A layout that names a pane twice would draw one
 * pane's DOM into two cells; one with no panes would draw nothing at all. Both
 * must stop here, not in the template.
 *
 * The repairs are the ones the browser's own edits produce in passing — a split
 * left with one child after a close, a row inside a row after a move — so
 * refusing them would turn an ordinary edit into a 422 and a layout that
 * silently stops saving.
 */
final class WorkspacesTest extends TestCase
{
    public function testAValidDocumentRoundTrips(): void
    {
        $document = self::document([self::workspace('w1', 'Triage', self::row('s1', [self::pane('list'), self::pane('message')], [0.4, 0.6]))]);

        $workspaces = Workspaces::fromArray($document);

        self::assertNotNull($workspaces);
        self::assertEquals($document + ['v' => Workspaces::VERSION], $workspaces->toArray(), 'written back with the shape it is now');
    }

    public function testADocumentFromBeforeSidebarsReadsAsBefore(): void
    {
        $workspace = Workspaces::fromArray(['workspaces' => [['id' => 'w1', 'name' => 'Mail', 'layout' => self::pane('list')]], 'active' => 0])?->active();

        self::assertNotNull($workspace);
        self::assertNull($workspace->groups, 'every account');
        self::assertSame('mail', $workspace->sidebar);
        self::assertSame([], $workspace->targets);
        self::assertSame('switch', $workspace->missing);
    }

    public function testTheWorkspaceKeysAreReadLeniently(): void
    {
        $document = self::document([
            ['id' => 'w1', 'name' => 'Work', 'layout' => self::row('s1', [self::pane('list'), self::pane('calendar')], [0.5, 0.5]),
             'groups' => [3, 3, 'x', 5], 'sidebar' => 'sb1', 'targets' => ['calendar' => 'calendar', 'tasks' => 'tasks', 'nope' => 'list'], 'missing' => 'edge'],
            ['id' => 'w2', 'name' => 'Rest', 'layout' => self::pane('list'), 'groups' => [], 'sidebar' => null, 'missing' => 'sideways'],
            ['id' => 'w3', 'name' => 'Odd', 'layout' => self::pane('message'), 'groups' => 'all', 'sidebar' => '../etc'],
        ]);

        $all = Workspaces::fromArray($document)?->all;

        self::assertNotNull($all);
        self::assertSame([3, 5], $all[0]->groups, 'doubles and non-ids dropped');
        self::assertSame('sb1', $all[0]->sidebar);
        self::assertSame(['calendar' => 'calendar'], $all[0]->targets, 'only a pane of this workspace, of a known kind');
        self::assertSame('edge', $all[0]->missing);

        self::assertNull($all[1]->groups, 'no groups is every account');
        self::assertNull($all[1]->sidebar, 'none is a choice');
        self::assertSame('switch', $all[1]->missing);

        self::assertNull($all[2]->groups);
        self::assertSame('mail', $all[2]->sidebar, 'an id that is no id is the Mail sidebar');
    }

    /**
     * #997: the pane a conversation opens over, and its bar. Written only
     * when set, so a workspace without them round-trips as before (the test
     * above); read leniently, because the page drops a host that stops
     * holding and a document saved in between must not cost the workspace.
     */
    public function testThePaneAConversationOpensOverRoundTrips(): void
    {
        $document = self::document([
            self::workspace('w1', 'Plan', self::row('s1', [self::pane('list'), self::pane('calendar')], [0.4, 0.6])) + ['messageIn' => 'calendar', 'messageBar' => false],
            self::workspace('w2', 'Tasks', self::row('s2', [self::pane('list'), self::pane('tasks')], [0.4, 0.6])) + ['messageIn' => 'tasks'],
        ]);

        $workspaces = Workspaces::fromArray($document);

        self::assertNotNull($workspaces);
        self::assertSame('calendar', $workspaces->all[0]->messageIn);
        self::assertFalse($workspaces->all[0]->messageBar);
        self::assertTrue($workspaces->all[1]->messageBar, 'the bar is the default');
        self::assertEquals($document + ['v' => Workspaces::VERSION], $workspaces->toArray(), 'a bar left on is not written');
    }

    /** @return iterable<string, array{array<string, mixed>, mixed}> */
    public static function hostsThatDoNotHold(): iterable
    {
        $listCalendar = self::row('s1', [self::pane('list'), self::pane('calendar')], [0.5, 0.5]);

        yield 'not in the workspace'  => [$listCalendar, 'tasks'];
        yield 'the list'              => [$listCalendar, 'list'];
        yield 'not a key'             => [$listCalendar, ['calendar']];
        yield 'Happening soon'        => [self::row('s1', [self::pane('list'), self::pane('insights')], [0.5, 0.5]), 'insights'];
        yield 'beside a Message pane' => [self::row('s1', [self::pane('list'), self::pane('message'), self::pane('calendar')], [0.3, 0.4, 0.3]), 'calendar'];
    }

    #[DataProvider('hostsThatDoNotHold')]
    public function testAHostThatDoesNotHoldReadsAsNone(array $layout, mixed $messageIn): void
    {
        $workspace = Workspaces::fromArray(self::document([self::workspace('w1', 'Plan', $layout) + ['messageIn' => $messageIn, 'messageBar' => false]]))?->active();

        self::assertNotNull($workspace, 'the workspace itself is kept');
        self::assertNull($workspace->messageIn);
        self::assertArrayNotHasKey('messageIn', $workspace->toArray());
        self::assertArrayNotHasKey('messageBar', $workspace->toArray());
    }

    /** @return iterable<string, array{mixed}> */
    public static function refused(): iterable
    {
        $list = self::pane('list');

        yield 'not an array'              => ['nonsense'];
        yield 'no workspaces'             => [['workspaces' => [], 'active' => 0]];
        yield 'ten workspaces'            => [self::document(array_map(static fn (int $i): array => self::workspace('w' . $i, 'W' . $i, $list), range(1, 10)))];
        yield 'the same id twice'         => [self::document([self::workspace('w1', 'A', $list), self::workspace('w1', 'B', $list)])];
        yield 'an id with a slash'        => [self::document([self::workspace('w/1', 'A', $list)])];
        yield 'a blank name'              => [self::document([self::workspace('w1', '   ', $list)])];
        yield 'a name too long'           => [self::document([self::workspace('w1', str_repeat('x', 41), $list)])];
        yield 'an unknown pane'           => [self::document([self::workspace('w1', 'A', self::pane('browser'))])];
        yield 'a pane twice'              => [self::document([self::workspace('w1', 'A', self::row('s1', [$list, $list], [0.5, 0.5]))])];
        yield 'a calendar id twice'       => [self::document([self::workspace('w1', 'A', self::row('s1', [self::calendar('c2'), self::calendar('c2')], [0.5, 0.5]))])];
        yield 'an id on a list'           => [self::document([self::workspace('w1', 'A', ['t' => 'pane', 'kind' => 'list', 'id' => 'l2'])])];
        yield 'a calendar id in capitals' => [self::document([self::workspace('w1', 'A', self::calendar('C2'))])];
        yield 'five calendars'            => [self::document([self::workspace('w1', 'A', self::row('s1', [self::pane('calendar'), self::calendar('a'), self::calendar('b'), self::calendar('c'), self::calendar('d')], [1, 1, 1, 1, 1]))])];
        yield 'sizes and children differ' => [self::document([self::workspace('w1', 'A', self::row('s1', [$list, self::pane('message')], [1.0]))])];
        yield 'a zero size'               => [self::document([self::workspace('w1', 'A', self::row('s1', [$list, self::pane('message')], [1.0, 0]))])];
        yield 'a size as a string'        => [self::document([self::workspace('w1', 'A', self::row('s1', [$list, self::pane('message')], ['0.5', 0.5]))])];
        yield 'an unknown direction'      => [self::document([self::workspace('w1', 'A', ['t' => 'split', 'id' => 's1', 'dir' => 'diagonal', 'sizes' => [1, 1], 'children' => [$list, self::pane('message')]])])];
        yield 'a split without an id'     => [self::document([self::workspace('w1', 'A', ['t' => 'split', 'dir' => 'row', 'sizes' => [1, 1], 'children' => [$list, self::pane('message')]])])];
        yield 'an invisible share'        => [self::document([self::workspace('w1', 'A', self::row('s1', [$list, self::pane('message')], [1000, 1]))])];
    }

    #[DataProvider('refused')]
    public function testAnInvalidDocumentIsRefusedWhole(mixed $document): void
    {
        self::assertNull(Workspaces::fromArray($document));
    }

    public function testCalendarsComeUpToFourTimesEachNamedByItsKey(): void
    {
        $layout = self::row('s1', [self::pane('list'), self::pane('calendar'), self::calendar('c2'), self::calendar('c3'), self::calendar('c4')], [0.2, 0.2, 0.2, 0.2, 0.2]);
        $workspaces = Workspaces::fromArray(self::document([self::workspace('w1', 'Planning', $layout)]));

        self::assertNotNull($workspaces);

        $workspace = $workspaces->active();

        self::assertSame(['list', 'calendar', 'calendar~c2', 'calendar~c3', 'calendar~c4'], $workspace->root->keys());
        self::assertTrue($workspace->hasKey('calendar~c3'));
        self::assertFalse($workspace->hasKey('calendar~c9'));
        // The id is kept as sent, so the page finds its pane again.
        self::assertSame(['t' => 'pane', 'kind' => 'calendar', 'id' => 'c2'], $workspace->root->toArray()['children'][2]);
    }

    public function testACalendarInTwoWorkspacesIsTwoCalendars(): void
    {
        $document = self::document([
            self::workspace('w1', 'Mail', self::row('s1', [self::pane('list'), self::pane('calendar')], [1, 1])),
            self::workspace('w2', 'Planning', self::row('s2', [self::pane('calendar'), self::pane('list')], [1, 1])),
        ]);

        $first  = Workspaces::fromArray($document);
        $second = Workspaces::fromArray($document);

        self::assertNotNull($first);
        self::assertNotNull($second);

        // The first keeps the plain key; the repeat gets an id of its own,
        // the same on every read so its remembered view stays with it.
        $planning = $first->all[1]->root->keys()[0];

        self::assertSame(['list', 'calendar'], $first->all[0]->root->keys());
        self::assertMatchesRegularExpression('/^calendar~c[0-9a-f]{8}$/', $planning);
        self::assertSame($planning, $second->all[1]->root->keys()[0]);

        // And it round-trips: the stored document then names it.
        self::assertEquals($first->toArray(), Workspaces::fromArray($first->toArray())?->toArray());
    }

    public function testASplitOfOneIsThatOne(): void
    {
        $workspaces = Workspaces::fromArray(self::document([self::workspace('w1', 'A', self::row('s1', [self::pane('calendar')], [1]))]));

        self::assertNotNull($workspaces);

        $root = $workspaces->active()->root;

        self::assertInstanceOf(LayoutPane::class, $root);
        self::assertSame(PaneKind::Calendar, $root->kind);
    }

    public function testARowInsideARowIsFoldedIntoItWithTheSharesMultipliedThrough(): void
    {
        $inner = self::row('s2', [self::pane('message'), self::pane('calendar')], [0.5, 0.5]);
        $workspaces = Workspaces::fromArray(self::document([self::workspace('w1', 'A', self::row('s1', [self::pane('list'), $inner], [0.4, 0.6]))]));

        self::assertNotNull($workspaces);

        $root = $workspaces->active()->root;

        self::assertInstanceOf(LayoutSplit::class, $root);
        self::assertSame([PaneKind::List, PaneKind::Message, PaneKind::Calendar], $root->kinds());
        self::assertEqualsWithDelta([0.4, 0.3, 0.3], $root->sizes, 0.0001);
    }

    public function testAColumnInsideARowIsKept(): void
    {
        $inner = ['t' => 'split', 'id' => 's2', 'dir' => 'col', 'sizes' => [1, 1], 'children' => [self::pane('message'), self::pane('calendar')]];
        $workspaces = Workspaces::fromArray(self::document([self::workspace('w1', 'A', self::row('s1', [self::pane('list'), $inner], [1, 1]))]));

        self::assertNotNull($workspaces);

        $root = $workspaces->active()->root;

        self::assertInstanceOf(LayoutSplit::class, $root);
        self::assertInstanceOf(LayoutSplit::class, $root->children[1]);
    }

    public function testSharesAreScaledToSumToOne(): void
    {
        $workspaces = Workspaces::fromArray(self::document([self::workspace('w1', 'A', self::row('s1', [self::pane('list'), self::pane('message')], [2, 6]))]));

        self::assertNotNull($workspaces);

        $root = $workspaces->active()->root;

        self::assertInstanceOf(LayoutSplit::class, $root);
        self::assertEqualsWithDelta([0.25, 0.75], $root->sizes, 0.0001);
    }

    public function testAnActiveIndexOutOfRangePointsAtTheFirst(): void
    {
        $document           = self::document([self::workspace('w1', 'A', self::pane('list'))]);
        $document['active'] = 3;

        self::assertSame(0, Workspaces::fromArray($document)?->activeIndex);
    }

    public function testTheKindsAWorkspaceDoesNotShowAreItsAbsentOnes(): void
    {
        $workspaces = Workspaces::fromArray(self::document([self::workspace('w1', 'A', self::row('s1', [self::pane('list'), self::pane('tasks')], [1, 1]))]));

        self::assertNotNull($workspaces);
        self::assertSame([PaneKind::Message, PaneKind::Calendar, PaneKind::Contacts, PaneKind::Insights], $workspaces->active()->absentKinds());
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $workspaces
     *
     * @return array{workspaces: list<array<string, mixed>>, active: int}
     */
    private static function document(array $workspaces): array
    {
        return ['workspaces' => $workspaces, 'active' => 0];
    }

    /**
     * @param array<string, mixed> $layout
     *
     * @return array<string, mixed>
     */
    private static function workspace(string $id, string $name, array $layout): array
    {
        // With #783's keys at their "as before" values, which a document
        // always comes back with: testADocumentFromBeforeSidebarsReadsAsBefore.
        return ['id' => $id, 'name' => $name, 'layout' => $layout, 'groups' => null, 'sidebar' => 'mail', 'targets' => new \stdClass(), 'missing' => 'switch'];
    }

    /** @return array<string, string> a calendar after the first */
    private static function calendar(string $id): array
    {
        return ['t' => 'pane', 'kind' => 'calendar', 'id' => $id];
    }

    /** @return array<string, mixed> */
    private static function pane(string $kind): array
    {
        return ['t' => 'pane', 'kind' => $kind];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param list<mixed>                $sizes
     *
     * @return array<string, mixed>
     */
    private static function row(string $id, array $children, array $sizes): array
    {
        return ['t' => 'split', 'id' => $id, 'dir' => 'row', 'sizes' => $sizes, 'children' => $children];
    }
}

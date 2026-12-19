<?php

declare(strict_types=1);

namespace App\Domain\DTO\Layout;

use App\Domain\Enum\Layout\PaneKind;

/**
 * A leaf of the layout tree: one pane, named by what it shows.
 *
 * Most kinds appear once in a workspace and are named by their kind alone. A
 * calendar may appear more than once, each keeping its own view (one on the
 * week, one on the month): the first is `{"kind": "calendar"}` like any other
 * pane, and each further one carries an `id`, which is what tells them apart —
 * in the page, where each has its own frame, and in the per-pane view the
 * calendar remembers (User::SETTING_CALENDAR_PANE_VIEWS). key() is that name:
 * the kind, or `calendar~<id>`.
 *
 * `demand` marks a pane shown on demand: it keeps its place and its size in
 * the layout, but is hidden until somebody asks for it — with its button in
 * the top bar, a sidebar row, or anything else that opens it by name. Which
 * of those panes is open right now belongs to the device, like the divider
 * positions (DeviceLayout::paneState()). Stored only when set, so a document
 * from before it reads and writes exactly as it did.
 *
 * `header` asks for the header back on a pane that does without one by
 * default (PaneKind::dropsHeader(), #1176) — the layout manager's "No
 * header", unticked. Stored the same way, only when set, which is what makes
 * "no header" the default for every workspace that already has the pane; on
 * any other kind it means nothing, is never sent, and is dropped when read.
 */
final readonly class LayoutPane extends LayoutNode
{
    /** Short, because it ends up in a frame id, a URL and a cookie. */
    public const string ID_PATTERN = '/^[a-z0-9]{1,16}$/';

    public function __construct(
        public PaneKind $kind,
        public ?string  $id = null,
        public bool     $demand = false,
        public bool     $header = false,
    ) {
    }

    /**
     * One pane, or null. An `id` on anything but a calendar, or one that is
     * not ID_PATTERN, is refused: only calendars come more than once, and the
     * page never sends anything else.
     *
     * @param array<mixed> $data
     */
    public static function parse(array $data): ?self
    {
        $kind   = PaneKind::tryFrom(is_string($data['kind'] ?? null) ? $data['kind'] : '');
        $id     = $data['id'] ?? null;
        $demand = true === ($data['demand'] ?? false);

        if (null === $kind) {
            return null;
        }

        $header = true === $kind->dropsHeader() && true === ($data['header'] ?? false);

        if (null === $id) {
            return new self($kind, null, $demand, $header);
        }

        if (PaneKind::Calendar !== $kind || false === is_string($id) || 1 !== preg_match(self::ID_PATTERN, $id)) {
            return null;
        }

        return new self($kind, $id, $demand, $header);
    }

    /** Whether the pane is drawn with its header row: always, unless its kind can do without. */
    public function showsHeader(): bool
    {
        return false === $this->kind->dropsHeader() || true === $this->header;
    }

    /** The pane's name in the page: its kind, or `calendar~<id>` for a further calendar. */
    public function key(): string
    {
        return null === $this->id ? $this->kind->value : $this->kind->value . '~' . $this->id;
    }

    public function toArray(): array
    {
        $array = null === $this->id
            ? ['t' => 'pane', 'kind' => $this->kind->value]
            : ['t' => 'pane', 'kind' => $this->kind->value, 'id' => $this->id];

        if (true === $this->demand) {
            $array['demand'] = true;
        }

        if (true === $this->header) {
            $array['header'] = true;
        }

        return $array;
    }

    public function kinds(): array
    {
        return [$this->kind];
    }

    public function panes(): array
    {
        return [$this];
    }

    public function mapPanes(callable $map): LayoutNode
    {
        return $map($this);
    }

    public function hasSplit(string $id): bool
    {
        return false;
    }
}

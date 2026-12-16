<?php

declare(strict_types=1);

namespace App\Domain\Enum\Layout;

/**
 * What a pane in a workspace shows (#755).
 *
 * Six, and each at most once per workspace — except the calendar, which may
 * appear up to Workspace::MAX_CALENDARS times, each on a view of its own (this
 * week beside this month), told apart by an id (LayoutPane). The mail list is
 * the reason for "at most once": it is bound to the page's address, the list
 * poll, the selection and the arrow-key navigation, and a second independent
 * list is a feature of its own (a follow-up issue), not a case of this enum.
 * Contacts, tasks and the message are unique for a simpler reason: two copies
 * of the address book side by side would be the same address book twice.
 *
 * The cases are in the order a new workspace offers them and the order the
 * tray and the menus list them.
 */
enum PaneKind: string
{
    /** The conversations of a folder, a label or a search: the mail list frame. */
    case List = 'list';

    /**
     * The open conversation. Without this pane in the layout, a conversation
     * opens in place of the list, as it always did with the reading pane off.
     */
    case Message = 'message';

    case Calendar = 'calendar';

    case Contacts = 'contacts';

    case Tasks = 'tasks';

    /**
     * What the mail is about to make happen: a parcel out for delivery, a
     * flight tomorrow (MailInsight, InsightPane). It used to be a band drawn
     * inside the mail list's pane; a pane of its own can go wherever the user
     * puts it, in a workspace with no list too.
     *
     * The one pane that comes and goes by itself: with nothing to show it
     * takes no room (its cell is collapsed, see "Workspaces" in app.css), so
     * it costs nothing on the days that are most days.
     */
    case Insights = 'insights';

    /**
     * The panes of the calendar, contacts and tasks, which go together with
     * the policy that switches them off (#596).
     *
     * @return list<self>
     */
    public static function groupware(): array
    {
        return [self::Calendar, self::Contacts, self::Tasks];
    }

    /**
     * The narrowest this pane is usable at, in CSS pixels.
     *
     * A divider stops here and a split that would put a pane below it is
     * refused with a toast rather than drawn. The list's and the message's are
     * the floors the reading pane had (22rem and 24rem at the default text
     * size); the calendar's is CalendarView::minimumPaneWidth() for Day, and a
     * week or month in the pane raises it at run time (see the frame's
     * data-pane-min-width); the address book's is the floor its header was laid
     * out for (it used to be CONTACTS_PANE_MIN_WIDTH).
     */
    public function minWidth(): int
    {
        return match ($this) {
            self::List     => 352,
            self::Message  => 384,
            self::Calendar => 320,
            self::Contacts => 368,
            self::Tasks    => 320,
            // Three rows of a title, a date and one button.
            self::Insights => 260,
        };
    }

    /**
     * The lowest this pane is usable at, in CSS pixels, for a split above and
     * below. Its header plus a few rows: under this a list shows its toolbar
     * and nothing else.
     */
    public function minHeight(): int
    {
        return match ($this) {
            self::List, self::Message   => 220,
            self::Calendar              => 260,
            self::Contacts, self::Tasks => 200,
            // The heading and one row: it is sized to say a little.
            self::Insights              => 96,
        };
    }

    /**
     * Whether the pane can do without its header row (#1176), and does
     * unless the layout asks for it back (LayoutPane::$header).
     *
     * Happening soon only. Its header holds a name the rows already make
     * plain, a ✕ and the pane menu, and on a pane sized to say a little it was
     * taller than a row; without it the ✕ and the menu float in over the
     * pane's corner on hover (see "A pane without its header" in app.css).
     * Every other pane's header is a toolbar — the list's actions, the
     * calendar's views, the address book's search — and hiding one would
     * hide what the pane is used with.
     */
    public function dropsHeader(): bool
    {
        return match ($this) {
            self::Insights => true,
            self::List, self::Message, self::Calendar, self::Contacts, self::Tasks => false,
        };
    }

    /** The pane's name in menus, the tray and the tab strip. */
    public function transKey(): string
    {
        return 'layout.pane.' . $this->value;
    }

    /** Font Awesome classes for the pane's icon in menus and the tray. */
    public function icon(): string
    {
        return match ($this) {
            self::List     => 'fa-solid fa-inbox',
            self::Message  => 'fa-regular fa-envelope-open',
            self::Calendar => 'fa-regular fa-calendar',
            self::Contacts => 'fa-regular fa-address-book',
            self::Tasks    => 'fa-solid fa-list-check',
            self::Insights => 'fa-regular fa-bell',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Enum\User;

/**
 * Everything a key can do in the mail screens (#1146), and the key it does it
 * with until somebody chooses another.
 *
 * The one list of shortcuts. assets/controllers/ui/shortcuts_controller.js is
 * handed the user's bindings as `{binding: action}` and dispatches by the
 * action; the `?` list and the settings card are drawn from the cases here;
 * Keymap refuses a key another action already has. Before this the keys were
 * spelt in three places — the controller's switch, the help template, and for
 * #856's own key a list of taken keys in PHP — kept in step by a comment.
 *
 * A binding is what KeyboardEvent.key says for the press, so `I` is Shift and
 * i, and `#` is whatever the layout needs to type one. Two presses are
 * written with a space between them: `g i`. A key held with a modifier is a
 * chord (#1147), written `Alt+1`, `Alt+Shift+ArrowLeft` or `Mod+Enter`, where
 * Mod is ⌘ on a Mac and Ctrl elsewhere; its key is the physical one, as
 * assets/chords.js reads it. See Keymap::normalise().
 *
 * Not here, because they cannot be chosen: ↓ and ↑ beside `j` and `k` (they
 * move the list's focus, #469), Enter beside `o` (a focused control's own
 * Enter comes first), and Escape.
 */
enum ShortcutAction: string
{
    // ── Anywhere ──────────────────────────────────────────────────────────
    case Compose          = 'compose';
    case Search           = 'search';
    case GoInbox          = 'go_inbox';
    case GoStarred        = 'go_starred';
    case GoSent           = 'go_sent';
    case GoDrafts         = 'go_drafts';
    case GoArchive        = 'go_archive';
    case Undo             = 'undo';
    case Help             = 'help';
    case SettingsPalette  = 'settings_palette';

    // ── The list ──────────────────────────────────────────────────────────
    case Next             = 'next';
    case Previous         = 'previous';
    case Open             = 'open';
    case Select           = 'select';
    case SelectAll        = 'select_all';
    case SelectNone       = 'select_none';
    case SelectRead       = 'select_read';
    case SelectUnread     = 'select_unread';
    case SelectStarred    = 'select_starred';
    case ConversationView = 'conversation_view';

    // ── On the selection, the open conversation or the row ────────────────
    case Archive          = 'archive';
    case ArchiveNext      = 'archive_next';
    case ArchivePrevious  = 'archive_previous';
    case Delete           = 'delete';
    case Spam             = 'spam';
    case Star             = 'star';
    case Pin              = 'pin';
    case MarkRead         = 'mark_read';
    case MarkUnread       = 'mark_unread';
    case Label            = 'label';
    case Move             = 'move';
    case Snooze           = 'snooze';

    // ── In an open conversation ───────────────────────────────────────────
    case Back             = 'back';
    case Reply            = 'reply';
    case ReplyAll         = 'reply_all';
    case Forward          = 'forward';

    // ── Panes and workspaces (#1147) ──────────────────────────────────────
    case PaneFocusLeft    = 'pane_focus_left';
    case PaneFocusRight   = 'pane_focus_right';
    case PaneFocusUp      = 'pane_focus_up';
    case PaneFocusDown    = 'pane_focus_down';
    case PaneMoveLeft     = 'pane_move_left';
    case PaneMoveRight    = 'pane_move_right';
    case PaneMoveUp       = 'pane_move_up';
    case PaneMoveDown     = 'pane_move_down';
    case PaneSplitRight   = 'pane_split_right';
    case PaneSplitBelow   = 'pane_split_below';
    case PaneFullWidth    = 'pane_full_width';
    case PaneClose        = 'pane_close';
    case PaneMinimise     = 'pane_minimise';
    case PaneHide         = 'pane_hide';
    case LayoutMenu       = 'layout_menu';
    case WorkspaceEdit    = 'workspace_edit';
    case Workspace1       = 'workspace_1';
    case Workspace2       = 'workspace_2';
    case Workspace3       = 'workspace_3';
    case Workspace4       = 'workspace_4';
    case Workspace5       = 'workspace_5';
    case Workspace6       = 'workspace_6';
    case Workspace7       = 'workspace_7';
    case Workspace8       = 'workspace_8';
    case Workspace9       = 'workspace_9';

    // ── Writing ───────────────────────────────────────────────────────────
    case Send             = 'send';
    case SendOther        = 'send_other';

    /**
     * The key it has until somebody chooses another, or null for none.
     *
     * The two "archive and open …" actions have none on purpose (#856): `e`
     * is Archive's, and which of them somebody wants, if either, is theirs to
     * say. Bound to `n`, say, `e` stays a plain archive beside it.
     */
    public function defaultBinding(): ?string
    {
        return match ($this) {
            self::Compose          => 'c',
            self::Search           => '/',
            self::GoInbox          => 'g i',
            self::GoStarred        => 'g s',
            self::GoSent           => 'g t',
            self::GoDrafts         => 'g d',
            self::GoArchive        => 'g a',
            self::Undo             => 'z',
            self::Help             => '?',
            self::Next             => 'j',
            self::Previous         => 'k',
            self::Open             => 'o',
            self::Select           => 'x',
            self::SelectAll        => '* a',
            self::SelectNone       => '* n',
            self::SelectRead       => '* r',
            self::SelectUnread     => '* u',
            self::SelectStarred    => '* s',
            self::ConversationView => 't',
            self::Archive          => 'e',
            self::ArchiveNext      => null,
            self::ArchivePrevious  => null,
            self::Delete           => '#',
            self::Spam             => '!',
            self::Star             => 's',
            self::Pin              => 'p',
            self::MarkRead         => 'I',
            self::MarkUnread       => 'U',
            self::Label            => 'l',
            self::Move             => 'v',
            self::Snooze           => 'b',
            self::Back             => 'u',
            self::Reply            => 'r',
            self::ReplyAll         => 'a',
            self::Forward          => 'f',
            self::SettingsPalette  => 'Mod+k',
            self::PaneFocusLeft    => 'Alt+ArrowLeft',
            self::PaneFocusRight   => 'Alt+ArrowRight',
            self::PaneFocusUp      => 'Alt+ArrowUp',
            self::PaneFocusDown    => 'Alt+ArrowDown',
            self::PaneMoveLeft     => 'Alt+Shift+ArrowLeft',
            self::PaneMoveRight    => 'Alt+Shift+ArrowRight',
            self::PaneMoveUp       => 'Alt+Shift+ArrowUp',
            self::PaneMoveDown     => 'Alt+Shift+ArrowDown',
            self::PaneSplitRight   => 'Alt+\\',
            self::PaneSplitBelow   => 'Alt+-',
            self::PaneFullWidth    => 'Alt+Enter',
            self::PaneClose        => 'Alt+w',
            self::PaneMinimise     => 'Alt+m',
            self::PaneHide         => 'Alt+h',
            self::LayoutMenu       => 'Alt+l',
            self::WorkspaceEdit    => 'Alt+e',
            self::Workspace1, self::Workspace2, self::Workspace3, self::Workspace4, self::Workspace5,
            self::Workspace6, self::Workspace7, self::Workspace8, self::Workspace9 => sprintf('Alt+%d', $this->workspace()),
            self::Send             => 'Mod+Enter',
            self::SendOther        => 'Mod+Shift+Enter',
        };
    }

    /**
     * The heading it is listed under, in `?` and on the settings card — the
     * groups the help has always had. Its translation is
     * `shortcuts.groups.<group>`.
     */
    public function group(): string
    {
        return match ($this) {
            self::Compose, self::Search, self::GoInbox, self::GoStarred, self::GoSent,
            self::GoDrafts, self::GoArchive, self::Undo, self::Help, self::SettingsPalette => 'anywhere',
            self::Next, self::Previous, self::Open, self::Select, self::SelectAll, self::SelectNone,
            self::SelectRead, self::SelectUnread, self::SelectStarred, self::ConversationView => 'list',
            self::Archive, self::ArchiveNext, self::ArchivePrevious, self::Delete, self::Spam, self::Star,
            self::Pin, self::MarkRead, self::MarkUnread, self::Label, self::Move, self::Snooze => 'actions',
            self::Back, self::Reply, self::ReplyAll, self::Forward => 'conversation',
            self::Send, self::SendOther => 'compose',
            default => 'panes',
        };
    }

    /** What it is called, in `?` and on the settings card; translate with labelParameters(). */
    public function labelKey(): string
    {
        return null === $this->workspace() ? sprintf('shortcuts.keys.%s', $this->value) : 'shortcuts.keys.workspace_switch_to';
    }

    /** @return array<string, int> */
    public function labelParameters(): array
    {
        return null === $this->workspace() ? [] : ['%number%' => $this->workspace()];
    }

    /** Which workspace a "switch to" action is for, counted from 1; null for every other action. */
    public function workspace(): ?int
    {
        return str_starts_with($this->value, 'workspace_') && ctype_digit(substr($this->value, 10))
            ? (int) substr($this->value, 10)
            : null;
    }

    /**
     * The actions under their headings, in the order `?` lists them.
     *
     * @return array<string, list<self>>
     */
    public static function grouped(): array
    {
        $groups = ['anywhere' => [], 'list' => [], 'actions' => [], 'conversation' => [], 'panes' => [], 'compose' => []];

        foreach (self::cases() as $action) {
            $groups[$action->group()][] = $action;
        }

        return $groups;
    }
}

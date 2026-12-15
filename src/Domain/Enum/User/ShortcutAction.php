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
 * written with a space between them: `g i`. See Keymap::normalise().
 *
 * Not here, because they cannot be chosen yet or at all: ↓ and ↑ beside `j`
 * and `k` (they move the list's focus, #469), Enter beside `o` (a focused
 * control's own Enter comes first), Escape, and the keys held with Alt, Ctrl
 * or ⌘ — the panes', the composer's and the settings palette's, which are
 * step 4 of #1146.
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
            self::GoDrafts, self::GoArchive, self::Undo, self::Help => 'anywhere',
            self::Next, self::Previous, self::Open, self::Select, self::SelectAll, self::SelectNone,
            self::SelectRead, self::SelectUnread, self::SelectStarred, self::ConversationView => 'list',
            self::Archive, self::ArchiveNext, self::ArchivePrevious, self::Delete, self::Spam, self::Star,
            self::Pin, self::MarkRead, self::MarkUnread, self::Label, self::Move, self::Snooze => 'actions',
            self::Back, self::Reply, self::ReplyAll, self::Forward => 'conversation',
        };
    }

    /** What it is called, in `?` and on the settings card. */
    public function labelKey(): string
    {
        return sprintf('shortcuts.keys.%s', $this->value);
    }

    /**
     * The actions under their headings, in the order `?` lists them.
     *
     * @return array<string, list<self>>
     */
    public static function grouped(): array
    {
        $groups = ['anywhere' => [], 'list' => [], 'actions' => [], 'conversation' => []];

        foreach (self::cases() as $action) {
            $groups[$action->group()][] = $action;
        }

        return $groups;
    }
}

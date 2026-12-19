<?php

declare(strict_types=1);

namespace App\Tests\Domain\DTO\User;

use App\Domain\DTO\User\Keymap;
use App\Domain\Enum\User\ShortcutAction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * One person's keys (#1146): what may be bound, what is refused and why, and
 * how a stored map that no longer adds up is read.
 */
final class KeymapTest extends TestCase
{
    public function testTheDefaultsAreEveryActionsOwnKey(): void
    {
        $keymap = Keymap::defaults();

        self::assertSame('e', $keymap->binding(ShortcutAction::Archive));
        self::assertSame('g i', $keymap->binding(ShortcutAction::GoInbox));
        self::assertNull($keymap->binding(ShortcutAction::ArchiveNext), 'no key until somebody gives it one');
        self::assertNull($keymap->toSetting(), 'nothing stored for the defaults');
    }

    public function testNoTwoDefaultsShareAKeyOrStartEachOthersSequence(): void
    {
        $keymap = Keymap::defaults();

        foreach (ShortcutAction::cases() as $action) {
            $binding = $action->defaultBinding();

            if (null !== $binding) {
                self::assertNull($keymap->refusal($action, $binding), $action->value);
            }
        }

        self::assertCount(33, $keymap->byBinding(), 'every single-key default but the two archive-and-open actions');
        self::assertCount(28, $keymap->chords(), 'every chord default (#1147)');
        self::assertSame('pane_split_right', $keymap->chords()['Alt+\\']);
        self::assertSame('workspace_3', $keymap->chords()['Alt+3']);
        self::assertSame('send', $keymap->chords()['Mod+Enter']);
        self::assertSame('send_other', $keymap->chords()['Mod+Shift+Enter']);
    }

    public function testAChosenKeyIsStoredAndTheDefaultAgainIsNot(): void
    {
        $keymap = Keymap::defaults()->with(ShortcutAction::ArchiveNext, 'n');

        self::assertNotNull($keymap);
        self::assertSame(['archive_next' => 'n'], $keymap->toSetting());
        self::assertSame('archive_next', $keymap->byBinding()['n']);
        self::assertSame('archive', $keymap->byBinding()['e'], 'e stays a plain archive');

        $back = $keymap->with(ShortcutAction::ArchiveNext, '');

        self::assertNotNull($back);
        self::assertNull($back->toSetting(), 'no key is that action\'s default, so nothing is stored');
    }

    public function testNoKeyForAnActionThatHadOneIsStoredAsNull(): void
    {
        $keymap = Keymap::defaults()->with(ShortcutAction::Undo, null);

        self::assertNotNull($keymap);
        self::assertSame(['undo' => null], $keymap->toSetting());
        self::assertArrayNotHasKey('z', $keymap->byBinding());
    }

    public function testAKeyAnotherActionHasIsRefusedNamingIt(): void
    {
        $keymap = Keymap::defaults();

        self::assertNull($keymap->with(ShortcutAction::ArchiveNext, 'e'));
        self::assertSame([Keymap::REFUSED_TAKEN, ShortcutAction::Archive], $keymap->refusal(ShortcutAction::ArchiveNext, 'e'));
        self::assertSame([Keymap::REFUSED_TAKEN, ShortcutAction::GoInbox], $keymap->refusal(ShortcutAction::Compose, 'g  i'));
    }

    public function testASingleKeyCannotAlsoStartASequence(): void
    {
        $keymap = Keymap::defaults();

        self::assertSame([Keymap::REFUSED_PREFIX, ShortcutAction::GoInbox], $keymap->refusal(ShortcutAction::ArchiveNext, 'g'));
        self::assertSame([Keymap::REFUSED_PREFIX, ShortcutAction::Archive], $keymap->refusal(ShortcutAction::ArchiveNext, 'e x'));
        self::assertNull($keymap->refusal(ShortcutAction::ArchiveNext, 'g n'), 'a new sequence under g is fine');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function typed(): iterable
    {
        yield 'a letter'            => ['n', 'n'];
        yield 'a capital is Shift'  => ['N', 'N'];
        yield 'a digit'             => ['3', '3'];
        yield 'punctuation'         => ['=', '='];
        yield 'a sequence'          => [' g   n ', 'g n'];
        yield 'a non-Latin letter'  => ['ö', 'ö'];
        yield 'a key\'s name'       => ['Enter', null];
        yield 'three presses'       => ['g n m', null];
        yield 'nothing'             => ['  ', null];
    }

    #[DataProvider('typed')]
    public function testWhatCanBeTypedAsAKey(string $typed, ?string $binding): void
    {
        self::assertSame($binding, Keymap::normalise($typed));
    }

    public function testAKeyThatCannotBeOneIsRefusedAsInvalid(): void
    {
        self::assertSame([Keymap::REFUSED_INVALID, null], Keymap::defaults()->refusal(ShortcutAction::ArchiveNext, 'ArrowDown'));
    }

    public function testTwoKeysSwappedInStepsAreReadBackSwapped(): void
    {
        // j and k swapped: k on next needs previous moved first, and a stored
        // map read one choice at a time would refuse the first of the two.
        $keymap = Keymap::fromSetting(['next' => 'k', 'previous' => 'j']);

        self::assertSame('k', $keymap->binding(ShortcutAction::Next));
        self::assertSame('j', $keymap->binding(ShortcutAction::Previous));
    }

    public function testAStoredChoiceOnADefaultTakesItAndTheDefaultIsGivenUp(): void
    {
        $keymap = Keymap::fromSetting(['archive_next' => 'e']);

        self::assertSame('archive_next', $keymap->byBinding()['e']);
        self::assertNull($keymap->binding(ShortcutAction::Archive), 'not a second action on e');
    }

    public function testAStoredMapThatClashesWithItselfIsCalmedDown(): void
    {
        $keymap = Keymap::fromSetting([
            'archive_next'     => 'n',
            'archive_previous' => 'n',
            'compose'          => 'g',
            'nonsense'         => 'q',
            'undo'             => 'Enter',
            'star'             => 7,
        ]);

        self::assertSame('archive_previous', $keymap->byBinding()['n'], 'one of the two keeps it');
        self::assertNull($keymap->binding(ShortcutAction::ArchiveNext));
        self::assertNull($keymap->binding(ShortcutAction::Compose), 'g on its own would never be pressed');
        self::assertSame('z', $keymap->binding(ShortcutAction::Undo), 'a key that cannot be one is the default');
        self::assertSame('s', $keymap->binding(ShortcutAction::Star));

        foreach (ShortcutAction::cases() as $action) {
            $binding = $keymap->binding($action);
            self::assertTrue(null === $binding || null === $keymap->refusal($action, $binding), $action->value);
        }
    }

    public function testAResetIsRefusedWhileTheDefaultIsAnothersChoice(): void
    {
        $keymap = Keymap::defaults()->with(ShortcutAction::Undo, null)?->with(ShortcutAction::ArchiveNext, 'z');

        self::assertNotNull($keymap);
        self::assertNull($keymap->reset(ShortcutAction::Undo));
        self::assertNotNull($keymap->reset(ShortcutAction::ArchiveNext));
    }

    public function testACapitalIsDrawnAsShiftAndTheLetter(): void
    {
        $keymap = Keymap::defaults();

        self::assertSame([['Shift', 'i']], $keymap->presses(ShortcutAction::MarkRead));
        self::assertSame([['g'], ['i']], $keymap->presses(ShortcutAction::GoInbox));
        self::assertSame([['#']], $keymap->presses(ShortcutAction::Delete));
        self::assertSame([], $keymap->presses(ShortcutAction::ArchiveNext));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function chordsTyped(): iterable
    {
        yield 'spelt the one way' => ['shift+alt+ARROWLEFT', 'Alt+Shift+ArrowLeft'];
        yield 'letter in lower case' => ['Mod+K', 'Mod+k'];
        yield 'punctuation key' => ['Alt+\\', 'Alt+\\'];
        yield 'Mod and Alt together' => ['Alt+Mod+1', 'Mod+Alt+1'];
        yield 'Shift alone is a capital, not a chord' => ['Shift+a', null];
        yield 'a modifier twice' => ['Alt+Alt+1', null];
        yield 'no key' => ['Alt+', null];
        yield 'a key no keyboard has' => ['Alt+Spaceship', null];
        yield 'space is the system\'s' => ['Mod+Space', null];
        yield 'Ctrl is spelt Mod' => ['Ctrl+k', null];
    }

    #[DataProvider('chordsTyped')]
    public function testWhatCanBeTypedAsAChord(string $typed, ?string $binding): void
    {
        self::assertSame($binding, Keymap::normalise($typed));
    }

    public function testAChordIsCheckedLikeAnyOtherKey(): void
    {
        $keymap = Keymap::defaults();

        self::assertSame([Keymap::REFUSED_TAKEN, ShortcutAction::Workspace1], $keymap->refusal(ShortcutAction::Send, 'Alt+1'));
        self::assertNull($keymap->refusal(ShortcutAction::Send, 'Mod+s'));
        self::assertNull($keymap->refusal(ShortcutAction::ArchiveNext, 'Alt+g'), 'a chord never starts a sequence');
    }

    public function testKeysTheBrowserKeepsAreRefused(): void
    {
        $keymap = Keymap::defaults();

        foreach (['Mod+w', 'Mod+T', 'Mod+r', 'Alt+Tab', 'Mod+Shift+Tab'] as $typed) {
            self::assertSame([Keymap::REFUSED_RESERVED, null], $keymap->refusal(ShortcutAction::SettingsPalette, $typed), $typed);
        }

        self::assertNull($keymap->with(ShortcutAction::SettingsPalette, 'Mod+w'));
    }

    public function testAChordMovedToAnotherKeyIsReadBack(): void
    {
        $keymap = Keymap::defaults()->with(ShortcutAction::Send, 'Mod+s')?->with(ShortcutAction::Workspace1, 'Alt+Shift+1');

        self::assertNotNull($keymap);

        $read = Keymap::fromSetting($keymap->toSetting());

        self::assertSame('send', $read->chords()['Mod+s']);
        self::assertSame('workspace_1', $read->chords()['Alt+Shift+1']);
        self::assertArrayNotHasKey('Mod+Enter', $read->chords());
        self::assertArrayNotHasKey('Mod+s', $read->byBinding(), 'chords are not handed to ui--shortcuts');
    }

    public function testAChordIsDrawnAsOnePressOfAllItsKeys(): void
    {
        $keymap = Keymap::defaults();

        self::assertSame([['Alt', 'Shift', '←']], $keymap->presses(ShortcutAction::PaneMoveLeft));
        self::assertSame([['Mod', 'Enter']], $keymap->presses(ShortcutAction::Send));
        self::assertSame([['Alt', '7']], $keymap->presses(ShortcutAction::Workspace7));
    }

    public function testAWorkspaceIsNamedByItsNumber(): void
    {
        self::assertSame('shortcuts.keys.workspace_switch_to', ShortcutAction::Workspace4->labelKey());
        self::assertSame(['%number%' => 4], ShortcutAction::Workspace4->labelParameters());
        self::assertSame([], ShortcutAction::PaneClose->labelParameters());
        self::assertSame('panes', ShortcutAction::Workspace4->group());
        self::assertSame('compose', ShortcutAction::Send->group());
    }
}

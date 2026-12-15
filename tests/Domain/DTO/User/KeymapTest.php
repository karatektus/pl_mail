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

        self::assertCount(33, $keymap->byBinding(), 'every default but the two archive-and-open actions');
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
}

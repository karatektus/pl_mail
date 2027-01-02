<?php

declare(strict_types=1);

namespace App\Tests\Domain\DTO\Mail;

use App\Domain\DTO\Mail\StartMailbox;
use App\Domain\Enum\Mail\StartMailboxKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The spelling of a place plMail opens on (#1403).
 *
 * The web's select, Preferences/set and the backup all hand this a string
 * somebody else wrote. What it must not do is read a malformed one as some
 * place: `inbox:` with no id is not the first inbox, and `label:` with no path
 * is not every label.
 */
final class StartMailboxTest extends TestCase
{
    /** @return iterable<string, array{string|null, StartMailboxKind, string|null}> */
    public static function places(): iterable
    {
        yield 'nothing stored'   => [null, StartMailboxKind::Inbox, null];
        yield 'the inbox'        => ['inbox', StartMailboxKind::Inbox, null];
        yield 'all mail'         => ['all', StartMailboxKind::AllMail, null];
        yield 'starred'          => ['starred', StartMailboxKind::Starred, null];
        yield 'a unified inbox'  => ['inbox:12', StartMailboxKind::UnifiedInbox, '12'];
        yield 'a label'          => ['label:Clients/Acme', StartMailboxKind::Label, 'Clients/Acme'];
        yield 'a label with a colon' => ['label:Re: later', StartMailboxKind::Label, 'Re: later'];
    }

    #[DataProvider('places')]
    public function testAPlaceReadsBackAsItWasWritten(?string $value, StartMailboxKind $kind, ?string $target): void
    {
        $place = StartMailbox::parse($value);

        self::assertNotNull($place);
        self::assertSame($kind, $place->kind);
        self::assertSame($target, $place->target);
        self::assertSame($value ?? 'inbox', $place->value());
    }

    /** @return iterable<string, array{string}> */
    public static function nonsense(): iterable
    {
        yield 'no inbox id'        => ['inbox:'];
        yield 'an inbox name'      => ['inbox:Work'];
        yield 'inbox zero'         => ['inbox:0'];
        yield 'no label path'      => ['label:'];
        yield 'a blank label path' => ['label:   '];
        yield 'an unknown word'    => ['spam'];
        yield 'empty'              => [''];
    }

    #[DataProvider('nonsense')]
    public function testAMalformedValueIsNoPlaceRatherThanTheNearestOne(string $value): void
    {
        self::assertNull(StartMailbox::parse($value));
    }
}

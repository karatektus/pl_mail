<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\DTO\Mail\StartMailbox;
use App\Domain\Enum\Mail\UnifiedInboxIcon;
use App\Service\Mail\StartMailboxResolver;
use App\Service\Mail\UnifiedInboxes;
use App\Tests\Jmap\JmapTestCase;

/**
 * plMail opens where the person chose, and on the Inbox when that place has
 * gone (#1403).
 *
 * The second half is the one that matters. A unified inbox can be deleted and
 * a label renamed after it was chosen, and opening on a 404 after signing in
 * would be the worst possible answer to either.
 */
final class StartMailboxResolverTest extends JmapTestCase
{
    public function testNothingChosenOpensTheInbox(): void
    {
        self::assertSame('/mail/inbox', $this->resolver()->path($this->user));
    }

    public function testAllMailAndStarredOpenTheirLists(): void
    {
        $this->user->startMailbox = StartMailbox::parse('all') ?? self::fail();
        self::assertSame('/mail/all', $this->resolver()->path($this->user));

        $this->user->startMailbox = StartMailbox::parse('starred') ?? self::fail();
        self::assertSame('/mail/starred', $this->resolver()->path($this->user));
    }

    public function testALabelOpensItsRowByPath(): void
    {
        $this->customLabel('Clients');

        $this->user->startMailbox = StartMailbox::label('Clients');

        self::assertSame('/mail/label/path/Clients', $this->resolver()->path($this->user));
    }

    public function testALabelThatIsGoneOpensTheInboxRatherThanANotFoundPage(): void
    {
        $this->user->startMailbox = StartMailbox::label('Renamed since');

        self::assertSame('/mail/inbox', $this->resolver()->path($this->user));
        self::assertSame('label:Renamed since', $this->user->startMailbox->value(), 'the choice itself is kept');
    }

    public function testAUnifiedInboxOpensByIdAndADeletedOneOpensTheInbox(): void
    {
        $inboxes = self::getContainer()->get(UnifiedInboxes::class);
        $work    = $inboxes->create($this->user, 'Work', UnifiedInboxIcon::Briefcase->value);

        $this->user->startMailbox = StartMailbox::unifiedInbox((int) $work->id);
        self::assertSame(sprintf('/mail/inbox/%d', $work->id), $this->resolver()->path($this->user));

        $this->user->startMailbox = StartMailbox::unifiedInbox(999999);
        self::assertSame('/mail/inbox', $this->resolver()->path($this->user));
    }

    private function resolver(): StartMailboxResolver
    {
        return self::getContainer()->get(StartMailboxResolver::class);
    }
}

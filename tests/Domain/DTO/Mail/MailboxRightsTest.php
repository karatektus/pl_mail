<?php

declare(strict_types=1);

namespace App\Tests\Domain\DTO\Mail;

use App\Domain\DTO\Mail\MailboxRights;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use PHPUnit\Framework\TestCase;

/**
 * Rights add up across a person's own row and their groups', and Manage
 * includes everything (#597).
 */
final class MailboxRightsTest extends TestCase
{
    public function testNoRowsMeansNothing(): void
    {
        $none = MailboxRights::none();

        self::assertFalse($none->mayRead());
        self::assertFalse($none->mayFlag());
        self::assertFalse($none->maySend());
        self::assertFalse($none->isShared());
    }

    public function testTheOwnerMayDoEverythingAndIsNotAMember(): void
    {
        $owner = MailboxRights::owner();

        self::assertTrue($owner->mayOrganize());
        self::assertTrue($owner->maySend());
        self::assertTrue($owner->mayManage());
        self::assertFalse($owner->isShared());
    }

    public function testTheHigherRightWinsOnEachAxis(): void
    {
        $own   = new MailboxRights(MailRight::Organize, SendRight::None);
        $group = new MailboxRights(MailRight::Read, SendRight::OnBehalf, alwaysVisible: true);

        $sum = $own->with($group);

        self::assertSame(MailRight::Organize, $sum->mail);
        self::assertSame(SendRight::OnBehalf, $sum->send);
        self::assertTrue($sum->alwaysVisible);
        self::assertTrue($sum->isShared());
    }

    /** Answering marks a message answered, so a send right brings flagging along. */
    public function testReadWithSendingMayFlagButNotOrganize(): void
    {
        $rights = new MailboxRights(MailRight::Read, SendRight::OnBehalf);

        self::assertTrue($rights->mayFlag());
        self::assertFalse($rights->mayOrganize());
    }

    public function testReadAloneMayNotFlag(): void
    {
        self::assertFalse(new MailboxRights(MailRight::Read)->mayFlag());
    }

    public function testManageIncludesEverything(): void
    {
        $rights = new MailboxRights(manage: true);

        self::assertTrue($rights->mayRead());
        self::assertTrue($rights->mayOrganize());
        self::assertTrue($rights->maySend());
    }

    /** #1004: the addresses a member may send from, added up across rows. */
    public function testAllowedAddressesAddUpAndOneOpenRowOpensThemAll(): void
    {
        $sales   = new MailboxRights(MailRight::Read, SendRight::OnBehalf, addresses: ['sales@example.test']);
        $support = new MailboxRights(MailRight::Read, SendRight::As, addresses: ['support@example.test']);
        $open    = new MailboxRights(MailRight::Read, SendRight::OnBehalf);

        self::assertTrue($sales->maySendFrom(' Sales@Example.test '));
        self::assertFalse($sales->maySendFrom('support@example.test'));

        $both = $sales->with($support);
        self::assertTrue($both->maySendFrom('support@example.test'));
        self::assertSame(SendRight::As, $both->sendMode());
        self::assertTrue($sales->with($open)->maySendFrom('anything@example.test'));

        // A row that may not send adds no address, and does not open them all.
        self::assertFalse($sales->with(new MailboxRights(MailRight::Organize))->maySendFrom('support@example.test'));
        self::assertFalse(new MailboxRights(MailRight::Read)->maySendFrom('support@example.test'));
    }

    public function testManageSendsAsTheMailboxFromEveryAddress(): void
    {
        $rights = new MailboxRights(manage: true, addresses: ['sales@example.test']);

        self::assertSame(SendRight::As, $rights->sendMode());
        self::assertSame(SendRight::As, MailboxRights::owner()->sendMode());
        self::assertTrue(MailboxRights::owner()->maySendFrom('whatever@example.test'));
    }

    /** Draft only (#1008): writes the mailbox's drafts, never sends, never flags. */
    public function testDraftOnlyWritesButNeitherSendsNorFlags(): void
    {
        $rights = new MailboxRights(MailRight::Read, SendRight::Draft, addresses: ['support@example.test']);

        self::assertTrue($rights->mayDraft());
        self::assertTrue($rights->mayDraftFrom('Support@example.test'));
        self::assertFalse($rights->mayDraftFrom('sales@example.test'));
        self::assertFalse($rights->maySend());
        self::assertFalse($rights->maySendFrom('support@example.test'));
        self::assertFalse($rights->mayFlag());
        self::assertSame(SendRight::Draft, $rights->sendMode());

        $withSending = $rights->with(new MailboxRights(MailRight::Read, SendRight::OnBehalf, addresses: ['sales@example.test']));
        self::assertTrue($withSending->maySendFrom('support@example.test'));
        self::assertSame(SendRight::OnBehalf, $withSending->sendMode());
        self::assertFalse(new MailboxRights(MailRight::Read)->mayDraft());
    }
}

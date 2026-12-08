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
}

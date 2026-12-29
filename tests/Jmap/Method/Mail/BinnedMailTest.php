<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Jmap\Method\Mail\EmailGetMethod;
use App\Jmap\Method\Mail\EmailQueryMethod;
use App\Jmap\Method\Mail\EmailSetMethod;
use App\Jmap\Method\Mail\MailboxGetMethod;
use App\Tests\Jmap\JmapTestCase;

/**
 * Mail in the bin is in the bin only, over JMAP as on the web (#1329).
 *
 * Deleting spam adds Trash and leaves its Spam label, so restoring it knows
 * where it came from. The web lists leave binned mail out of every list but
 * the bin; Email/query, mailboxIds and the Mailbox counts did not, and the
 * phone's Spam list went on showing what it had just deleted.
 */
final class BinnedMailTest extends JmapTestCase
{
    private Message $spam;
    private Message $deleted;

    protected function setUp(): void
    {
        parent::setUp();

        $this->spam    = $this->receivedMessage([LabelRole::Spam]);
        $this->deleted = $this->receivedMessage([LabelRole::Spam]);

        $result = self::getContainer()->get(EmailSetMethod::class)->handle(
            ['accountId' => $this->accountId(), 'destroy' => [(string) $this->deleted->id]],
            $this->context(),
        );

        self::assertSame([(string) $this->deleted->id], $result['destroyed']);
        self::assertSame(['spam', 'trash'], $this->rolesOn($this->deleted), 'the delete keeps the Spam label');
    }

    public function testDeletedSpamIsListedInTrashAndNotInSpam(): void
    {
        self::assertSame([(string) $this->spam->id], $this->idsIn(LabelRole::Spam));
        self::assertSame([(string) $this->deleted->id], $this->idsIn(LabelRole::Trash));
    }

    public function testInMailboxOtherThanTheBinLeavesBinnedMailOut(): void
    {
        $ids = $this->query(['filter' => ['inMailboxOtherThan' => [$this->mailboxIdFor(LabelRole::Trash)]]])['ids'];

        self::assertContains((string) $this->spam->id, $ids);
        self::assertNotContains((string) $this->deleted->id, $ids);
    }

    public function testItsMailboxIdsNameTheBinAlone(): void
    {
        $list = self::getContainer()->get(EmailGetMethod::class)->handle(
            [
                'accountId'  => $this->accountId(),
                'ids'        => [(string) $this->deleted->id, (string) $this->spam->id],
                'properties' => ['mailboxIds'],
            ],
            $this->context(),
        )['list'];

        $byId = array_column($list, 'mailboxIds', 'id');

        self::assertSame([$this->mailboxIdFor(LabelRole::Trash) => true], $byId[(string) $this->deleted->id]);
        self::assertSame([$this->mailboxIdFor(LabelRole::Spam) => true], $byId[(string) $this->spam->id]);
    }

    public function testTheSpamCountLeavesItOutAndTheTrashCountHasIt(): void
    {
        $spam  = $this->mailboxIdFor(LabelRole::Spam);
        $trash = $this->mailboxIdFor(LabelRole::Trash);

        $list = self::getContainer()->get(MailboxGetMethod::class)->handle(
            ['accountId' => $this->accountId(), 'ids' => [$spam, $trash], 'properties' => ['totalEmails', 'totalThreads']],
            $this->context(),
        )['list'];

        $byId = array_column($list, null, 'id');

        self::assertSame(1, $byId[$spam]['totalEmails']);
        self::assertSame(1, $byId[$spam]['totalThreads']);
        self::assertSame(1, $byId[$trash]['totalEmails']);
        self::assertSame(1, $byId[$trash]['totalThreads']);
    }

    /** @return list<string> */
    private function idsIn(LabelRole $role): array
    {
        return $this->query(['filter' => ['inMailbox' => $this->mailboxIdFor($role)]])['ids'];
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function query(array $arguments): array
    {
        return self::getContainer()->get(EmailQueryMethod::class)->handle(
            $arguments + ['accountId' => $this->accountId()],
            $this->context(),
        );
    }
}

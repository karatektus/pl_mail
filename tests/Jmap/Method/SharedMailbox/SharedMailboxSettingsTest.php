<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\SharedMailbox;

use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;

/**
 * A member's own settings for the mailboxes shared with them, over JMAP
 * (#1078): read, changed under the web's rules, and nobody else's.
 *
 * The seed's account and a second one are the owner's; Chris is the member.
 */
final class SharedMailboxSettingsTest extends JmapTestCase
{
    private User $member;
    private AccountAccess $access;
    private Account $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member            = new User();
        $this->member->email     = 'chris-' . uniqid('', true) . '@example.test';
        $this->member->nameFirst = 'Chris';
        $this->member->nameLast  = 'Member';
        $this->member->roles     = ['ROLE_USER'];
        $this->member->password  = 'x';
        $this->em->persist($this->member);

        $this->second = $this->secondAccount();

        $this->access            = AccountAccess::forUser($this->account, $this->member);
        $this->access->mailRight = MailRight::Read;
        $this->access->sendRight = SendRight::None;
        $this->em->persist($this->access);

        $other            = AccountAccess::forUser($this->second, $this->member);
        $other->mailRight = MailRight::Read;
        $this->em->persist($other);
        $this->em->flush();

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    public function testTheMemberReadsTheirSettings(): void
    {
        $get = $this->call('SharedMailbox/get', ['ids' => null]);

        self::assertSame([(string) $this->account->id, (string) $this->second->id], array_column($get[1]['list'], 'id'));
        self::assertSame(
            ['nickname' => null, 'hidden' => false, 'sortOrder' => 0, 'unifiedInboxId' => null, 'sendMode' => 'none'],
            array_intersect_key($get[1]['list'][0], array_flip(['nickname', 'hidden', 'sortOrder', 'sendMode', 'unifiedInboxId'])),
        );
    }

    public function testNicknameColourHiddenAndOrder(): void
    {
        $id  = (string) $this->account->id;
        $set = $this->call('SharedMailbox/set', ['update' => [$id => [
            'nickname'    => 'Help desk',
            'customColor' => '#AA3300',
            'hidden'      => true,
            'sortOrder'   => 1,
        ]]]);
        self::assertArrayHasKey($id, $set[1]['updated'], json_encode($set[1]) ?: '');
        self::assertNotSame($set[1]['oldState'], $set[1]['newState']);

        $this->reset();
        $list = $this->call('SharedMailbox/get', ['ids' => null])[1]['list'];

        self::assertSame([(string) $this->second->id, $id], array_column($list, 'id'), 'moved down one place');
        self::assertSame(['Help desk', '#aa3300', null, true], [$list[1]['nickname'], $list[1]['customColor'], $list[1]['colorIndex'], $list[1]['hidden']]);

        $session = json_decode((string) json_encode(self::getContainer()->get(\App\Jmap\Session\SessionBuilder::class)->build($this->member)), true);
        $entry   = $session['accounts'][$id];
        self::assertSame('Help desk', $entry['name']);
        self::assertSame(['#aa3300', true], [$entry['accountCapabilities'][Capability::ACCOUNT]['color'], $entry['accountCapabilities'][Capability::ACCOUNT]['hidden']]);

        // The owner's colour again, and back in view.
        $this->call('SharedMailbox/set', ['update' => [$id => ['customColor' => null, 'hidden' => false]]]);
        $this->reset();
        $one = $this->call('SharedMailbox/get', ['ids' => [$id]])[1]['list'][0];
        self::assertSame([null, null, false], [$one['customColor'], $one['colorIndex'], $one['hidden']]);
    }

    public function testTheWebsRulesHold(): void
    {
        $id = (string) $this->account->id;

        $bad = $this->call('SharedMailbox/set', ['update' => [
            $id      => ['colorIndex' => 99],
            '999999' => ['nickname' => 'x'],
        ]]);
        self::assertSame('invalidProperties', $bad[1]['notUpdated'][$id]['type']);
        self::assertSame('notFound', $bad[1]['notUpdated']['999999']['type'], 'only mailboxes shared with them');

        $name = $this->call('SharedMailbox/set', ['update' => [$id => ['senderName' => 'Chris at Support']]]);
        self::assertSame('forbidden', $name[1]['notUpdated'][$id]['type'], 'a reader sends under no name');

        $this->access->alwaysVisible = true;
        $this->em->flush();
        $this->reset();

        $hide = $this->call('SharedMailbox/set', ['update' => [$id => ['hidden' => true]]]);
        self::assertSame('invalidProperties', $hide[1]['notUpdated'][$id]['type']);
    }

    public function testASenderSetsTheirNameAndSignature(): void
    {
        $this->access->sendRight = SendRight::As;
        $this->em->flush();
        $this->reset();

        $id  = (string) $this->account->id;
        $set = $this->call('SharedMailbox/set', ['update' => [$id => [
            'senderName' => 'Chris at Support',
            'signature'  => '<p>Chris<script>x</script></p>',
        ]]]);
        self::assertArrayHasKey($id, $set[1]['updated'], json_encode($set[1]) ?: '');

        $this->reset();
        $one = $this->call('SharedMailbox/get', ['ids' => [$id]])[1]['list'][0];
        self::assertSame('Chris at Support', $one['senderName']);
        self::assertStringContainsString('Chris', (string) $one['signature']);
        self::assertStringNotContainsString('script', (string) $one['signature']);
    }

    private function reset(): void
    {
        self::getContainer()->get(MailboxAccess::class)->reset();
        self::getContainer()->get(SharedMailboxPreferences::class)->reset();
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function call(string $method, array $arguments): array
    {
        $response = self::getContainer()->get(JmapProcessor::class)->process(JmapRequest::fromArray([
            'using'       => [Capability::CORE, Capability::SHARED_MAILBOX],
            'methodCalls' => [[$method, $arguments, 'c']],
        ]), $this->member);

        /** @var array{0: string, 1: array<string, mixed>, 2: string} */
        return json_decode((string) json_encode($response->methodResponses[0]), true);
    }
}

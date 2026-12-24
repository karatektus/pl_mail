<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method;

use App\Jmap\Method\Mail\UnifiedInboxGetMethod;
use App\Jmap\Method\Mail\UnifiedInboxSetMethod;
use App\Tests\Jmap\JmapTestCase;

/**
 * UnifiedInbox/set (#1124): Settings → Inboxes for the apps.
 *
 * The claims: an inbox is made with its accounts, renamed, reordered and
 * removed as on the page (an account never placed counts as in the first,
 * and keeps that when added elsewhere); Other and other people's accounts
 * are refused in words.
 */
final class UnifiedInboxSetTest extends JmapTestCase
{
    public function testAnInboxIsMadeWithItsAccountsAndRemoved(): void
    {
        $second = (string) $this->secondAccount()->id;

        $result = $this->set(['create' => ['w' => ['name' => 'Work', 'icon' => 'no-such-icon', 'accountIds' => [$second]]]]);
        $id     = $result['created']['w']['id'];
        self::assertNotSame('no-such-icon', $result['created']['w']['icon'], 'stored as the tray, and reported');

        self::assertSame([$second], $this->inbox($id)['accountIds']);

        $this->set(['update' => [$id => ['name' => 'Office', 'accountIds' => []]]]);
        self::assertSame('Office', $this->inbox($id)['name']);
        self::assertSame([], $this->inbox($id)['accountIds']);
        self::assertContains($second, $this->get()['list'][0]['accountIds'], 'never placed before, so it kept the first inbox it was in by rule');

        $this->set(['update' => [$id => ['sortOrder' => 0]]]);
        self::assertSame($id, $this->get()['list'][0]['id'], 'first, as asked');

        self::assertSame([$id], $this->set(['destroy' => [$id]])['destroyed']);
        self::assertNull($this->inbox($id));
    }

    public function testOtherAndForeignAccountsAreRefusedInWords(): void
    {
        $other = $this->other()['id'];

        $refused = $this->set(['destroy' => [$other]]);
        self::assertSame('forbidden', $refused['notDestroyed'][$other]['type']);
        self::assertStringNotContainsString('settings.', $refused['notDestroyed'][$other]['description']);

        $first   = $this->get()['list'][0]['id'];
        $foreign = $this->set(['update' => [$first => ['accountIds' => ['999999']]]]);
        self::assertSame('invalidProperties', $foreign['notUpdated'][$first]['type']);

        self::assertSame('invalidProperties', $this->set(['create' => ['x' => ['name' => '']]])['notCreated']['x']['type']);
    }

    /**
     * @return array<string, mixed>
     */
    private function other(): array
    {
        foreach ($this->get()['list'] as $inbox) {
            if (true === $inbox['isOther']) {
                return $inbox;
            }
        }

        self::fail('No Other inbox.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function inbox(string $id): ?array
    {
        foreach ($this->get()['list'] as $inbox) {
            if ($inbox['id'] === $id) {
                return $inbox;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(): array
    {
        return self::getContainer()->get(UnifiedInboxGetMethod::class)->handle(['accountId' => $this->accountId(), 'ids' => null], $this->context());
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function set(array $arguments): array
    {
        return self::getContainer()->get(UnifiedInboxSetMethod::class)->handle(['accountId' => $this->accountId()] + $arguments, $this->context());
    }
}

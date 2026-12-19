<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method;

use App\Domain\Enum\Mail\MessageCategory;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\ResortMailboxMessage;
use App\Jmap\Method\Mail\InboxTabGetMethod;
use App\Jmap\Method\Mail\InboxTabSetMethod;
use App\Tests\Jmap\JmapTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * InboxTab/set (#1124): Settings → Categories for the apps.
 *
 * The claims: a tab of one's own is made, renamed and removed as on the page,
 * with the page's refusals in words; a built-in is switched as the page's
 * switch does, re-sort included; the order moves around Primary, which stays
 * first and on.
 */
final class InboxTabSetTest extends JmapTestCase
{
    public function testATabOfOnesOwnIsMadeRenamedAndRemoved(): void
    {
        $result = $this->set(['create' => ['t' => ['name' => 'Shipping'], 'empty' => ['name' => ' ']]]);
        $id     = $result['created']['t']['id'];

        self::assertStringStartsWith('c', $id);
        self::assertSame('invalidProperties', $result['notCreated']['empty']['type']);
        self::assertNotSame('', $result['notCreated']['empty']['description']);
        self::assertStringNotContainsString('settings.', $result['notCreated']['empty']['description'], 'a sentence, not a key');

        $this->set(['update' => [$id => ['name' => 'Parcels']]]);
        self::assertSame('Parcels', $this->tab($id)['name']);

        self::assertSame('invalidProperties', $this->set(['create' => ['dup' => ['name' => 'Parcels']]])['notCreated']['dup']['type'], 'taken');

        self::assertSame([$id], $this->set(['destroy' => [$id]])['destroyed']);
        self::assertNull($this->tab($id));
    }

    public function testABuiltInIsSwitchedAsThePagesSwitchDoes(): void
    {
        $this->set(['update' => ['social' => ['isEnabled' => false]]]);

        self::assertFalse($this->tab('social')['isEnabled']);
        $this->em->refresh($this->user);
        self::assertContains(MessageCategory::Social, $this->user->categorySorting->switchedOff());

        $transport = self::getContainer()->get('messenger.transport.maintenance');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertNotEmpty(array_filter($transport->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof ResortMailboxMessage));

        $refused = $this->set(['update' => ['primary' => ['isEnabled' => false], 'c999' => ['name' => 'x'], 'social' => ['name' => 'x']]]);
        self::assertSame('invalidProperties', $refused['notUpdated']['primary']['type']);
        self::assertSame('notFound', $refused['notUpdated']['c999']['type']);
        self::assertSame('invalidProperties', $refused['notUpdated']['social']['type'], 'a built-in is named by the app');
        self::assertSame('forbidden', $this->set(['destroy' => ['social']])['notDestroyed']['social']['type']);
    }

    public function testTheOrderMovesAroundPrimary(): void
    {
        $this->set(['update' => ['forums' => ['sortOrder' => 1]]]);

        $order = array_column($this->get()['list'], 'id');
        self::assertSame(['primary', 'forums'], array_slice($order, 0, 2));

        self::assertSame('invalidProperties', $this->set(['update' => ['primary' => ['sortOrder' => 3]]])['notUpdated']['primary']['type']);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function tab(string $id): ?array
    {
        foreach ($this->get()['list'] as $tab) {
            if ($tab['id'] === $id) {
                return $tab;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function get(): array
    {
        return self::getContainer()->get(InboxTabGetMethod::class)->handle(['accountId' => $this->accountId(), 'ids' => null], $this->context());
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function set(array $arguments): array
    {
        return self::getContainer()->get(InboxTabSetMethod::class)->handle(['accountId' => $this->accountId()] + $arguments, $this->context());
    }
}

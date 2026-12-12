<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Settings;

use App\Domain\Enum\Mail\SwipeAction;
use App\Entity\User\User;
use App\Jmap\Mapper\PreferencesMapper;
use App\Jmap\Method\Settings\PreferencesGetMethod;
use App\Jmap\Method\Settings\PreferencesSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;

/**
 * Preferences/get and /set (#1119): the rest of Settings for the apps.
 *
 * The claims: every property is spelled out, a set is what the web then reads
 * through the same User properties, a value out of range is refused by name
 * with nothing in that patch applied (not clamped), what the server changed
 * is reported back, and the object is the user's, not an account's.
 */
final class PreferencesMethodTest extends JmapTestCase
{
    public function testEveryPropertyIsSpelledOut(): void
    {
        $object = $this->get()['list'][0];

        self::assertSame(['id', ...PreferencesMapper::PROPERTIES], array_keys($this->sorted($object)));
        self::assertTrue($object['conversationView']);
        self::assertContains($object['swipeLeft'], array_map(static fn (SwipeAction $action): string => $action->value, SwipeAction::cases()));
    }

    public function testASetIsWhatTheWebThenReads(): void
    {
        $result = $this->set([
            'firstName'        => '  Ada ',
            'jobTitle'         => '',
            'timeZone'         => 'Europe/Berlin',
            'locale'           => 'de',
            'markReadAfter'    => null,
            'conversationView' => false,
            'newestFirst'      => true,
            'swipeLeft'        => 'trash',
            'pinDurationDays'  => 7,
            'signPlainMail'    => true,
        ]);

        self::assertSame(['firstName' => 'Ada', 'jobTitle' => null], $result['updated']['singleton'], 'what the server changed: the trimmed name, the emptied title');
        self::assertNotSame($result['oldState'], $result['newState']);

        $this->em->clear();
        $user = $this->em->find(User::class, $this->user->id);
        self::assertInstanceOf(User::class, $user);

        self::assertSame('Ada', $user->nameFirst);
        self::assertNull($user->jobTitle);
        self::assertSame('Europe/Berlin', $user->timezone);
        self::assertSame('de', $user->locale);
        self::assertNull($user->markReadAfter, 'never');
        self::assertFalse($user->conversationView);
        self::assertTrue($user->conversationNewestFirst);
        self::assertSame(SwipeAction::Trash, $user->swipeLeftAction);
        self::assertSame(7, $user->pinDurationDays);
        self::assertTrue($user->signPlainMail);
    }

    public function testAValueOutOfRangeIsRefusedWithNothingApplied(): void
    {
        foreach ([
            ['markReadAfter' => User::MARK_READ_MAX_SECONDS + 1],
            ['timeZone' => 'Mars/Olympus'],
            ['locale' => 'xx'],
            ['swipeRight' => 'explode'],
            ['firstName' => '   '],
            ['conversationView' => 'no'],
            ['pinDurationDays' => 0],
            ['nickname' => 'x'],
        ] as $bad) {
            $result = $this->set(['newestFirst' => true, ...$bad]);

            self::assertSame('invalidProperties', $result['notUpdated']['singleton']['type'], json_encode($bad, JSON_THROW_ON_ERROR));
            self::assertFalse($this->user->conversationNewestFirst, 'not half-applied');
        }
    }

    public function testANewSortingSourceReFilesTheMailbox(): void
    {
        $this->set(['inboxTabs' => false]);
        $transport = self::getContainer()->get('messenger.transport.maintenance');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport::class, $transport);
        $resorts = static fn (): int => count(array_filter($transport->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof \App\Infrastructure\Messaging\Message\ResortMailboxMessage));
        self::assertSame(0, $resorts(), 'showing tabs moves no mail');

        $this->set(['tabSortingOverridesProvider' => true]);
        self::assertSame(1, $resorts());
        self::assertTrue($this->get()['list'][0]['tabSortingOverridesProvider']);
        self::assertFalse($this->get()['list'][0]['inboxTabs']);
    }

    public function testItIsTheUsersNotAnAccounts(): void
    {
        $this->expectException(MethodException::class);

        self::getContainer()->get(PreferencesGetMethod::class)->handle(['accountId' => $this->accountId()], $this->context());
    }

    public function testTheSessionAdvertisesTheRangesAtTheTopLevelOnly(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertContains(Capability::PREFERENCES, Capability::SUPPORTED);
        self::assertContains('trash', $session['capabilities'][Capability::PREFERENCES]['swipeActions']);
        self::assertSame(User::MARK_READ_MAX_SECONDS, $session['capabilities'][Capability::PREFERENCES]['markReadMaxSeconds']);

        foreach ($session['accounts'] as $account) {
            self::assertArrayNotHasKey(Capability::PREFERENCES, $account['accountCapabilities']);
        }
    }

    /**
     * @param array<string,mixed> $object
     *
     * @return array<string,mixed>
     */
    private function sorted(array $object): array
    {
        $order = array_flip(['id', ...PreferencesMapper::PROPERTIES]);
        uksort($object, static fn (string $a, string $b): int => $order[$a] <=> $order[$b]);

        return $object;
    }

    /** @return array<string,mixed> */
    private function get(): array
    {
        return self::getContainer()->get(PreferencesGetMethod::class)->handle(['ids' => null], $this->context());
    }

    /**
     * @param array<string,mixed> $patch
     *
     * @return array<string,mixed>
     */
    private function set(array $patch): array
    {
        return self::getContainer()->get(PreferencesSetMethod::class)->handle(
            ['update' => ['singleton' => $patch]],
            $this->context(),
        );
    }
}

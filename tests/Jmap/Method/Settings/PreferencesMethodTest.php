<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Settings;

use App\Domain\Enum\Calendar\CalendarRole;
use App\Domain\Enum\Mail\SwipeAction;
use App\Entity\Calendar\Calendar;
use App\Entity\Calendar\CalendarEvent;
use App\Entity\User\User;
use App\Jmap\Mapper\PreferencesMapper;
use App\Jmap\Method\Settings\PreferencesGetMethod;
use App\Jmap\Method\Settings\PreferencesSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Service\Calendar\CalendarEventWriter;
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
            'archiveMarksRead' => true,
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
        self::assertTrue($user->archiveMarksRead);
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

    /**
     * Where plMail opens (#1403): the web's value, set from an app, and a
     * value that is no place refused rather than read as the Inbox.
     */
    public function testTheStartMailboxIsTheWebsChoiceAndNonsenseIsRefused(): void
    {
        self::assertSame('inbox', $this->get()['list'][0]['startMailbox'], 'nothing chosen is the Inbox');

        $this->set(['startMailbox' => 'label:Clients/Acme']);
        self::assertSame('label:Clients/Acme', $this->user->startMailbox->value());

        foreach (['inbox:', 'inbox:abc', 'label:  ', 'somewhere', 7] as $bad) {
            $result = $this->set(['startMailbox' => $bad]);

            self::assertSame('invalidProperties', $result['notUpdated']['singleton']['type'], json_encode($bad, JSON_THROW_ON_ERROR));
        }

        self::assertSame('label:Clients/Acme', $this->user->startMailbox->value(), 'the refused values changed nothing');

        $this->set(['startMailbox' => 'inbox']);
        self::assertNull($this->user->getSetting(User::SETTING_START_MAILBOX), 'the Inbox is stored as nothing');
    }

    public function testTheAssistantsSettingsAreThePagesWithItsRefusals(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM ai_settings');
        $settings                        = new \App\Entity\Ai\AiSettings();
        $settings->isEnabled             = true;
        $settings->baseUrl               = 'http://model-host.invalid:11434';
        $settings->chatModel             = 'llama3.1:8b';
        $settings->embeddingModel        = 'nomic-embed-text';
        $settings->searchEnabled         = true;
        $settings->writingHelpEnabled    = true;
        $settings->summaryEnabled        = false;
        $this->em->persist($settings);
        $this->em->flush();

        $result = $this->set([
            'assistantFeatures'      => ['search' => false],
            'assistantAboutMe'       => '  I run a bakery.  ',
            'assistantReplyContext'  => 'thread',
            'assistantTranslateInto' => 'de',
        ]);
        self::assertSame(['assistantAboutMe' => 'I run a bakery.'], $result['updated']['singleton'], 'trimmed, and said so');

        $object = $this->get()['list'][0];
        self::assertFalse($object['assistantFeatures']['search']);
        self::assertTrue($object['assistantFeatures']['writing_help']);
        self::assertSame('thread', $object['assistantReplyContext']);
        self::assertSame('de', $object['assistantTranslateInto']);
        self::assertFalse($this->user->aiPreferences->allows(\App\Entity\Ai\AiFeature::Search), 'what the web reads');

        $refused = static fn (array $result): string => $result['notUpdated']['singleton']['type'] ?? 'accepted';
        self::assertSame('invalidProperties', $refused($this->set(['assistantFeatures' => ['summary' => true]])), 'not offered here');
        self::assertSame('invalidProperties', $refused($this->set(['assistantFeatures' => ['nonsense' => false]])));
        self::assertSame('invalidProperties', $refused($this->set(['assistantInstructions' => str_repeat('x', 601)])), 'refused, not cut');
        self::assertSame('invalidProperties', $refused($this->set(['assistantTranslateInto' => 'xx'])));

        $capability = self::getContainer()->get(SessionBuilder::class)->build($this->user)['capabilities'][Capability::PREFERENCES];
        self::assertContains('search', $capability['assistantFeatures']);
        self::assertNotContains('summary', $capability['assistantFeatures']);
        self::assertSame(['none', 'message', 'thread'], $capability['assistantReplyContexts']);
    }

    public function testTheListsLookAndComposingAreThePagesValues(): void
    {
        $result = $this->set([
            'messageList'        => ['preview' => 'none', 'avatars' => false],
            'forwardQuoteFolded' => false,
            'sendFeedback'       => 'hold',
        ]);
        self::assertNull($result['updated']['singleton'], 'stored as sent');

        $object = $this->get()['list'][0];
        self::assertSame('none', $object['messageList']['preview']);
        self::assertFalse($object['messageList']['avatars']);
        self::assertTrue($object['messageList']['tabUnreadCount'], 'untouched keys keep theirs');
        self::assertFalse($object['forwardQuoteFolded']);
        self::assertSame('hold', $object['sendFeedback']);
        self::assertSame('none', $this->user->messageList->preview->value, 'what the web reads');

        $refused = static fn (array $result): string => $result['notUpdated']['singleton']['type'] ?? 'accepted';
        self::assertSame('invalidProperties', $refused($this->set(['messageList' => ['preview' => 'seven']])));
        self::assertSame('invalidProperties', $refused($this->set(['messageList' => ['nonsense' => true]])));
        self::assertSame('invalidProperties', $refused($this->set(['sendFeedback' => 'later'])));

        $this->set(['forwardQuoteFolded' => true, 'sendFeedback' => 'optimistic']);
        self::assertTrue($this->get()['list'][0]['forwardQuoteFolded']);
        self::assertSame('optimistic', $this->get()['list'][0]['sendFeedback']);

        $capability = self::getContainer()->get(SessionBuilder::class)->build($this->user)['capabilities'][Capability::PREFERENCES];
        self::assertContains('none', $capability['messageList']['preview']);
        self::assertSame([true, false], $capability['messageList']['avatars']);
    }

    /**
     * The undo send time (#1228): what the web stores, read and written as
     * seconds, with only the offered choices accepted — an app that hands
     * back 45 is told so rather than finding the web showing ten.
     */
    public function testTheUndoSendTimeIsOneOfTheOfferedChoices(): void
    {
        self::assertSame(10, $this->get()['list'][0]['undoSendSeconds'], 'the default');

        $result = $this->set(['undoSendSeconds' => 0]);
        self::assertNull($result['updated']['singleton'], 'stored as sent');
        self::assertSame(0, $this->get()['list'][0]['undoSendSeconds']);
        self::assertSame(0, $this->user->undoSendSeconds, 'what the web reads');

        $refused = static fn (array $result): string => $result['notUpdated']['singleton']['type'] ?? 'accepted';
        self::assertSame('invalidProperties', $refused($this->set(['undoSendSeconds' => 45])));
        self::assertSame('invalidProperties', $refused($this->set(['undoSendSeconds' => '10'])));

        $capability = self::getContainer()->get(SessionBuilder::class)->build($this->user)['capabilities'][Capability::PREFERENCES];
        self::assertSame(User::UNDO_SEND_CHOICES, $capability['undoSendChoices']);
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

    /** An event with a time and no zone keeps its hour, not its instant (#1133). */
    public function testANewZoneTakesTheEventsWithNoZoneAlong(): void
    {
        $this->user->timezone = 'Europe/Berlin';

        $calendar       = new Calendar();
        $calendar->usr  = $this->user;
        $calendar->name = 'Follows its owner';
        $calendar->role = CalendarRole::Custom;
        $this->em->persist($calendar);

        $event      = new CalendarEvent();
        $event->uid = 'floating-preferences@example.test';
        $day        = new \DateTimeImmutable('monday next week')->format('Y-m-d');
        $start      = new \DateTimeImmutable($day.' 09:00', new \DateTimeZone('Europe/Berlin'));

        self::getContainer()->get(CalendarEventWriter::class)->write(
            event: $event,
            calendar: $calendar,
            user: $this->user,
            title: 'Water the plants',
            startsAt: $start,
            endsAt: $start->modify('+1 hour'),
            timeZone: null,
        );
        $this->em->flush();

        $this->set(['timeZone' => 'Asia/Tokyo']);

        self::assertSame(
            new \DateTimeImmutable($day.' 09:00', new \DateTimeZone('Asia/Tokyo'))->getTimestamp(),
            $event->startsAt?->getTimestamp(),
        );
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

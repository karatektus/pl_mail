<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Settings;

use App\Entity\User\User;
use App\Jmap\Method\Settings\UserSettingsGetMethod;
use App\Jmap\Method\Settings\UserSettingsSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Session\SessionBuilder;
use App\Service\Crypto\KeyFetcher;
use App\Service\Crypto\KeyServerLookup;
use App\Service\Crypto\PublicKeyReader;
use App\Service\Settings\Catalogue\SettingsCatalogue;
use App\Service\Settings\Catalogue\SettingType;
use App\Service\Settings\SettingsNavigation;
use App\Tests\Jmap\JmapTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * UserSettings/get and /set (#1030): the settings tree for the apps.
 *
 * The claims: every card of the web's tree is in the catalogue, as settings or
 * as a link, so a card the web gains cannot be missed; every label is a real
 * catalogue entry in every language; a value set here is what the web then
 * reads; a refusal is that row's alone, in the person's language; and the
 * Session names the server's version.
 */
final class UserSettingsMethodTest extends JmapTestCase
{
    public function testEveryCardOfTheWebIsInTheCatalogue(): void
    {
        $catalogue = self::getContainer()->get(SettingsCatalogue::class);
        $covered   = array_unique(array_map(static fn ($setting): string => $setting->card, array_values($catalogue->settings())));
        $missing   = [];

        foreach (self::getContainer()->get(SettingsNavigation::class)->areas() as $area) {
            foreach ($area->pages as $page) {
                foreach ($page->cards as $card) {
                    if (false === in_array($card->anchor, $covered, true)) {
                        $missing[] = $card->anchor;
                    }
                }
            }
        }

        self::assertSame([], $missing, 'Every web card needs catalogue settings or a link (SettingsDefinitions).');
    }

    public function testEveryTextIsInEveryLanguage(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(\Symfony\Component\Translation\TranslatorBagInterface::class, $translator);

        foreach (['en', 'de', 'fr', 'ja', 'ko', 'nl', 'pt_PT', 'pt_BR', 'ru', 'zh_CN', 'en_PI'] as $locale) {
            $messages = $translator->getCatalogue($locale);

            foreach (self::getContainer()->get(SettingsCatalogue::class)->settings() as $setting) {
                $keys = array_filter([$setting->labelKey, $setting->hintKey, $setting->unitKey, $setting->nullLabelKey]);

                foreach ($setting->options as $option) {
                    $keys[] = $option->labelKey;
                    $keys[] = $option->hintKey;
                }

                foreach (array_filter($keys) as $key) {
                    self::assertTrue($messages->has($key), sprintf('%s: "%s" (setting %s) is not translated.', $locale, $key, $setting->id));
                }
            }
        }
    }

    /**
     * A text with a placeholder needs its value from the catalogue, as the
     * web's card gives it one: the apps were sent "plMail also asks %servers%"
     * and "The language of plMail (%language%)" (#1282).
     */
    public function testNoTextReachesTheAppsWithAnUnfilledPlaceholder(): void
    {
        foreach (['en', 'de', 'fr', 'ja', 'ko', 'nl', 'pt_PT', 'pt_BR', 'ru', 'zh_CN', 'en_PI'] as $locale) {
            $this->user->locale = $locale;

            foreach ($this->get()['list'] as $setting) {
                foreach ([$setting, ...($setting['options'] ?? [])] as $described) {
                    foreach (['label', 'hint', 'nullLabel', 'disabledReason', 'unit'] as $field) {
                        self::assertDoesNotMatchRegularExpression('/%\w+%/', (string) ($described[$field] ?? ''), sprintf('%s: %s of %s', $locale, $field, $setting['id']));
                    }
                }
            }
        }
    }

    public function testTheKeyServersHintNamesTheServers(): void
    {
        $setting = $this->get(['lookUpKeyServers'])['list'][0];

        self::assertTrue($setting['visible']);
        self::assertStringContainsString('keys.openpgp.org', $setting['hint']);
    }

    /** With no key servers the web has no switch; the apps draw none either. */
    public function testTheKeyServersSwitchIsHiddenWithoutKeyServers(): void
    {
        self::getContainer()->set(KeyServerLookup::class, new KeyServerLookup(
            new KeyFetcher(new MockHttpClient(), new ArrayAdapter(), new RateLimiterFactory(['id' => 'wkd_lookup', 'policy' => 'no_limit'], new InMemoryStorage()), new NullLogger()),
            new PublicKeyReader(),
            [],
            '',
            new NullLogger(),
        ));

        $setting = $this->get(['lookUpKeyServers'])['list'][0];

        self::assertFalse($setting['visible']);
        self::assertNull($setting['hint'], 'no server to name');
    }

    public function testASettingIsDescribedForDrawing(): void
    {
        $result = $this->get(['markReadAfter', 'messageList.preview', 'filters', 'nope']);
        [$markRead, $preview, $filters] = $result['list'];

        self::assertSame(['nope'], $result['notFound']);
        self::assertSame('number', $markRead['type']);
        self::assertSame('reading_writing', $markRead['area']);
        self::assertSame('reading', $markRead['page']);
        self::assertSame('card-mark-read', $markRead['card']);
        self::assertSame('Mark as read', $markRead['label']);
        self::assertSame(0, $markRead['default']);
        self::assertSame('Never', $markRead['nullLabel']);
        self::assertSame(User::MARK_READ_MAX_SECONDS, $markRead['max']);
        self::assertStringContainsString('/settings/reading#card-mark-read', $markRead['url']);

        self::assertSame('choice', $preview['type']);
        self::assertSame(['none', 'inline', 'one', 'two'], array_column($preview['options'], 'value'));

        self::assertSame('link', $filters['type']);
        self::assertSame('filters', $filters['screen']);
        self::assertArrayNotHasKey('value', $filters);

        self::assertNotEmpty($result['tree']);
        self::assertSame('account', $result['tree'][0]['id']);
    }

    public function testTheTextIsInThePersonsLanguage(): void
    {
        $this->user->locale = 'de';
        $this->em->flush();

        $label = $this->get(['markReadAfter'])['list'][0]['label'];
        $expected = self::getContainer()->get(TranslatorInterface::class)->trans('settings.mark_read.label', [], null, 'de');

        self::assertSame($expected, $label);
        self::assertNotSame('Mark as read', $label);
    }

    /**
     * The cards that stay links (#1132): each needs a screen of its own — an
     * editor, a list, a sign-in or upload flow, or a preview with nothing to
     * set. A card turned into a link must be added here with that reason.
     */
    public function testOnlyCardsThatNeedAScreenOfTheirOwnAreLinks(): void
    {
        $links = [];

        foreach (self::getContainer()->get(SettingsCatalogue::class)->settings() as $setting) {
            if (SettingType::Link === $setting->type) {
                $links[] = $setting->card;
            }
        }

        $allowed = [
            'card-profile', 'card-handwriting', 'card-password', 'card-two-factor', 'card-app-passwords', 'card-app-setup',
            'card-encryption-status', 'card-encryption-keys', 'card-smime', 'card-contact-keys', 'card-decrypted-mail', 'card-wkd',
            'card-logo', 'card-custom-css', 'card-shortcuts', 'card-notifications', 'card-notification-rules', 'card-tab-icon', 'card-whats-new',
            'card-accounts', 'card-shared-mailboxes', 'card-aliases', 'card-health', 'card-unified-inboxes', 'card-start-mailbox', 'card-list-preview',
            'card-inbox-tabs', 'card-labels', 'card-filters', 'card-search-scope', 'card-images', 'card-as-sent', 'card-read-receipts',
            'card-signature', 'card-templates', 'card-calendars', 'card-sharing', 'card-contacts', 'card-insights', 'card-integrations',
        ];

        self::assertSame([], array_values(array_diff(array_unique($links), $allowed)), 'A card that is a link without needing a screen of its own.');
    }

    public function testAppearanceTheClockTheSidebarAndPicturesAreSetInPlace(): void
    {
        $result = $this->set([
            'theme'                 => 'nord',
            'accent'                => '#336699',
            'paneAlpha'             => 0.5,
            'listDensity'           => 'compact',
            'clock'                 => '24',
            'clockPlacement'        => 'brand',
            'sidebarMore.spam'      => false,
            'alwaysShowImages'      => true,
            'notifySkipRead'        => true,
            'senderPicture.website' => false,
            'autoAdvance'           => 'next',
        ]);

        self::assertEquals(new \stdClass(), $result['notUpdated'], 'nothing refused');

        $this->em->clear();
        $user = $this->em->find(User::class, $this->user->id);
        self::assertInstanceOf(User::class, $user);
        self::assertSame('nord', $user->appearance->theme->value);
        self::assertSame('#336699', $user->appearance->accent);
        self::assertSame(0.5, $user->appearance->paneAlpha);
        self::assertSame('compact', $user->appearance->listDensity?->value);
        self::assertSame('24', $user->getSetting(User::SETTING_CLOCK));
        self::assertSame('brand', $user->clockPlacement->value);
        self::assertNotContains(\App\Domain\Enum\Mail\SidebarRow::Spam, $user->sidebarMoreRows);
        self::assertTrue($user->alwaysShowImages);
        self::assertTrue($user->notifySkipsRead);
        self::assertFalse($user->allowsSenderPicture(\App\Domain\Enum\Mail\SenderPictureKind::Website));
        self::assertSame(\App\Domain\Enum\Mail\AutoAdvance::Next, $user->autoAdvance);

        $clock = $this->get(['clock'])['list'][0];
        self::assertSame('24', $clock['value']);
        self::assertTrue($clock['nullable'], '"follow your language" is a value of its own');
    }

    public function testWhatTheWebsControlsCannotSendIsRefused(): void
    {
        $result = $this->set([
            'theme'          => 'midnight-blue-ish',
            'accent'         => 'blue',
            'paneAlpha'      => 2.5,
            'paneBlur'       => 1.5,
            'clockPlacement' => 'sidebar',
            'sidebarMore.inbox' => true,
            'autoAdvance'    => 'sideways',
        ]);

        $translator = self::getContainer()->get(TranslatorInterface::class);

        self::assertSame($translator->trans('settings.catalogue.refused.choice', [], null, 'en'), $result['notUpdated']['theme']['description']);
        self::assertSame($translator->trans('settings.catalogue.refused.color', [], null, 'en'), $result['notUpdated']['accent']['description']);
        self::assertSame($translator->trans('settings.catalogue.refused.decimal', ['%min%' => '0.15', '%max%' => '1'], null, 'en'), $result['notUpdated']['paneAlpha']['description']);
        self::assertSame($translator->trans('settings.catalogue.refused.number', ['%min%' => '0', '%max%' => '60'], null, 'en'), $result['notUpdated']['paneBlur']['description'], 'the blur takes whole pixels');
        self::assertArrayHasKey('clockPlacement', $result['notUpdated'], 'the retired sidebar placement');
        self::assertArrayHasKey('sidebarMore.inbox', $result['notUpdated'], 'Inbox is pinned');
        self::assertArrayHasKey('autoAdvance', $result['notUpdated'], 'no such direction');
    }

    public function testAValueSetIsWhatTheWebThenReads(): void
    {
        $result = $this->set([
            'markReadAfter'       => 5,
            'firstName'           => '  Ada ',
            'messageList.preview' => 'two',
            'newestFirst'         => true,
        ]);

        self::assertSame(['firstName' => ['value' => 'Ada'], 'markReadAfter' => null, 'messageList.preview' => null, 'newestFirst' => null], $this->sortedKeys($result['updated']));
        self::assertNotSame($result['oldState'], $result['newState']);

        $this->em->clear();
        $user = $this->em->find(User::class, $this->user->id);
        self::assertInstanceOf(User::class, $user);
        self::assertSame(5, $user->markReadAfter);
        self::assertSame('Ada', $user->nameFirst);
        self::assertSame('two', $user->messageList->preview->value);
        self::assertTrue($user->conversationNewestFirst);
    }

    public function testARefusalIsThatRowsAloneInThePersonsLanguage(): void
    {
        $this->user->locale = 'de';
        $this->em->flush();

        $result = $this->set([
            'markReadAfter'       => User::MARK_READ_MAX_SECONDS + 1,
            'messageList.preview' => 'three',
            'firstName'           => '   ',
            'filters'             => true,
            'unknown.setting'     => 1,
            'newestFirst'         => true,
        ]);

        $translator = self::getContainer()->get(TranslatorInterface::class);

        self::assertSame(
            $translator->trans('settings.catalogue.refused.number', ['%min%' => '0', '%max%' => (string) User::MARK_READ_MAX_SECONDS], null, 'de'),
            $result['notUpdated']['markReadAfter']['description'],
        );
        self::assertSame($translator->trans('settings.catalogue.refused.choice', [], null, 'de'), $result['notUpdated']['messageList.preview']['description']);
        self::assertSame('invalidProperties', $result['notUpdated']['firstName']['type'], 'an empty name, refused by the web\'s own rule');
        self::assertSame($translator->trans('settings.catalogue.refused.link', [], null, 'de'), $result['notUpdated']['filters']['description']);
        self::assertSame('notFound', $result['notUpdated']['unknown.setting']['type']);
        self::assertSame(['newestFirst' => null], $result['updated'], 'the good row is still written');
        self::assertTrue($this->user->conversationNewestFirst);
    }

    public function testAnAssistantFeatureTheInstallationDoesNotOfferCannotBeSwitchedOn(): void
    {
        $search = $this->get(['assistantFeatures.search'])['list'][0];

        self::assertFalse($search['enabled'], 'no embedding model in the test installation');
        self::assertNotNull($search['disabledReason']);
        self::assertArrayHasKey('assistantFeatures.search', $this->set(['assistantFeatures.search' => true])['notUpdated']);
    }

    public function testTheSessionNamesTheServersVersion(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);
        $capability = $session['capabilities'][Capability::USER_SETTINGS] ?? null;

        self::assertIsArray($capability);
        self::assertIsString($capability['serverVersion']);
        self::assertSame(array_map(static fn (SettingType $type): string => $type->value, SettingType::cases()), $capability['types']);
    }

    /**
     * @param list<string>|null $ids
     *
     * @return array<string, mixed>
     */
    private function get(?array $ids = null): array
    {
        return self::getContainer()->get(UserSettingsGetMethod::class)->handle(['ids' => $ids], $this->context());
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function set(array $values): array
    {
        return self::getContainer()->get(UserSettingsSetMethod::class)->handle(
            ['update' => array_map(static fn (mixed $value): array => ['value' => $value], $values)],
            $this->context(),
        );
    }

    /**
     * @param array<string, mixed>|\stdClass $object
     *
     * @return array<string, mixed>
     */
    private function sortedKeys(array|\stdClass $object): array
    {
        $object = (array) $object;
        ksort($object);

        return $object;
    }
}

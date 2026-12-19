<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The keyboard shortcuts are on until somebody switches them off, and off is
 * the absence of the script (#36).
 *
 * What the keys do is a browser's to prove — tests/e2e/keyboard-shortcuts.spec.ts.
 * What is the server's is the part a key cannot be trusted with: whether the
 * controller is on the page at all. There is no flag for it to read and forget
 * to read; a person who switched the shortcuts off is served a <body> that has
 * nothing listening for them.
 */
final class KeyboardShortcutsTest extends WebTestCase
{
    private const string EMAIL = 'shortcuts-pref@plmail.test';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->em         = static::getContainer()->get(EntityManagerInterface::class);
        $this->connection = static::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();

        $user            = new User();
        $user->email     = self::EMAIL;
        $user->nameFirst = 'Short';
        $user->nameLast  = 'Cut';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheyAreOnForSomebodyWhoHasNeverBeenAsked(): void
    {
        self::assertTrue($this->reread()->keyboardShortcuts);
        self::assertNull($this->reread()->getSetting(User::SETTING_KEYBOARD_SHORTCUTS), 'on is the absent key, not a stored true');

        $body = $this->settings()->filter('body');

        self::assertStringContainsString('ui--shortcuts', (string) $body->attr('data-controller'));

        $go = json_decode((string) $body->attr('data-ui--shortcuts-go-value'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('/mail/inbox', $go['go_inbox']);
        self::assertSame('/mail/starred', $go['go_starred']);

        $keymap = json_decode((string) $body->attr('data-ui--shortcuts-keymap-value'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('archive', $keymap['e']);
        self::assertSame('go_inbox', $keymap['g i']);
        self::assertCount(1, $this->settings()->filter('[data-shortcut="help"]'));
    }

    public function testSwitchedOffNothingOnThePageListensForKeys(): void
    {
        $this->post(['enabled' => '0']);

        self::assertResponseRedirects();
        self::assertFalse($this->reread()->keyboardShortcuts);

        $page = $this->settings();

        self::assertStringNotContainsString('ui--shortcuts', (string) $page->filter('body')->attr('data-controller'));
        self::assertNull($page->filter('body')->attr('data-ui--shortcuts-go-value'));
        self::assertNull($page->filter('body')->attr('data-ui--shortcuts-keymap-value'));
        self::assertCount(0, $page->filter('[data-shortcut="help"]'));

        // And back on is back to the absent key.
        $this->post(['enabled' => '1']);

        self::assertTrue($this->reread()->keyboardShortcuts);
        self::assertNull($this->reread()->getSetting(User::SETTING_KEYBOARD_SHORTCUTS));
    }

    /**
     * The list bar offers the list of shortcuts, to somebody who has them.
     *
     * `?` opens it too, and a key nobody has told you about is not a way in.
     * Switched off the button goes with the keys: it would advertise ones that
     * do nothing.
     */
    public function testTheListBarShowsTheShortcutsButtonOnlyWhileTheyAreOn(): void
    {
        $button = fn (): Crawler => $this->client->request('GET', '/mail/inbox')->filter('[data-shortcuts-button]');

        self::assertCount(1, $button());
        self::assertSame('/shortcuts', $button()->attr('data-ui--modal-src-value'));

        $this->post(['enabled' => '0']);

        self::assertCount(0, $button());
    }

    /** A post that does not mention the switch does not move it. */
    public function testAPostWithoutTheFieldChangesNothing(): void
    {
        $this->post(['enabled' => '0']);
        $this->post([]);

        self::assertFalse($this->reread()->keyboardShortcuts);
    }

    public function testAPostWithoutATokenIsRefused(): void
    {
        $this->client->request('POST', '/settings/shortcuts', ['enabled' => '0']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reread()->keyboardShortcuts);
    }

    /**
     * The list is served to somebody who has them off as well — they are the
     * person deciding whether to switch them on — and says so.
     */
    public function testTheListIsServedEitherWay(): void
    {
        $list = $this->client->request('GET', '/shortcuts');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $list->filter('turbo-frame#modal [data-shortcuts-help]'));
        self::assertGreaterThan(25, $list->filter('[data-shortcuts-help] kbd')->count());
        self::assertStringNotContainsString('switched off', $list->text());
        // A missing translation renders as its own key.
        self::assertStringNotContainsString('shortcuts.keys.', $list->text());

        $this->post(['enabled' => '0']);

        self::assertStringContainsString('switched off', $this->client->request('GET', '/shortcuts')->text());
    }
    /**
     * A key chosen on the card is stored, handed to the page and listed by `?`
     * (#1146) — and "Archive and open the next one" on `n` leaves `e` alone.
     */
    public function testAChosenKeyReachesThePageAndTheList(): void
    {
        $this->postKey(['action' => 'archive_next', 'binding' => 'n']);

        self::assertResponseRedirects('/settings/layout?keys=1#card-shortcuts');
        self::assertSame(['archive_next' => 'n'], $this->reread()->getSetting(User::SETTING_KEYMAP));

        $keymap = json_decode((string) $this->settings()->filter('body')->attr('data-ui--shortcuts-keymap-value'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('archive_next', $keymap['n']);
        self::assertSame('archive', $keymap['e']);

        $row = $this->client->request('GET', '/shortcuts')->filter('[data-shortcut-row="archive_next"] kbd');

        self::assertSame('n', $row->text());
    }

    /** A key another action has is refused, naming it, and nothing moves. */
    public function testAKeyThatIsTakenIsRefusedWithASentence(): void
    {
        $this->postKey(['action' => 'archive_next', 'binding' => 'e']);
        $page = $this->client->followRedirect();

        self::assertNull($this->reread()->getSetting(User::SETTING_KEYMAP));
        self::assertStringContainsString('Archive already has that key', $page->text());

        $this->postKey(['action' => 'compose', 'binding' => 'g']);

        self::assertStringContainsString('get in the way of Go to the Inbox', $this->client->followRedirect()->text());
    }

    public function testNoKeyThenTheDefaultBackThenAllOfThem(): void
    {
        $this->postKey(['action' => 'undo', 'binding' => '']);
        self::assertSame(['undo' => null], $this->reread()->getSetting(User::SETTING_KEYMAP));
        self::assertSame('no key', $this->client->request('GET', '/shortcuts')->filter('[data-shortcut-row="undo"] dd')->text());

        $this->postKey(['action' => 'undo', 'reset' => '1']);
        self::assertNull($this->reread()->getSetting(User::SETTING_KEYMAP));

        $this->postKey(['action' => 'star', 'binding' => '8']);
        $this->postKey(['action' => 'pin', 'binding' => '9']);
        self::assertCount(2, (array) $this->reread()->getSetting(User::SETTING_KEYMAP));

        $token = (string) $this->settings()->filter('form[action="/settings/shortcuts/keys/reset"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/settings/shortcuts/keys/reset', ['_token' => $token]);

        self::assertNull($this->reread()->getSetting(User::SETTING_KEYMAP));
    }

    /**
     * The keys held with a modifier are on the keymap too (#1147): handed to
     * every page on <body data-chords>, chosen on the card, and drawn by `?`
     * with Mod spelt for both keyboards.
     */
    public function testAChordIsChosenAndReachesEveryPage(): void
    {
        $chords = json_decode((string) $this->settings()->filter('body')->attr('data-chords'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('send', $chords['Mod+Enter']);
        self::assertSame('workspace_1', $chords['Alt+1']);

        $this->postKey(['action' => 'send', 'binding' => 'mod+s']);

        self::assertSame(['send' => 'Mod+s'], $this->reread()->getSetting(User::SETTING_KEYMAP));

        $chords = json_decode((string) $this->settings()->filter('body')->attr('data-chords'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('send', $chords['Mod+s']);
        self::assertArrayNotHasKey('Mod+Enter', $chords);

        $help = $this->client->request('GET', '/shortcuts');

        self::assertSame('⌘/Ctrl s', $help->filter('[data-shortcut-row="send"] dd')->text());
        self::assertSame('Switch to workspace 3', $help->filter('[data-shortcut-row="workspace_3"] dt')->text());
    }

    /** A key the browser keeps for itself is refused with a sentence of its own. */
    public function testAKeyTheBrowserKeepsIsRefused(): void
    {
        $this->postKey(['action' => 'settings_palette', 'binding' => 'Mod+w']);

        self::assertNull($this->reread()->getSetting(User::SETTING_KEYMAP));
        self::assertStringContainsString('keeps that key for itself', $this->client->followRedirect()->text());

        $this->postKey(['action' => 'send', 'binding' => 'Alt+3']);

        self::assertStringContainsString('Switch to workspace 3 already has that key', $this->client->followRedirect()->text());
    }

    public function testAnUnknownActionIsNotFound(): void
    {
        $this->postKey(['action' => 'launch_rockets', 'binding' => 'x']);

        self::assertResponseStatusCodeSame(404);
    }

    /** Every action is on the card, with its field. */
    public function testTheCardListsEveryAction(): void
    {
        self::assertCount(count(\App\Domain\Enum\User\ShortcutAction::cases()), $this->settings()->filter('[data-shortcut-keys] [data-shortcut-action] input[name="binding"]'));
    }

    /** @param array<string, string> $fields */
    private function postKey(array $fields): void
    {
        $token = (string) $this->settings()
            ->filter('form[action="/settings/shortcuts/key"] input[name="_token"]')
            ->first()
            ->attr('value');

        $this->client->request('POST', '/settings/shortcuts/key', ['_token' => $token, ...$fields]);
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): void
    {
        $token = (string) $this->settings()
            ->filter('form[action="/settings/shortcuts"] input[name="_token"]')
            ->first()
            ->attr('value');

        $this->client->request('POST', '/settings/shortcuts', ['_token' => $token, ...$fields]);
    }

    private function settings(): Crawler
    {
        return $this->client->request('GET', '/settings/layout');
    }

    private function reread(): User
    {
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);

        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}

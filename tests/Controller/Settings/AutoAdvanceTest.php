<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Mail\AutoAdvance;
use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * What the reading pane shows after the open conversation leaves the list is
 * the list until somebody chooses otherwise (#856), and the choice reaches the
 * pane.
 *
 * Opening the next conversation is the browser's to prove —
 * tests/e2e/auto-advance.spec.ts. What is the server's is that the default
 * stores nothing, that a value the enum does not know is refused rather than
 * read as the default, and that the mailbox hands the pane what was chosen:
 * a stored choice the page never rendered would be a setting that does
 * nothing, with no error anywhere.
 */
final class AutoAdvanceTest extends WebTestCase
{
    private const string EMAIL = 'auto-advance-pref@plmail.test';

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
        $user->nameFirst = 'Auto';
        $user->nameLast  = 'Advance';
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

    public function testItIsTheListForSomebodyWhoHasNeverBeenAsked(): void
    {
        self::assertSame(AutoAdvance::List, $this->reread()->autoAdvance);
        self::assertNull($this->reread()->getSetting(User::SETTING_AUTO_ADVANCE), 'the default is the absent key');
        self::assertSame('list', $this->paneValue());
    }

    public function testAChoiceIsStoredAndReachesThePane(): void
    {
        $this->post(['autoAdvance' => 'next']);

        self::assertResponseRedirects('/settings/reading');
        self::assertSame(AutoAdvance::Next, $this->reread()->autoAdvance);
        self::assertSame('next', $this->paneValue());

        $this->post(['autoAdvance' => 'previous']);

        self::assertSame('previous', $this->paneValue());

        // And back to the list is back to the absent key.
        $this->post(['autoAdvance' => 'list']);

        self::assertSame(AutoAdvance::List, $this->reread()->autoAdvance);
        self::assertNull($this->reread()->getSetting(User::SETTING_AUTO_ADVANCE));
    }

    /** Refused, not read as the default: "back to the list" is a choice somebody makes. */
    public function testAChoiceTheEnumDoesNotKnowIsRefused(): void
    {
        $this->post(['autoAdvance' => 'next']);
        $this->post(['autoAdvance' => 'sideways']);

        self::assertResponseStatusCodeSame(404);
        self::assertSame(AutoAdvance::Next, $this->reread()->autoAdvance);
    }

    /** A post that does not mention the choice does not move it. */
    public function testAPostWithoutTheFieldChangesNothing(): void
    {
        $this->post(['autoAdvance' => 'previous']);
        $this->post([]);

        self::assertSame(AutoAdvance::Previous, $this->reread()->autoAdvance);
    }

    public function testAPostWithoutATokenIsRefused(): void
    {
        $this->client->request('POST', '/settings/auto-advance', ['autoAdvance' => 'next']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(AutoAdvance::List, $this->reread()->autoAdvance);
    }

    /** Whatever an older build or a restore left in the bag reads as the list. */
    public function testAnUnreadableStoredValueReadsAsTheList(): void
    {
        $user = $this->reread();
        $user->setSetting(User::SETTING_AUTO_ADVANCE, 42);
        $this->em->flush();

        self::assertSame(AutoAdvance::List, $this->reread()->autoAdvance);
    }

    public function testTheKeyIsArchivesOwnUntilSomebodyChoosesAnother(): void
    {
        $this->post(['autoAdvance' => 'next']);

        self::assertSame('e', $this->reread()->autoAdvanceKey);
        self::assertNull($this->reread()->getSetting(User::SETTING_AUTO_ADVANCE_KEY), 'the default is the absent key');

        $body = $this->mailbox()->filter('body');

        self::assertSame('true', $body->attr('data-mail--mail-pane-advance-buttons-value'));
        self::assertSame('e', $body->attr('data-ui--shortcuts-advance-key-value'));
    }

    public function testAKeyOfItsOwnTakesTheButtonsOffAndReachesTheShortcuts(): void
    {
        $this->post(['autoAdvance' => 'previous', 'autoAdvanceKey' => 'N']);

        self::assertResponseRedirects('/settings/reading');
        self::assertSame('n', $this->reread()->autoAdvanceKey, 'a letter is the key it sends without Shift');

        $body = $this->mailbox()->filter('body');

        self::assertSame('false', $body->attr('data-mail--mail-pane-advance-buttons-value'));
        self::assertSame('n', $body->attr('data-ui--shortcuts-advance-key-value'));
        self::assertStringContainsString(
            'Archive and open the previous conversation',
            $this->client->request('GET', '/shortcuts')->filter('[data-shortcuts-help]')->text(),
        );

        // Back to Archive's own key is back to the absent key and to the buttons.
        $this->post(['autoAdvanceKey' => 'e']);

        self::assertNull($this->reread()->getSetting(User::SETTING_AUTO_ADVANCE_KEY));
        self::assertSame('true', $this->mailbox()->filter('body')->attr('data-mail--mail-pane-advance-buttons-value'));
    }

    /** With nothing to advance to, the shortcuts are given no key and the list names none. */
    public function testOnTheListThereIsNoKey(): void
    {
        $this->post(['autoAdvance' => 'next', 'autoAdvanceKey' => 'n']);
        $this->post(['autoAdvance' => 'list']);

        self::assertNull($this->mailbox()->filter('body')->attr('data-ui--shortcuts-advance-key-value'));
        self::assertStringNotContainsString(
            'Archive and open the',
            $this->client->request('GET', '/shortcuts')->filter('[data-shortcuts-help]')->text(),
        );
    }

    /**
     * A shortcut already taken, or something that is not one key, is refused
     * with a word, and the whole post with it: the choice beside it stays.
     *
     * @return iterable<string, array{string}>
     */
    public static function refusedKeys(): iterable
    {
        yield 'pin'           => ['p'];
        yield 'next'          => ['j'];
        yield 'a sequence'    => ['g'];
        yield 'two letters'   => ['nn'];
        yield 'nothing'       => [''];
        yield 'not a letter'  => ['#'];
    }

    #[DataProvider('refusedKeys')]
    public function testAKeyThatCannotBeOneIsRefused(string $key): void
    {
        $this->post(['autoAdvance' => 'next', 'autoAdvanceKey' => 'n']);
        $this->post(['autoAdvance' => 'previous', 'autoAdvanceKey' => $key]);

        self::assertResponseRedirects('/settings/reading');
        self::assertSame('n', $this->reread()->autoAdvanceKey);
        self::assertSame(AutoAdvance::Next, $this->reread()->autoAdvance);

        $this->client->followRedirect();

        self::assertStringContainsString('That key cannot be used', (string) $this->client->getResponse()->getContent());
    }

    /** Every key the shortcuts answer is refused: the list in the enum covers the switch. */
    public function testEveryBuiltInSingleKeyIsTaken(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/assets/controllers/ui/shortcuts_controller.js');

        preg_match_all('/case "([a-z0-9])":/', $source, $cases);

        self::assertNotEmpty($cases[1], 'the switch was found');

        foreach ($cases[1] as $key) {
            if (AutoAdvance::DEFAULT_KEY === $key) {
                continue;
            }

            self::assertNull(AutoAdvance::keyFromInput($key), sprintf('"%s" is a shortcut already', $key));
        }

        foreach (['g', '*'] as $prefix) {
            self::assertStringContainsString(sprintf('"%s" === key', $prefix), $source, 'the sequences still start where the enum says');
        }
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): void
    {
        $token = (string) $this->client->request('GET', '/settings/reading')
            ->filter('form[action="/settings/auto-advance"] input[name="_token"]')
            ->first()
            ->attr('value');

        $this->client->request('POST', '/settings/auto-advance', ['_token' => $token, ...$fields]);
    }

    private function paneValue(): ?string
    {
        return $this->mailbox()->filter('body')->attr('data-mail--mail-pane-advance-value');
    }

    private function mailbox(): Crawler
    {
        return $this->client->request('GET', '/mail/inbox');
    }

    private function reread(): User
    {
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);

        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}

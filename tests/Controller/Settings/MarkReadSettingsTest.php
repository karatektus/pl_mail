<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Controller\Settings\MarkReadSettingsController;
use App\Entity\User\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Settings → Reading: when opening a message marks it read (#901).
 *
 * What the choice does to an open message is MarkReadDelayTest's. Here: that
 * at once is the default and the absent key, that picking the delay with no
 * number yet still does something, that the number is held inside its range
 * rather than refused, and that a post which names nothing moves nothing.
 */
final class MarkReadSettingsTest extends WebTestCase
{
    private const string EMAIL = 'mark-read-pref@plmail.test';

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
        $user->nameFirst = 'Mark';
        $user->nameLast  = 'Read';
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

    public function testAtOnceForSomebodyWhoHasNeverBeenAsked(): void
    {
        self::assertSame(0, $this->reread()->markReadAfter);

        $page = $this->client->request('GET', '/settings/reading');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('#card-mark-read'));
        self::assertSame('open', $page->filter('input[name="markRead"]:checked')->attr('value'));
        self::assertCount(0, $page->filter('input[name="seconds"]'), 'no number while there is no delay');
    }

    /** The number field only appears once the delay is chosen, so the choice alone has to give it one. */
    public function testChoosingTheDelayGivesItANumberOfItsOwn(): void
    {
        $this->post(['markRead' => 'delay']);

        self::assertResponseRedirects('/settings/reading#card-mark-read');
        self::assertSame(MarkReadSettingsController::DEFAULT_SECONDS, $this->reread()->markReadAfter);

        $page = $this->client->request('GET', '/settings/reading');

        self::assertSame('delay', $page->filter('input[name="markRead"]:checked')->attr('value'));
        self::assertSame((string) MarkReadSettingsController::DEFAULT_SECONDS, $page->filter('input[name="seconds"]')->attr('value'));
    }

    public function testTheNumberIsKeptAndChoosingTheDelayAgainKeepsIt(): void
    {
        $this->post(['markRead' => 'delay', 'seconds' => '12']);

        self::assertSame(12, $this->reread()->markReadAfter);

        // The segmented control posts without the number: it is not reset.
        $this->post(['markRead' => 'delay']);

        self::assertSame(12, $this->reread()->markReadAfter);
    }

    /** Held inside the range rather than refused: the card saves on change and has nowhere to show an error. */
    public function testTheNumberIsHeldInsideItsRange(): void
    {
        $this->post(['markRead' => 'delay', 'seconds' => '0']);

        self::assertSame(1, $this->reread()->markReadAfter, 'under one second is not "at once" by the back door');

        $this->post(['markRead' => 'delay', 'seconds' => '100000']);

        self::assertSame(User::MARK_READ_MAX_SECONDS, $this->reread()->markReadAfter);
    }

    public function testNeverAndBackToAtOnce(): void
    {
        $this->post(['markRead' => 'never']);

        self::assertNull($this->reread()->markReadAfter);
        self::assertSame('never', $this->reread()->getSetting(User::SETTING_MARK_READ));
        self::assertSame('never', $this->client->request('GET', '/settings/reading')->filter('input[name="markRead"]:checked')->attr('value'));

        // At once is the absent key again, not a stored zero.
        $this->post(['markRead' => 'open']);

        self::assertSame(0, $this->reread()->markReadAfter);
        self::assertNull($this->reread()->getSetting(User::SETTING_MARK_READ));
    }

    /** A post that does not name a choice, or names one that does not exist, does not move it. */
    public function testAPostWithoutAChoiceChangesNothing(): void
    {
        $this->post(['markRead' => 'never']);
        $this->post([]);
        $this->post(['markRead' => 'sometimes']);

        self::assertNull($this->reread()->markReadAfter);
    }

    public function testAPostWithoutATokenIsRefused(): void
    {
        $this->client->request('POST', '/settings/mark-read', ['markRead' => 'never']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->reread()->markReadAfter);
    }

    /** Two forms on one card: saving either leaves the other's choice alone. */
    public function testArchivingLeavesMailUnreadUntilAskedOtherwise(): void
    {
        $page = $this->client->request('GET', '/settings/reading');

        self::assertFalse($this->reread()->archiveMarksRead);
        self::assertSame('0', $page->filter('input[name="archiveMarksRead"]:checked')->attr('value'));

        $this->post(['markRead' => 'never']);
        $this->post(['archiveMarksRead' => '1']);

        self::assertTrue($this->reread()->archiveMarksRead);
        self::assertNull($this->reread()->markReadAfter, 'the other form was not posted');

        $this->post(['markRead' => 'open']);

        self::assertTrue($this->reread()->archiveMarksRead);

        $this->post(['archiveMarksRead' => '0']);

        self::assertNull($this->reread()->getSetting(User::SETTING_ARCHIVE_MARKS_READ), 'the default is the absent key');
    }

    /** @param array<string, string> $fields */
    private function post(array $fields): void
    {
        $page  = $this->client->request('GET', '/settings/reading');
        $token = (string) $page->filter('form[action="/settings/mark-read"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/settings/mark-read', $fields + ['_token' => $token]);
    }

    private function reread(): User
    {
        $this->em->clear();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}

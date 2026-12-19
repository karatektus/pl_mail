<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The Administration tree: its groups, the switches in their headings, and
 * what each switch changes on the page (#595).
 *
 * Skips itself without the seeded admin, as the admin tests next door do.
 */
final class AdminTreeTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';
    private const string TREE        = '#admin-tree';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        $container        = static::getContainer();
        $this->connection = $container->get(Connection::class);

        $admin = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (false === $admin instanceof User) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $this->client->loginUser($admin);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testWithBothSwitchesOffTheTreeListsAdminAndTwoHeadingsWithTheirSwitches(): void
    {
        $tree = $this->tree();

        self::assertCount(1, $tree->filter('a[href="/admin?section=users"]'));
        self::assertCount(0, $tree->filter('a[href="/admin?section=performance"]'), 'developer tools are hidden on a new install');
        self::assertCount(0, $tree->filter('a[href="/admin?section=reset"]'));

        $team = $tree->filter('#card-team-features');
        self::assertCount(1, $team);
        self::assertSame('false', $team->filter('button[role="switch"]')->attr('aria-checked'));
        self::assertStringContainsString('shared mailboxes', $team->text());

        $developer = $tree->filter('#card-developer-tools');
        self::assertSame('false', $developer->filter('button[role="switch"]')->attr('aria-checked'));
    }

    public function testAHiddenDeveloperPageOpensByItsAddressAndIsMarkedInTheTree(): void
    {
        $crawler = $this->client->request('GET', '/admin?section=performance');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#admin-performance'));
        self::assertSame('page', $crawler->filter(self::TREE . ' a[href="/admin?section=performance"]')->attr('aria-current'));
        self::assertCount(0, $crawler->filter(self::TREE . ' a[href="/admin?section=database"]'), 'only the open page, not its whole group');
    }

    public function testTurningDeveloperToolsOnListsThemAndReturnsToTheSameSection(): void
    {
        $this->flip('developer-tools', true, 'users');

        self::assertResponseRedirects('/admin?section=users');
        self::assertTrue((bool) $this->connection->fetchOne('SELECT developer_tools FROM instance_features'));

        $tree = $this->tree();
        self::assertCount(1, $tree->filter('a[href="/admin?section=performance"]'));
        self::assertCount(1, $tree->filter('a[href="/admin?section=reset"]'));
        self::assertSame('true', $tree->filter('#card-developer-tools button[role="switch"]')->attr('aria-checked'));
    }

    /**
     * Turning team features off pauses every share, so it asks first; turning
     * them on only adds, and does not.
     */
    public function testOnlyTurningTeamFeaturesOffAsksFirst(): void
    {
        $form = $this->tree()->filter('#card-team-features form');
        self::assertNull($form->attr('data-turbo-confirm'));

        $this->flip('team-features', true, 'system');
        self::assertTrue((bool) $this->connection->fetchOne('SELECT team_features FROM instance_features'));

        $form = $this->tree()->filter('#card-team-features form');
        self::assertStringContainsString('paused, not deleted', (string) $form->attr('data-turbo-confirm'));
        self::assertSame('0', $form->filter('input[name="on"]')->attr('value'));
    }

    public function testTheUsersPageOffersTeamFeaturesOnlyWhileTheyAreOff(): void
    {
        $offer = 'form[action="/admin/switches/team-features"]';

        $crawler = $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter($offer));

        $this->flip('team-features', true, 'users');

        $crawler = $this->client->request('GET', '/admin/users');
        self::assertCount(0, $crawler->filter($offer));
    }

    public function testASwitchRefusesAPostWithoutAValidToken(): void
    {
        $this->client->request('POST', '/admin/switches/team-features', ['on' => '1', '_token' => 'nope']);

        self::assertNotSame(302, $this->client->getResponse()->getStatusCode());
        self::assertFalse($this->connection->fetchOne('SELECT team_features FROM instance_features'));
    }

    /**
     * ⌘K finds what the tree lists, by the same answer: the switches, and the
     * developer pages only once they are shown. Somebody who is not an
     * administrator finds none of it.
     */
    public function testCommandKFindsWhatTheTreeListsAndOnlyForAnAdministrator(): void
    {
        $byUrl = $this->searchIndex();

        self::assertArrayHasKey('/admin?section=users', $byUrl);
        self::assertStringContainsString('invite', $byUrl['/admin?section=users']['terms']);
        self::assertArrayHasKey('/admin#card-team-features', $byUrl);
        self::assertStringContainsString('shared mailboxes', $byUrl['/admin#card-team-features']['terms']);
        self::assertArrayNotHasKey('/admin?section=logs', $byUrl, 'hidden developer tools are not offered');

        $this->flip('developer-tools', true, 'system');
        self::assertArrayHasKey('/admin?section=logs', $this->searchIndex());

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'e2e@plmail.test']);

        if (false === $user instanceof User) {
            self::markTestSkipped('run `app:test:seed-user` first');
        }

        $this->client->loginUser($user);

        self::assertSame([], array_filter(array_keys($this->searchIndex()), static fn (string $url): bool => str_starts_with($url, '/admin')));
    }

    /**
     * @return array<string, array{title: string, crumb: string, url: string, terms: string, page: bool}>
     */
    private function searchIndex(): array
    {
        $this->client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'en');
        $this->client->request('GET', '/settings/search');

        self::assertResponseIsSuccessful();

        /** @var array{entries: list<array{title: string, crumb: string, url: string, terms: string, page: bool}>} $body */
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return array_column($body['entries'], null, 'url');
    }

    private function tree(): Crawler
    {
        $crawler = $this->client->request('GET', '/admin');

        self::assertResponseIsSuccessful();

        return $crawler->filter(self::TREE);
    }

    /**
     * Posted with the token off the rendered switch, the one a browser would
     * send.
     */
    private function flip(string $switch, bool $on, string $section): void
    {
        $token = (string) $this->tree()
            ->filter(sprintf('#card-%s form input[name="_token"]', $switch))
            ->attr('value');

        $this->client->request('POST', sprintf('/admin/switches/%s', $switch), [
            '_token'  => $token,
            'on'      => $on ? '1' : '0',
            'section' => $section,
        ]);
    }
}

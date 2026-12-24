<?php

declare(strict_types=1);

namespace App\Tests\Controller\Insight;

use App\Domain\DTO\Layout\Workspaces;
use App\Domain\Enum\Insight\InsightKind;
use App\Entity\Insight\MailInsight;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Insight\InsightPane;
use App\Service\Mail\UnifiedInboxes;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Happening soon, the insights pane, as MARKUP: what `insight/_pane.html.twig`
 * draws for a set of rows, what it draws for none, and the pane the mailbox
 * layout leaves for it.
 *
 * Pinned as requests rather than as a Twig render, for the reason
 * RadarPanelTest gives: what matters is what a browser receives. Everything is
 * selected by the data attributes the template stamps — `data-insight-pane`,
 * `data-insight-card`, `data-insight-kind` — and never by a translated string,
 * because the catalogues belong to another workstream and a test that grepped
 * for "Happening soon" would fail in German for reasons no assertion states.
 *
 * The claim worth the most here is the SECOND one. An empty pane must say it
 * is empty (`data-insight-count="0"`) and draw no rows, because that is what
 * folds it away in a workspace, and it is the case that happens to most people
 * on most days. That is the deal InsightPane's class doc trades on.
 *
 * The mailbox page is checked for the PANE and against the CARDS: the rows
 * arrive in their own request, so they are not in the page's own HTML, and
 * the pane starts out folded until they do.
 *
 * Fixtures follow RadarPanelTest exactly — a fresh user inside a transaction
 * that is never committed — rather than borrowing the seeded e2e user, whose
 * mailbox this suite would then have to leave as it found it.
 */
final class InsightPaneRenderTest extends WebTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $user;
    private Account $account;
    private DateTimeImmutable $now;

    protected function tearDown(): void
    {
        if (true === isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheStripDrawsARowPerInsight(): void
    {
        $client = $this->signIn();

        $this->parcel();
        $this->ticket();

        $crawler = $client->request('GET', '/insights/pane');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#insight_pane'));
        self::assertCount(1, $crawler->filter('[data-insight-pane]'));
        self::assertCount(2, $crawler->filter('[data-insight-card]'));

        // The dated row: kind, status tone and the tracking link with the
        // attributes that make it safe to open.
        $parcel = $crawler->filter('[data-insight-card][data-insight-kind="parcel"]');
        self::assertCount(1, $parcel);
        self::assertCount(1, $parcel->filter('[data-insight-status="in_transit"]'));

        $track = $parcel->filter('a[data-insight-track]');
        self::assertCount(1, $track);
        self::assertSame('https://tracking.example.test/PKG-1', $track->attr('href'));
        self::assertSame('_blank', $track->attr('target'));
        self::assertStringContainsString('noopener', (string) $track->attr('rel'));

        // A row with no tracking page falls through to its `url` instead, and
        // gets the quieter of the two buttons — never both.
        $ticket = $crawler->filter('[data-insight-card][data-insight-kind="ticket"]');
        self::assertCount(1, $ticket);
        self::assertCount(0, $ticket->filter('a[data-insight-track]'));
        self::assertSame(
            'https://tickets.example.test/T-9',
            $ticket->filter('a[data-insight-open-url]')->attr('href'),
        );

        // Every row carries its own dismissal, pointed at the per-insight
        // endpoint — the strip's own ✕ is a different scope and a different
        // route, and both are on the page exactly once each.
        self::assertCount(2, $crawler->filter('[data-insight-card] [data-insight-dismiss]'));
        self::assertCount(1, $crawler->filter('[data-insight-pane-dismiss]'));
    }

    /** A login code has no page to open: its one button copies it. */
    public function testALoginCodesRowOffersTheCodeToCopy(): void
    {
        $client = $this->signIn();

        $this->insight($this->account, InsightKind::Otp, 'Example Shop · 481920', $this->now->modify('+20 minutes'), ['code' => '481920']);
        $this->parcel();

        $crawler = $client->request('GET', '/insights/pane');

        $copy = $crawler->filter('button[data-insight-copy]');
        self::assertCount(1, $copy, 'only the login code has something to copy');
        self::assertSame('otp', $copy->closest('[data-insight-card]')?->attr('data-insight-kind'));
        self::assertSame('481920', $copy->filter('[data-ui--clipboard-target="source"]')->text());
    }

    /**
     * Nothing to say: no rows, nothing to wave away, and a count of nought,
     * which is what insight--pane folds the pane on. The header and the quiet
     * empty state are there for the few places a pane shows whatever it holds
     * (edit mode, full width, a workspace of nothing else), and the pane menu
     * with them, so it can still be moved or closed there.
     */
    public function testAnEmptyPaneSaysSoAndDrawsNoRows(): void
    {
        $client = $this->signIn();

        $crawler = $client->request('GET', '/insights/pane');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#insight_pane'), 'the frame must come back even when empty');
        self::assertCount(1, $crawler->filter('[data-insight-count="0"]'));
        self::assertCount(0, $crawler->filter('[data-insight-pane]'), 'an empty pane drew rows');
        self::assertCount(0, $crawler->filter('[data-insight-card]'));
        self::assertCount(0, $crawler->filter('[data-insight-pane-dismiss]'));
        self::assertCount(1, $crawler->filter('[data-insight-empty]'));
        self::assertCount(1, $crawler->filter('[data-pane-menu-button]'));
    }

    /**
     * The line a minimised pane's bar shows (#791): how many, and the first
     * of them by its title. Pinned by the title, which is fixture data, not
     * by the catalogue's words around it.
     */
    public function testThePaneCarriesTheSummaryItsBarShowsWhileMinimised(): void
    {
        $client = $this->signIn();
        $this->parcel();
        $this->ticket();

        $crawler = $client->request('GET', '/insights/pane');
        $summary = (string) $crawler->filter('[data-insight-count="2"]')->attr('data-pane-summary');

        self::assertStringContainsString('2', $summary);
        self::assertStringContainsString('DHL parcel from Zalando', $summary);
        self::assertStringNotContainsString("\n", $summary);
    }

    public function testAnEmptyPaneHasNoSummary(): void
    {
        $client = $this->signIn();

        $crawler = $client->request('GET', '/insights/pane');

        self::assertSame('', $crawler->filter('[data-insight-count="0"]')->attr('data-pane-summary'));
    }

    /** More than fits is not the template's problem, but nor may it draw more than it was given. */
    public function testTheStripDrawsNoMoreRowsThanItIsHanded(): void
    {
        $client = $this->signIn();

        for ($i = 0; $i < InsightPane::MAX_ROWS + 2; ++$i) {
            $this->insight(
                $this->account,
                InsightKind::Parcel,
                'Parcel ' . $i,
                $this->now->modify('+' . ($i + 1) . ' days'),
            );
        }

        $crawler = $client->request('GET', '/insights/pane');

        self::assertResponseIsSuccessful();
        self::assertCount(InsightPane::MAX_ROWS, $crawler->filter('[data-insight-card]'));
    }

    /**
     * The mailbox renders the pane, folded and without its rows: they arrive in
     * the frame's own request, so a mailbox load pays no query for them. A pane
     * of its own (#821's follow-up), not a band inside the mail list's: the
     * first workspace puts it above the list (WorkspaceStore::withInsights).
     */
    public function testTheMailboxCarriesThePaneAndNotItsRows(): void
    {
        $client = $this->signIn();

        $this->parcel();

        $crawler = $client->request('GET', '/mail/inbox');

        self::assertResponseIsSuccessful();

        $section = $crawler->filter('section[data-layout-pane="insights"]');
        $frame   = $section->filter('turbo-frame#insight_pane');

        self::assertCount(1, $section);
        self::assertCount(1, $frame);
        self::assertSame('/insights/pane', $frame->attr('src'));
        self::assertNull($frame->attr('loading'), 'a lazy frame in a folded pane is never in view, so it never loads');
        self::assertNotNull($section->attr('data-pane-empty'), 'the pane must start folded, or it flashes open on every load');
        self::assertCount(0, $crawler->filter('[data-insight-card]'), 'the mailbox rendered the rows inline');
        self::assertCount(0, $crawler->filter('[data-layout-pane="list"] turbo-frame#insight_pane'), 'the strip is back inside the list');

        // The controller is on the section, the one element every reload of
        // the frame keeps: on the rows, an empty pane had no controller, so
        // nothing heard `insights.changed`.
        self::assertSame('insight--pane', $section->attr('data-controller'));
        self::assertNotEmpty($section->attr('data-insight--pane-token-value'));
        self::assertNotEmpty($section->attr('data-insight--pane-pane-token-value'));
        self::assertSame('/insights/pane/dismiss', $section->attr('data-insight--pane-pane-url-value'));
    }

    /**
     * The fragment mounts no controller of its own. A second insight--pane
     * inside the frame would be a second listener for every `insights.changed`,
     * and the buttons' actions would reach it instead of the frame's, whose
     * values it does not have.
     */
    public function testTheFragmentMountsNoControllerOfItsOwn(): void
    {
        $client = $this->signIn();

        $this->parcel();

        $crawler = $client->request('GET', '/insights/pane');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-insight-card]'));
        self::assertCount(0, $crawler->filter('[data-controller~="insight--pane"]'));
    }

    /**
     * The pane shows the accounts of the workspace on screen (#826): a
     * workspace of one account group only that group's insights, one of
     * every account all of them. The same rule the mail list keeps to, from
     * the same place (WorkspaceScope).
     */
    public function testThePaneKeepsToTheActiveWorkspacesAccounts(): void
    {
        $client = $this->signIn();

        $home = $this->account;
        $work = $this->seedAccount($this->user);

        $this->insight($home, InsightKind::Parcel, 'Home parcel', $this->now->modify('+1 day'));
        $this->insight($work, InsightKind::Parcel, 'Work parcel', $this->now->modify('+2 days'));

        $inboxes = static::getContainer()->get(UnifiedInboxes::class);
        $group   = $inboxes->create($this->user, 'Work', 'inbox');
        $inboxes->assign($this->user, $work, $group);

        $titles = function (int $active) use ($client, $group): array {
            $this->user->setSetting(User::SETTING_WORKSPACES, ['v' => Workspaces::VERSION, 'workspaces' => [
                ['id' => 'all', 'name' => 'Everything', 'layout' => ['t' => 'pane', 'kind' => 'insights']],
                ['id' => 'work', 'name' => 'Work', 'layout' => ['t' => 'pane', 'kind' => 'insights'], 'groups' => [(int) $group->id]],
            ], 'active' => $active]);
            $this->em->flush();

            $crawler = $client->request('GET', '/insights/pane');
            self::assertResponseIsSuccessful();

            return $crawler->filter('[data-insight-card]')->each(static fn (Crawler $card): string => (string) $card->filter('p.font-semibold')->attr('title'));
        };

        self::assertSame(['Work parcel'], $titles(1));
        self::assertSame(['Home parcel', 'Work parcel'], $titles(0));
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    private function parcel(): MailInsight
    {
        return $this->insight(
            $this->account,
            InsightKind::Parcel,
            'DHL parcel from Zalando',
            $this->now->modify('+2 days')->setTime(9, 0),
            [
                'status'      => 'in_transit',
                'trackingUrl' => 'https://tracking.example.test/PKG-1',
            ],
        );
    }

    /**
     * The second shape of row: dated like the parcel, but with a `url` where
     * the parcel has a `trackingUrl`.
     *
     * Dated on purpose, and not a pull request. InsightPane hands the strip
     * `upcomingForUser`, which windows on happensAt and therefore never
     * carries the undated GitHub family at all — those belong to the radar
     * panel, and a fixture that put one here would be asserting against a
     * combination the strip cannot be given.
     */
    private function ticket(): MailInsight
    {
        return $this->insight(
            $this->account,
            InsightKind::Ticket,
            'Two seats, Thursday',
            $this->now->modify('+4 days')->setTime(19, 30),
            ['url' => 'https://tickets.example.test/T-9'],
        );
    }

    /** @param array<string, mixed> $payload */
    private function insight(
        Account $account,
        InsightKind $kind,
        string $title,
        ?DateTimeImmutable $happensAt,
        array $payload = [],
    ): MailInsight {
        $insight            = new MailInsight();
        $insight->account   = $account;
        $insight->kind      = $kind;
        $insight->title     = $title;
        $insight->payload   = $payload;
        $insight->happensAt = $happensAt;
        $insight->extractor = 'pane-test';
        $insight->dedupeKey = uniqid('pane-', true);

        $this->em->persist($insight);
        $this->em->flush();

        return $insight;
    }

    private function signIn(): KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->now        = new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // Never committed, so the suite leaves nothing behind and can be run
        // repeatedly against the same database.
        $this->connection->beginTransaction();

        $this->user    = $this->seedUser('insight-pane-');
        $this->account = $this->seedAccount($this->user);

        $client->loginUser($this->user);

        return $client;
    }

    private function seedUser(string $prefix): User
    {
        $user            = new User();
        $user->email     = $prefix . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Insight';
        $user->nameLast  = 'Pane';
        $user->roles     = ['ROLE_USER'];
        $user->password  = '$2y$04$abcdefghijklmnopqrstuvwxyz0123456789ABCDEFGHIJKLMNOP';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function seedAccount(User $user): Account
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'Insight pane fixture';
        $account->email          = uniqid('pane-', true) . '@example.test';
        $account->username       = uniqid('pane-', true);
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';
        $account->mailEnabled    = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }
}

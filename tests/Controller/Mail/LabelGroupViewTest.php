<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Label\Label;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Account;
use App\Entity\Mail\MessageThread;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A row of the merged label list, end to end (#1347): two mailboxes that each
 * own an "Invoices" show one row in LABELS, the row opens the invoices of
 * both, and its number counts both — in the first paint and in the counts
 * endpoint that patches it afterwards.
 *
 * This is the issue's complaint in reverse: once a mailbox owns its labels,
 * the person's own list used to be empty.
 */
final class LabelGroupViewTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private Account $shop;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->shop    = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->account->ownsLabels = true;
        $this->shop->ownsLabels    = true;
        $this->em->flush();

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTwoMailboxesInvoicesAreOneRowInLabels(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->invoice($this->shop, 'Shop invoice');

        $crawler = $this->client->request('GET', '/mail/inbox');

        self::assertResponseIsSuccessful();
        self::assertSame(['Invoices 2'], $this->rows($crawler), 'LABELS does not show one Invoices row counting both');
    }

    public function testTheRowOpensBothMailboxesInvoices(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->invoice($this->shop, 'Shop invoice');

        $crawler = $this->client->request('GET', '/mail/label/path/invoices');

        self::assertResponseIsSuccessful();
        $text = $crawler->filter('#inbox-list-frame')->text();
        self::assertStringContainsString('Gmail invoice', $text);
        self::assertStringContainsString('Shop invoice', $text);
    }

    public function testTheCountsEndpointPatchesTheRow(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->invoice($this->shop, 'Shop invoice');

        $this->client->request('GET', '/mail/sidebar/counts');

        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(2, $payload['labelgroup:invoices'] ?? null);
    }

    public function testAPathWithNoRowIsNotFound(): void
    {
        $this->client->request('GET', '/mail/label/path/Nowhere');

        self::assertResponseStatusCodeSame(404);
    }

    public function testTheRowDialogHidesTheRowForTheReaderAndSettingsGivesItBack(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->invoice($this->shop, 'Shop invoice');

        $crawler = $this->client->request('GET', '/labels/row?path=Invoices');
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form')->form(), ['label[hidden]' => '1']);
        self::assertResponseIsSuccessful();

        self::assertSame([], $this->rows($this->client->request('GET', '/mail/inbox')), 'the hidden row is still in LABELS');

        $labels = $this->em->getRepository(Label::class)->findBy(['name' => 'Invoices']);
        self::assertCount(2, $labels);

        foreach ($labels as $label) {
            self::assertTrue($label->isVisible, 'hiding the row hid a mailbox\'s label for everybody');
        }

        $settings = $this->client->request('GET', '/settings/labels');
        self::assertCount(1, $settings->filter('[data-label-hidden-row="invoices"]'));

        $this->client->submit($settings->filter('[data-label-hidden-row="invoices"] form')->form());
        self::assertResponseIsSuccessful();

        self::assertSame(['Invoices 2'], $this->rows($this->client->request('GET', '/mail/inbox')));
    }

    /**
     * A label's editor opened from the row's dialog offers the way back, and
     * keeps offering it after a rejected save. It names only its own
     * mailbox's places: the other mailbox's label is another label.
     */
    public function testTheEditorOpenedFromTheRowGoesBackToIt(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->invoice($this->shop, 'Shop invoice');

        $row  = $this->client->request('GET', '/labels/row?path=Invoices');
        $edit = $row->filter('a[href*="row=1"]');
        self::assertCount(2, $edit, 'each label of the row has an Edit link that says where it came from');

        $editor = $this->client->request('GET', (string) $edit->first()->attr('href'));
        self::assertResponseIsSuccessful();

        $back = $editor->filter('[data-modal-back]');
        self::assertCount(1, $back);
        self::assertSame('/labels/row?path=Invoices', $back->attr('href'));
        self::assertStringContainsString('row=1', (string) $editor->filter('form[name="label"]')->attr('action'));
        self::assertLessThanOrEqual(1, $editor->filter('[data-label-place]')->count(), 'the other mailbox\'s places were listed');
        self::assertStringContainsString('Labels with the same name in other mailboxes stay.', $editor->text(), 'the delete note still says every account');

        $alone = $this->client->request('GET', str_replace(['?row=1', '&row=1'], '', (string) $edit->first()->attr('href')));
        self::assertCount(0, $alone->filter('[data-modal-back]'), 'opened on its own, there is nothing to go back to');
    }

    public function testAColourOfTheReadersOwnIsTheRowsAndLeavesTheLabelsAlone(): void
    {
        $this->invoice($this->account, 'Gmail invoice');

        $crawler = $this->client->request('GET', '/labels/row?path=Invoices');
        $this->client->submit($crawler->filter('form')->form(), ['label[color]' => 'teal']);

        $crawler = $this->client->request('GET', '/mail/inbox');

        self::assertCount(1, $crawler->filter('#label-list .bg-teal-500, #label-list .text-teal-500'), 'the row does not wear the reader\'s colour');
        self::assertNull($this->em->getRepository(Label::class)->findOneBy(['name' => 'Invoices'])?->color);
    }

    public function testApartListsEachMailboxsRowWithItsName(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->invoice($this->shop, 'Shop invoice');

        $this->user->labelsApart = true;
        $this->em->flush();

        $crawler = $this->client->request('GET', '/mail/inbox');

        self::assertCount(2, $crawler->filter('#label-list .nav-item'));
        self::assertCount(2, $crawler->filter('#label-list [data-label-owner]'));
    }

    public function testThePencilOpensTheLabelAloneAndTheRowForSeveral(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->invoice($this->shop, 'Shop invoice');
        $this->invoice($this->account, 'Gmail receipt', 'Receipts');

        $crawler = $this->client->request('GET', '/mail/inbox');
        $pencil  = static fn (string $name): string => (string) $crawler
            ->filter('#label-list .nav-item')
            ->reduce(static fn (Crawler $row): bool => str_contains($row->text(), $name))
            ->filter('[data-controller="ui--modal"]')
            ->attr('data-ui--modal-src-value');

        self::assertMatchesRegularExpression('#/labels/\d+/edit$#', $pencil('Receipts'), 'a row of one label does not open that label');
        self::assertStringContainsString('/labels/row?path=Invoices', $pencil('Invoices'), 'a row of two labels does not open the row');
    }

    public function testLabellingMailWithAnotherMailboxsLabelPutsOnItsOwnMadeForIt(): void
    {
        $this->invoice($this->account, 'Gmail invoice');

        $mine          = $this->account;
        $this->account = $this->shop;
        $thread        = $this->thread('Shop order', unread: 1);
        $this->account = $mine;

        $gmails = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Invoices']);
        self::assertInstanceOf(Label::class, $gmails);

        $this->post(sprintf('/status/thread/%d/label', $thread->id), ['labelId' => $gmails->id, 'attach' => true]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $shops = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->shop->id, 'name' => 'Invoices']);

        self::assertInstanceOf(Label::class, $shops, 'no Invoices was made in the shop\'s mailbox');
        self::assertNotSame($gmails->id, $shops->id);

        $labelled = $this->em->find(MessageThread::class, $thread->id);
        self::assertInstanceOf(MessageThread::class, $labelled);
        self::assertSame([$shops->id], array_values(array_map(
            static fn (Label $label): ?int => $label->id,
            array_filter($labelled->labels->toArray(), static fn (Label $label): bool => null === $label->role),
        )));

        // And it is the same row, now counting the shop's mail too.
        self::assertSame(['Invoices 2'], $this->rows($this->client->request('GET', '/mail/inbox')));
    }

    public function testTakingARowsLabelOffTakesEachMailboxsOwnOff(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $shop   = $this->invoice($this->shop, 'Shop invoice');
        $gmails = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Invoices']);
        self::assertInstanceOf(Label::class, $gmails);

        $this->post(sprintf('/status/thread/%d/label', $shop->id), ['labelId' => $gmails->id, 'attach' => false]);
        self::assertResponseIsSuccessful();

        self::assertSame(['Invoices 1'], $this->rows($this->client->request('GET', '/mail/inbox')));
    }

    public function testMovingToARowAsksBeforeMakingAFolderOnAnImapMailbox(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $order   = $this->shopThread();
        $invoice = $this->gmailInvoices();

        $this->post('/status/bulk/move-to', ['ids' => [$order], 'labelId' => $invoice, 'scope' => 'inbox', 'value' => '']);
        self::assertResponseIsSuccessful();

        $stream = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('data-move-folders-ask', $stream, 'the move did not ask before making a folder');
        self::assertNull($this->shopInvoices(), 'a label was made before anybody said yes');

        preg_match('/data-ui--modal-src-value="([^"]+)"/', $stream, $src);
        $dialog = $this->client->request('GET', html_entity_decode($src[1] ?? ''));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $dialog->filter(sprintf('[data-move-folders-account="%d"]', $this->shop->id)));
    }

    public function testSaidNoTheImapMailboxsMailStaysWhereItIs(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $order   = $this->shopThread();
        $invoice = $this->gmailInvoices();

        $this->post('/status/bulk/move-to', ['ids' => [$order], 'labelId' => $invoice, 'scope' => 'inbox', 'value' => '', 'makeFolders' => false]);
        self::assertResponseIsSuccessful();

        self::assertStringNotContainsString('data-move-folders-ask', (string) $this->client->getResponse()->getContent());
        self::assertNull($this->shopInvoices());
    }

    public function testAGmailMailboxGetsTheLabelWithoutBeingAsked(): void
    {
        $this->invoice($this->account, 'Gmail invoice');
        $this->shop->authType      = 'oauth2';
        $this->shop->oauthProvider = 'google';
        $this->em->flush();

        $order   = $this->shopThread();
        $invoice = $this->gmailInvoices();

        $this->post('/status/bulk/move-to', ['ids' => [$order], 'labelId' => $invoice, 'scope' => 'inbox', 'value' => '']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('data-move-folders-ask', (string) $this->client->getResponse()->getContent());

        $made = $this->shopInvoices();
        self::assertInstanceOf(Label::class, $made, 'the Gmail mailbox was not given its own Invoices');

        $moved = $this->em->find(MessageThread::class, $order);
        self::assertInstanceOf(MessageThread::class, $moved);
        self::assertContains($made->id, array_map(static fn (Label $label): ?int => $label->id, $moved->labels->toArray()));
    }

    // ---------------------------------------------------------------- helpers

    /** A conversation in the shop's inbox, by id. */
    private function shopThread(): int
    {
        $mine          = $this->account;
        $this->account = $this->shop;
        $thread        = $this->thread('Shop order', unread: 1);
        $this->account = $mine;

        $thread->addLabel($this->inbox);

        foreach ($thread->messages as $message) {
            $message->addLabel($this->inbox);
        }

        $this->em->flush();

        return (int) $thread->id;
    }

    private function gmailInvoices(): int
    {
        return (int) $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Invoices'])?->id;
    }

    private function shopInvoices(): ?Label
    {
        $this->em->clear();

        return $this->em->getRepository(Label::class)->findOneBy(['account' => $this->shop->id, 'name' => 'Invoices']);
    }

    /** @param array<string, mixed> $body */
    private function post(string $url, array $body): void
    {
        $token = (string) $this->client->request('GET', '/mail/inbox')->filter('meta[name="csrf-token"]')->attr('content');

        $this->em->clear();

        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], (string) json_encode($body));
    }

    /** An unread conversation in a mailbox, wearing that mailbox's own label of that name. */
    private function invoice(Account $mailbox, string $subject, string $name = 'Invoices'): MessageThread
    {
        $label = $this->em->getRepository(Label::class)->findOneBy(['account' => $mailbox->id, 'name' => $name]);

        if (false === $label instanceof Label) {
            $label            = new Label();
            $label->owner     = $mailbox;
            $label->name      = $name;
            $label->isVisible = true;
            $this->em->persist($label);

            $binding          = new LabelBinding();
            $binding->label   = $label;
            $binding->account = $mailbox;
            $label->addBinding($binding);
            $this->em->persist($binding);
        }

        $mine          = $this->account;
        $this->account = $mailbox;
        $thread        = $this->thread($subject, unread: 1);
        $this->account = $mine;

        $thread->addLabel($label);

        foreach ($thread->messages as $message) {
            $message->addLabel($label);
        }

        $this->em->flush();

        return $thread;
    }

    /** @return list<string> the rows under LABELS, name and number */
    private function rows(Crawler $crawler): array
    {
        return $crawler->filter('#label-list .nav-item')->each(
            static fn (Crawler $row): string => trim((string) preg_replace('/\s+/', ' ', $row->text())),
        );
    }
}

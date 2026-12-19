<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\MessageThread;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\User\User;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A shared mailbox's custom tabs in the reader's unified inbox (#1096): its
 * mail wears its owner's tab, and the reader's strip shows that tab while it
 * holds mail — under the reader's own tab of the same name when they have
 * one. "Add to my tabs" makes one, so their own filters can file into it;
 * until then nothing of the reader's can be filed into the shared one.
 *
 * The fixture's user owns the shared mailbox; Robin reads it in their inbox.
 */
final class SharedMailboxTabsTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private Connection $connection;
    private User $reader;
    private InboxCategory $invoices;
    private MessageThread $shared;
    private MessageThread $own;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->beginTransaction();

        // The owner, their mailbox, and a conversation in their Invoices tab.
        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->invoices       = new InboxCategory();
        $this->invoices->usr  = $this->user;
        $this->invoices->name = 'Invoices';
        $this->em->persist($this->invoices);

        $this->shared               = $this->thread('Invoice 0042');
        $this->shared->userCategory = $this->invoices;

        // Robin: their own mailbox and mail, tabs on, and the shared mailbox
        // in their inbox.
        $this->reader                         = $this->seedUser();
        $this->reader->categorySorting->tabs  = true;
        $readerAccount                        = $this->seedAccountFor($this->reader);

        $this->user    = $this->reader;
        $this->account = $readerAccount;
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
        $this->own     = $this->thread('Lunch on Friday');

        $row            = AccountAccess::forUser($this->shared->account, $this->reader);
        $row->mailRight = MailRight::Read;
        $this->em->persist($row);

        $unified           = new UnifiedInbox($this->reader, 'Everything');
        $this->em->persist($unified);
        $placed            = new SharedMailboxPreference($this->shared->account, $this->reader);
        $placed->inbox     = $unified;
        $this->em->persist($placed);
        $this->em->flush();

        $this->client->loginUser($this->reader);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheSharedTabIsThereAndHoldsTheSharedMailboxesMail(): void
    {
        $page = $this->client->request('GET', '/mail/inbox');
        self::assertResponseIsSuccessful();

        $tab = $page->filter('[data-shared-tab]');
        self::assertCount(1, $tab);
        self::assertSame('c' . $this->invoices->id, $tab->attr('data-category-tab'));
        self::assertStringContainsString('Invoices', $tab->text());
        self::assertNull($tab->attr('data-dnd-category'), 'nothing of the reader\'s is dropped into it');
        self::assertStringNotContainsString('Invoice 0042', $page->filter('#inbox-list-frame')->text(), 'not in Primary');

        $list = $this->client->request('GET', '/mail/inbox?tab=c' . $this->invoices->id);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Invoice 0042', $list->filter('#inbox-list-frame')->text());
        self::assertStringNotContainsString('Lunch on Friday', $list->filter('#inbox-list-frame')->text());
    }

    public function testTheReadersOwnMailCannotBeFiledIntoIt(): void
    {
        $token = (string) $this->client->request('GET', '/mail/inbox')->filter('meta[name="csrf-token"]')->attr('content');

        $this->client->request('POST', '/status/bulk/category', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], (string) json_encode([
            'ids'      => [$this->own->id],
            'category' => 'c' . $this->invoices->id,
        ]));
        self::assertResponseStatusCodeSame(403);
    }

    public function testAddToMyTabsMakesOneOfTheReadersOwnThatHoldsBoth(): void
    {
        $page = $this->client->request('GET', '/mail/inbox');
        $form = $page->filter('[data-adopt-tab]')->closest('form')?->form();
        self::assertNotNull($form);

        $this->client->submit($form);
        self::assertResponseRedirects();

        $mine = $this->em->getRepository(InboxCategory::class)->findOneBy(['usr' => $this->reader->id, 'name' => 'Invoices']);
        self::assertInstanceOf(InboxCategory::class, $mine);
        self::assertStringContainsString('tab=c' . $mine->id, (string) $this->client->getResponse()->headers->get('Location'));

        // Counted under the reader's tab by its name: holding only the
        // shared mailbox's mail, it is on the strip all the same.
        $strip = $this->client->request('GET', '/mail/inbox');
        self::assertCount(1, $strip->filter(sprintf('[data-category-tab="c%d"]', $mine->id)));
        self::assertCount(0, $strip->filter('[data-shared-tab]'));

        $this->connection->executeStatement('UPDATE message_thread SET user_category_id = ? WHERE id = ?', [$mine->id, $this->own->id]);

        $list = $this->client->request('GET', '/mail/inbox?tab=c' . $mine->id);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $list->filter('[data-shared-tab]'), 'one tab of that name, the reader\'s');
        self::assertCount(1, $list->filter(sprintf('[data-category-tab="c%d"]', $mine->id)));
        self::assertStringContainsString('Invoice 0042', $list->filter('#inbox-list-frame')->text());
        self::assertStringContainsString('Lunch on Friday', $list->filter('#inbox-list-frame')->text());

        // The owner's key still opens it: a link from before is not dead.
        $old = $this->client->request('GET', '/mail/inbox?tab=c' . $this->invoices->id);
        self::assertStringContainsString('Invoice 0042', $old->filter('#inbox-list-frame')->text());
    }

    private function seedAccountFor(User $user): Account
    {
        $owner      = $this->user;
        $this->user = $user;

        try {
            return $this->seedAccount();
        } finally {
            $this->user = $owner;
        }
    }
}

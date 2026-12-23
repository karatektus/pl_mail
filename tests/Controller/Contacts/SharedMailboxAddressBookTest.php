<?php

declare(strict_types=1);

namespace App\Tests\Controller\Contacts;

use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\AddressBook\AddressBook;
use App\Entity\Contacts\Contact;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Repository\Contacts\Contact\ContactRepository;
use App\Service\System\InstanceSwitches;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Address books of shared mailboxes (#1027): Read opens the book's contacts
 * locked, Organize adds and edits them, and they stay the mailbox owner's;
 * the book is apart from the member's own and out of their All; a stranger
 * and team features off see nothing.
 */
final class SharedMailboxAddressBookTest extends WebTestCase
{
    private const string NAME = 'Courier Dispatch';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $connection;
    private User $owner;
    private Account $mailbox;
    private AddressBook $book;
    private Contact $contact;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->owner = $this->person('owner');

        $this->mailbox                 = new Account();
        $this->mailbox->usr            = $this->owner;
        $this->mailbox->name           = 'Support';
        $this->mailbox->email          = uniqid('support-', true) . '@example.test';
        $this->mailbox->username       = uniqid('support-', true);
        $this->mailbox->imapHost       = 'imap.example.test';
        $this->mailbox->imapPort       = 993;
        $this->mailbox->imapEncryption = 'ssl';
        $this->mailbox->authType       = 'password';
        $this->mailbox->mailEnabled    = true;
        $this->mailbox->managed        = true;
        $this->em->persist($this->mailbox);

        $this->book = new AddressBook($this->owner, $this->mailbox, 'contacts/default', 'Suppliers');
        $this->em->persist($this->book);

        $this->contact              = Contact::create($this->owner, self::NAME);
        $this->contact->addressBook = $this->book;
        $this->em->persist($this->contact);
        $this->em->flush();

        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAReadMemberOpensTheBookLockedAndChangesNothing(): void
    {
        $member = $this->person('reader');
        $this->share($member, MailRight::Read);
        $this->client->loginUser($member);

        // Offered apart, locked, and not part of All.
        $all = $this->client->request('GET', '/contacts');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $all->filter(sprintf('[data-contacts-shared-book="%d"] [data-contacts-shared-locked]', $this->book->id)));
        self::assertCount(0, $all->filter(sprintf('[data-contact-card="%d"]', $this->contact->id)));

        $book = $this->client->request('GET', '/contacts?book=' . $this->book->id);
        self::assertCount(1, $book->filter(sprintf('[data-contact-card="%d"]', $this->contact->id)));
        self::assertCount(1, $book->filter('[data-contacts-read-only]'));

        $show = $this->client->request('GET', sprintf('/contacts/%d', $this->contact->id));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $show->filter('[data-contact-shared="read"]'));
        self::assertCount(0, $show->filter(sprintf('a[href="/contacts/%d/edit"]', $this->contact->id)));

        $this->client->request('GET', sprintf('/contacts/%d/edit', $this->contact->id));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', sprintf('/contacts/%d', $this->contact->id), ['_token' => $this->token('contacts_update_' . $this->contact->id), 'displayName' => 'Renamed']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', sprintf('/contacts/%d/delete', $this->contact->id), ['_token' => $this->token('contacts_delete_' . $this->contact->id)]);
        self::assertResponseStatusCodeSame(403);

        // Nor is the book offered for a new contact, and a hand-made one is refused.
        $new = $this->client->request('GET', '/contacts/new');
        self::assertCount(0, $new->filter(sprintf('input[name="addressBook"][value="%d"], option[value="%d"]', $this->book->id, $this->book->id)));

        $this->client->request('POST', '/contacts', ['_token' => $this->token('contacts_create'), 'displayName' => 'Aimed at the mailbox', 'addressBook' => (string) $this->book->id]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnOrganizeMemberWritesContactsThatStayTheOwners(): void
    {
        $member = $this->person('organizer');
        $this->share($member, MailRight::Organize);
        $this->client->loginUser($member);

        $show = $this->client->request('GET', sprintf('/contacts/%d', $this->contact->id));
        self::assertCount(1, $show->filter('[data-contact-shared="edit"]'));
        self::assertCount(1, $show->filter(sprintf('a[href="/contacts/%d/edit"]', $this->contact->id)));

        $this->client->request('POST', sprintf('/contacts/%d', $this->contact->id), ['_token' => $this->token('contacts_update_' . $this->contact->id), 'displayName' => 'Courier Night Desk']);
        self::assertResponseRedirects();
        $this->em->clear();
        $saved = $this->contacts()->find($this->contact->id);
        self::assertSame('Courier Night Desk', $saved?->displayName);
        self::assertSame($this->owner->id, $saved->usr->id);

        // The book is a place for a new contact, which is the owner's like the rest.
        $new = $this->client->request('GET', '/contacts/new');
        self::assertCount(1, $new->filter(sprintf('input[name="addressBook"][value="%d"]', $this->book->id)));

        $this->client->request('POST', '/contacts', ['_token' => $this->token('contacts_create'), 'displayName' => 'Van Hire', 'addressBook' => (string) $this->book->id]);
        self::assertResponseRedirects();

        $added = $this->contacts()->findOneBy(['displayName' => 'Van Hire']);
        self::assertNotNull($added);
        self::assertSame($this->owner->id, $added->usr->id, 'the mailbox owner\'s, like every contact in the book');
        self::assertSame($this->book->id, $added->addressBook?->id);

        // And All stays theirs alone.
        $all = $this->client->request('GET', '/contacts');
        self::assertCount(0, $all->filter(sprintf('[data-contact-card="%d"]', $added->id)));
    }

    public function testAStrangerAndTeamFeaturesOffSeeNothing(): void
    {
        $this->client->loginUser($this->person('stranger'));

        $page = $this->client->request('GET', '/contacts?book=' . $this->book->id);
        self::assertCount(0, $page->filter(sprintf('[data-contact-card="%d"]', $this->contact->id)));
        self::assertCount(0, $page->filter('[data-contacts-shared-book]'));

        $this->client->request('GET', sprintf('/contacts/%d', $this->contact->id));
        self::assertResponseStatusCodeSame(404);

        $member = $this->person('paused');
        $this->share($member, MailRight::Organize);
        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(false);
        $this->client->loginUser($member);

        $this->client->request('GET', sprintf('/contacts/%d', $this->contact->id));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', sprintf('/contacts/%d', $this->contact->id), ['_token' => $this->token('contacts_update_' . $this->contact->id), 'displayName' => 'Renamed']);
        self::assertResponseStatusCodeSame(404);
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function contacts(): ContactRepository
    {
        return static::getContainer()->get(ContactRepository::class);
    }

    private function share(User $member, MailRight $mail): void
    {
        // Re-read: each request through the browser clears the entity manager.
        $mailbox = $this->em->find(Account::class, $this->mailbox->id);
        $member  = $this->em->find(User::class, $member->id);
        self::assertNotNull($mailbox);
        self::assertNotNull($member);

        $row            = AccountAccess::forUser($mailbox, $member);
        $row->mailRight = $mail;
        $row->sendRight = SendRight::None;

        $this->em->persist($row);
        $this->em->flush();
    }

    private function person(string $tag): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Contacts';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** A token in the session the browser carries, as the task test does it. */
    private function token(string $id): string
    {
        $this->client->request('GET', '/contacts');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $this->client->getRequest()->getSession()->save();
            $stack->pop();
        }
    }
}

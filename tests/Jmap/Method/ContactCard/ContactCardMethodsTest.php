<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\ContactCard;

use App\Entity\AddressBook\AddressBook;
use App\Entity\Contacts\Contact;
use App\Entity\Contacts\ContactAddress;
use App\Entity\Contacts\ContactEmail;
use App\Entity\Contacts\ContactPhone;
use App\Infrastructure\Event\Listener\ContactSyncTracker;
use App\Jmap\Account\Owner;
use App\Jmap\Contact\ContactCards;
use App\Jmap\Method\Contact\ContactDuplicatesMethod;
use App\Jmap\Method\Contact\ContactReferenceEmailsMethod;
use App\Jmap\Method\ContactCard\AddressBookGetMethod;
use App\Jmap\Method\ContactCard\ContactCardChangesMethod;
use App\Jmap\Method\ContactCard\ContactCardGetMethod;
use App\Jmap\Method\ContactCard\ContactCardQueryMethod;
use App\Jmap\Method\ContactCard\ContactCardSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\StateChangeBuilder;
use App\Jmap\Session\SessionBuilder;
use App\Service\AddressBook\Jmap\JsContactMapper;
use App\Service\Contacts\ContactManager;
use App\Tests\Jmap\JmapTestCase;
use App\Tests\Support\Contacts\ContactsKernelFixture;

/**
 * RFC 9610 on plMail's contacts: address books, cards, and what changed.
 *
 * What another JMAP client relies on — plMail's own JmapContactsDriver first,
 * syncing one plMail from another: a card written comes back as the contact it
 * was, a patch replaces only what it names, a binned contact is gone, and every
 * change, however it was made, is in ContactCard/changes.
 */
final class ContactCardMethodsTest extends JmapTestCase
{
    private const string PHOTO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private ContactsKernelFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixture = new ContactsKernelFixture($this->em, self::getContainer()->get(ContactSyncTracker::class));
    }

    /**
     * plMail's own book is in the local account, a mirrored one in its
     * connection's, and a mail account with no book offers no contacts
     * (pl_mail#923).
     */
    public function testEachBookIsServedFromTheAccountThatOwnsIt(): void
    {
        $shared  = $this->fixture->book($this->user, 'Shared', readOnly: true);
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertArrayHasKey(Capability::IETF_CONTACTS, $session['capabilities']);
        self::assertSame(Owner::LOCAL, $session['primaryAccounts'][Capability::IETF_CONTACTS]);
        self::assertArrayHasKey(Capability::IETF_CONTACTS, $session['accounts'][Owner::LOCAL]['accountCapabilities']);
        self::assertArrayHasKey(Capability::IETF_CONTACTS, $session['accounts'][$this->connectionOf($shared)]['accountCapabilities']);
        self::assertArrayNotHasKey(Capability::IETF_CONTACTS, $session['accounts'][(string) $this->account->id]['accountCapabilities']);
    }

    public function testPlmailsOwnBookComesFirstAndAMirroredOneSaysWhetherItTakesWrites(): void
    {
        $shared = $this->fixture->book($this->user, 'Shared', readOnly: true);

        $books = array_column($this->handle(AddressBookGetMethod::class, [])['list'], null, 'id');

        self::assertTrue($books[ContactCards::LOCAL_BOOK]['isDefault']);
        self::assertStringContainsString((string) $this->user->email, $books[ContactCards::LOCAL_BOOK]['name']);
        self::assertArrayNotHasKey((string) $shared->id, $books, 'the mirrored book is in its connection\'s account');

        $mirrored = array_column($this->handle(AddressBookGetMethod::class, ['accountId' => $this->connectionOf($shared)])['list'], null, 'id');

        self::assertSame([(string) $shared->id], array_map(strval(...), array_keys($mirrored)));
        self::assertFalse($mirrored[(string) $shared->id]['myRights']['mayWrite']);
    }

    public function testACardWrittenComesBackAsTheContactItWas(): void
    {
        $id   = $this->create();
        $card = $this->card($id);

        self::assertSame([ContactCards::LOCAL_BOOK => true], $card['addressBookIds']);
        self::assertSame('Dora Bee', $card['name']['full']);
        self::assertSame('dora@example.test', array_values($card['emails'])[0]['address']);
        self::assertTrue(array_values($card['phones'])[0]['features']['mobile']);
        self::assertSame('Bee GmbH', $card['organizations']['o']['name']);
        // As a data: URI, and a PNG still — not byte for byte, because the
        // photo store re-encodes what it is given.
        self::assertStringStartsWith('data:image/png;base64,', $card['media']['photo']['uri']);
        self::assertStringStartsWith("\x89PNG", (string) base64_decode(substr($card['media']['photo']['uri'], strlen('data:image/png;base64,')), true));
    }

    public function testAPatchReplacesOnlyWhatItNames(): void
    {
        $id = $this->create();

        $result = $this->handle(ContactCardSetMethod::class, ['update' => [$id => ['organizations' => ['o' => ['name' => 'Bee AG']]]]]);

        self::assertSame([$id => null], $result['updated']);

        $card = $this->card($id);

        self::assertSame('Bee AG', $card['organizations']['o']['name']);
        self::assertSame('dora@example.test', array_values($card['emails'])[0]['address'], 'the emails were not in the patch');
        self::assertArrayHasKey('media', $card, 'nor was the photo');
    }

    public function testAnUpdateKeepsWhatNoCardCarries(): void
    {
        $id      = $this->create();
        $contact = $this->em->find(Contact::class, (int) $id) ?? self::fail('no contact ' . $id);

        $contact->officeLocation  = 'Room 4';
        $contact->phoneticCompany = 'Bii';
        $contact->customFields    = [['label' => 'Shoe size', 'value' => '44']];
        $this->em->flush();

        $this->handle(ContactCardSetMethod::class, ['update' => [$id => ['notes' => ['n' => ['note' => 'From the phone']]]]]);

        $this->em->clear();
        $contact = $this->em->find(Contact::class, (int) $id) ?? self::fail('no contact ' . $id);

        self::assertSame('From the phone', $contact->notes);
        self::assertSame('Room 4', $contact->officeLocation);
        self::assertSame('Bii', $contact->phoneticCompany);
        self::assertSame([['label' => 'Shoe size', 'value' => '44']], $contact->customFields);
    }

    /**
     * The columns had limits a card could exceed: a 300-character street
     * failed the insert and the whole book's sync with it (#892). They are
     * TEXT now, and Postgres keeps every character.
     */
    public function testValuesLongerThanTheOldColumnsAreStoredWhole(): void
    {
        $id      = $this->create();
        $contact = $this->em->find(Contact::class, (int) $id) ?? self::fail('no contact ' . $id);
        $long    = trim(str_repeat('Lange Straße ', 30));

        $contact->uid         = 'uid-' . $long;
        $contact->displayName = $long;
        $contact->jobTitle    = $long;
        $contact->etag        = '"' . $long . '"';
        $contact->href        = 'https://dav.example.test/' . str_repeat('a', 2000);
        $address              = ContactAddress::create($contact, 'home');
        $address->street      = $long;
        $address->country     = $long;
        ContactPhone::create($contact, '+49 ' . str_repeat('1', 100), 'work');
        $this->em->flush();

        $this->em->clear();
        $contact = $this->em->find(Contact::class, (int) $id) ?? self::fail('no contact ' . $id);

        self::assertSame('uid-' . $long, $contact->uid);
        self::assertSame($long, $contact->displayName);
        self::assertSame($long, $contact->jobTitle);
        self::assertSame('"' . $long . '"', $contact->etag);
        self::assertSame(2025, strlen((string) $contact->href));
        self::assertSame($long, $contact->addresses->first()->street);
        self::assertSame($long, $contact->addresses->first()->country);
        self::assertContains('+49 ' . str_repeat('1', 100), $contact->phones->map(static fn (ContactPhone $p): string => $p->phone)->toArray());
    }

    public function testPlmailsOwnFieldsAreOnTheCardAndAPatchChangesThem(): void
    {
        $id      = $this->create();
        $contact = $this->em->find(Contact::class, (int) $id) ?? self::fail('no contact ' . $id);

        $contact->officeLocation = 'Room 4';
        $contact->customFields   = [['label' => 'Shoe size', 'value' => '44']];
        $this->em->flush();

        $card = $this->card($id);

        self::assertSame('Room 4', $card[JsContactMapper::OFFICE_LOCATION]);
        self::assertSame([['label' => 'Shoe size', 'value' => '44']], $card[JsContactMapper::CUSTOM_FIELDS]);
        self::assertArrayNotHasKey(JsContactMapper::PHONETIC_COMPANY, $card, 'an empty one is left out');

        $this->handle(ContactCardSetMethod::class, ['update' => [$id => [
            JsContactMapper::OFFICE_LOCATION  => null,
            JsContactMapper::PHONETIC_COMPANY => 'Bii',
            JsContactMapper::CUSTOM_FIELDS    => [['label' => 'Shoe size', 'value' => '45'], ['label' => 'Team', 'value' => 'Blue']],
        ]]]);

        $this->em->clear();
        $contact = $this->em->find(Contact::class, (int) $id) ?? self::fail('no contact ' . $id);

        self::assertNull($contact->officeLocation);
        self::assertSame('Bii', $contact->phoneticCompany);
        self::assertSame([['label' => 'Shoe size', 'value' => '45'], ['label' => 'Team', 'value' => 'Blue']], $contact->customFields);
    }

    public function testADestroyedCardIsBinnedAndGone(): void
    {
        $id    = $this->create();
        $state = $this->state();

        $this->handle(ContactCardSetMethod::class, ['destroy' => [$id]]);

        self::assertNotNull($this->em->find(Contact::class, (int) $id)?->trashedAt, 'binned, as the contact page does');
        self::assertSame([$id], $this->handle(ContactCardGetMethod::class, ['ids' => [$id]])['notFound']);
        self::assertSame([$id], $this->changes($state)['destroyed']);
    }

    /**
     * Every change is in the log however it was made — here the contact
     * page's way, through the manager and the child rows — because the log is
     * written from the flush, not by the writers.
     */
    public function testAChangeMadeOutsideJmapIsInTheChanges(): void
    {
        $id      = $this->create();
        $contact = $this->em->find(Contact::class, (int) $id) ?? self::fail('created');
        $state   = $this->state();

        ContactEmail::create($contact, 'second@example.test');
        $this->em->flush();

        self::assertSame([$id], $this->changes($state)['updated'], 'an email added is the card changing');

        $state   = $this->state();
        $manager = self::getContainer()->get(ContactManager::class);
        $manager->softDelete($contact);
        $manager->restore($contact);

        $changes = $this->changes($state);

        self::assertSame([$id], $changes['created'], 'restored from the bin, it is new to a client');
        self::assertSame([], $changes['destroyed']);
    }

    public function testCreatedThenEditedInOneWindowIsCreated(): void
    {
        $state = $this->state();
        $id    = $this->create();

        $this->handle(ContactCardSetMethod::class, ['update' => [$id => ['notes' => ['n' => ['note' => 'later']]]]]);

        $changes = $this->changes($state);

        self::assertSame([$id], $changes['created']);
        self::assertSame([], $changes['updated']);
    }

    public function testAQueryNamesTheCardsInOneBook(): void
    {
        $own    = $this->create();
        $book   = $this->fixture->book($this->user);
        $synced = (string) $this->fixture->contact($this->user, 'Synced Sam', ['sam@example.test'], $book)->id;

        self::assertSame([$own], $this->query(ContactCards::LOCAL_BOOK));
        self::assertSame([], $this->query((string) $book->id), 'not a book of the local account');
        self::assertSame([$synced], $this->query((string) $book->id, $this->connectionOf($book)));
        self::assertSame([$synced], $this->handle(ContactCardQueryMethod::class, ['accountId' => $this->connectionOf($book)])['ids']);

        $this->expectException(MethodException::class);
        $this->handle(ContactCardQueryMethod::class, ['filter' => ['text' => 'Sam']]);
    }

    public function testACardInAReadOnlyBookIsNotWrittenAndNoCardMovesBooks(): void
    {
        $shared   = $this->fixture->book($this->user, 'Shared', readOnly: true);
        $readOnly = (string) $this->fixture->contact($this->user, 'Read Only', [], $shared)->id;
        $own      = $this->create();

        $result = $this->handle(ContactCardSetMethod::class, [
            'create' => ['x' => ['@type' => 'Card', 'addressBookIds' => [(string) $shared->id => true], 'name' => ['full' => 'Nope']]],
            'update' => [
                $readOnly => ['notes' => ['n' => ['note' => 'no']]],
                $own      => ['addressBookIds' => [(string) $shared->id => true]],
            ],
        ]);

        self::assertSame('forbidden', $result['notCreated']['x']['type']);
        self::assertSame('notFound', $result['notUpdated'][$readOnly]['type'], 'the card is in the connection\'s account');
        self::assertSame(['addressBookIds'], $result['notUpdated'][$own]['properties']);

        $inItsAccount = $this->handle(ContactCardSetMethod::class, [
            'accountId' => $this->connectionOf($shared),
            'update'    => [$readOnly => ['notes' => ['n' => ['note' => 'no']]]],
        ]);

        self::assertSame('forbidden', $inItsAccount['notUpdated'][$readOnly]['type']);
    }

    public function testACardIsOnlyInItsBooksAccount(): void
    {
        $own   = $this->create();
        $other = $this->secondAccount();

        $elsewhere = $this->handle(ContactCardGetMethod::class, ['accountId' => (string) $other->id, 'ids' => [$own]]);

        self::assertSame([], $elsewhere['list']);
        self::assertSame([$own], $elsewhere['notFound']);

        $this->expectException(MethodException::class);
        $this->handle(ContactCardGetMethod::class, ['accountId' => 'c999999999', 'ids' => []]);
    }

    /**
     * A card that moved to another account's book left this one: its
     * /changes says destroyed here, and the other account's says updated.
     */
    public function testACardThatMovedAccountIsDestroyedInTheOneItLeft(): void
    {
        $book  = $this->fixture->book($this->user);
        $card  = $this->fixture->contact($this->user, 'Moving Mo', ['mo@example.test']);
        $since = $this->state();

        $card->addressBook = $book;
        $this->em->flush();

        $here  = $this->changes($since);
        $there = $this->handle(ContactCardChangesMethod::class, ['accountId' => $this->connectionOf($book), 'sinceState' => $since]);

        self::assertSame([(string) $card->id], $here['destroyed']);
        self::assertSame([], $here['updated']);
        self::assertSame([(string) $card->id], $there['updated']);
    }

    public function testAStateChangeNamesTheContactTypes(): void
    {
        $snapshot = self::getContainer()->get(StateChangeBuilder::class)->snapshot($this->user);

        self::assertArrayHasKey('ContactCard', $snapshot[Owner::LOCAL]);
        self::assertArrayHasKey('AddressBook', $snapshot[Owner::LOCAL]);
        self::assertArrayNotHasKey('ContactCard', $snapshot[(string) $this->account->id], 'the mail account has no book');
    }

    /**
     * The plMail contact methods span every book the user has, so they answer
     * on any account of the user's — above all `local`, where a client finds
     * its cards since #923 and sends them.
     */
    public function testThePlmailContactMethodsAnswerOnTheLocalAccount(): void
    {
        $id = $this->create();

        foreach ([Owner::LOCAL, (string) $this->account->id] as $accountId) {
            $duplicates = $this->handle(ContactDuplicatesMethod::class, ['accountId' => $accountId]);
            $emails     = $this->handle(ContactReferenceEmailsMethod::class, ['accountId' => $accountId, 'contactId' => $id]);

            self::assertSame($accountId, $duplicates['accountId']);
            self::assertSame($accountId, $emails['accountId']);
        }
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /** #912: with plMail's own book off, new cards need a synced one, and the old ones stay editable. */
    public function testPlmailsOwnBookThatIsOffTakesNoNewCards(): void
    {
        $kept = $this->create();
        $this->user->syncedContactsOnly = true;
        $this->em->flush();

        $result = $this->handle(ContactCardSetMethod::class, [
            'create' => ['x' => ['@type' => 'Card', 'addressBookIds' => [ContactCards::LOCAL_BOOK => true], 'name' => ['full' => 'Nope']]],
            'update' => [$kept => ['notes' => ['n' => ['note' => 'still mine']]]],
        ]);

        self::assertSame('forbidden', $result['notCreated']['x']['type']);
        self::assertArrayHasKey($kept, $result['updated']);
    }

    private function create(): string
    {
        $result = $this->handle(ContactCardSetMethod::class, ['create' => ['k' => [
            '@type'          => 'Card',
            'version'        => '1.0',
            'addressBookIds' => [ContactCards::LOCAL_BOOK => true],
            'name'           => ['components' => [['kind' => 'given', 'value' => 'Dora'], ['kind' => 'surname', 'value' => 'Bee']], 'full' => 'Dora Bee'],
            'emails'         => ['e' => ['address' => 'dora@example.test', 'contexts' => ['work' => true]]],
            'phones'         => ['p' => ['number' => '+49 89 1', 'features' => ['mobile' => true]]],
            'organizations'  => ['o' => ['name' => 'Bee GmbH']],
            'media'          => ['m' => ['kind' => 'photo', 'uri' => self::PHOTO, 'mediaType' => 'image/png']],
        ]]]);

        return $result['created']['k']['id'] ?? self::fail('not created: ' . json_encode($result['notCreated']));
    }

    /** @return array<string, mixed> */
    private function card(string $id): array
    {
        $this->em->clear();

        return $this->handle(ContactCardGetMethod::class, ['ids' => [$id]])['list'][0] ?? self::fail('no card ' . $id);
    }

    private function state(): string
    {
        return $this->handle(ContactCardGetMethod::class, ['ids' => []])['state'];
    }

    /** @return array<string, mixed> */
    private function changes(string $since): array
    {
        return $this->handle(ContactCardChangesMethod::class, ['sinceState' => $since]);
    }

    /** @return list<string> */
    private function query(string $book, string $accountId = Owner::LOCAL): array
    {
        return $this->handle(ContactCardQueryMethod::class, ['accountId' => $accountId, 'filter' => ['inAddressBook' => $book]])['ids'];
    }

    /** The JMAP account of a mirrored book's connection. */
    private function connectionOf(AddressBook $book): string
    {
        return Owner::of($book)->id();
    }

    /** plMail's own book is the local account's, which is the one these tests use. */
    protected function accountId(): string
    {
        return Owner::LOCAL;
    }

    /**
     * @param class-string $method
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function handle(string $method, array $arguments): array
    {
        return self::getContainer()->get($method)->handle($arguments + ['accountId' => $this->accountId()], $this->context());
    }
}

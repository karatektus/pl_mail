<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Entity\Mail\Contact;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Contact\ContactRepository;
use App\Service\Mail\DraftAddressFields;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormInterface;

/**
 * Recipients, moved between the header shape a Message stores them in and the
 * Contact shape the autocomplete field can render.
 *
 * The two directions have to stay inverse, so they are tested together. The
 * parts worth pinning are the ones that are not copying: which addresses cause
 * a contact to be written, and which empty field means "unchanged" rather than
 * "cleared".
 */
final class DraftAddressFieldsTest extends TestCase
{
    private User $user;

    /** @var array<string, mixed> field name => whatever was set on it */
    private array $applied = [];

    /** @var array<string, Contact> */
    private array $known = [];

    /** @var list<list<array{email: string, name: string|null}>> */
    private array $upserted = [];

    /** What the window posted in the hidden names field; null = no such field. */
    private ?string $postedNames = null;

    protected function setUp(): void
    {
        $this->user     = new User();
        $this->applied  = [];
        $this->known    = [];
        $this->upserted    = [];
        $this->postedNames = null;
    }

    // ── stored addresses → the autocomplete field ─────────────────────────

    public function testTheFieldsAreFilledWithTheContactsBehindTheStoredAddresses(): void
    {
        $this->known['k@example.test'] = $this->contact('k@example.test', 'Katharina');

        $message              = new Message();
        $message->toAddresses = [['name' => 'Katharina', 'address' => 'k@example.test']];

        $this->fields()->hydrate($this->form(), $message, $this->user);

        self::assertSame([$this->known['k@example.test']], $this->applied['toAddresses']);
        self::assertSame([], $this->applied['ccAddresses']);
    }

    /**
     * An address typed freehand has no contact row yet, and the field cannot
     * represent an address that is not a Contact — so it is harvested on the
     * spot rather than silently dropped from the reopened draft.
     */
    public function testAnAddressWithNoContactYetIsHarvested(): void
    {
        $message              = new Message();
        $message->toAddresses = [['name' => 'New', 'address' => 'new@example.test']];

        $this->fields()->hydrate($this->form(), $message, $this->user);

        self::assertSame([[['email' => 'new@example.test', 'name' => 'New']]], $this->upserted);
    }

    /**
     * upsertBatch bumps a contact's frequency, and merely opening a draft is
     * not a signal that its recipients matter more.
     */
    public function testOpeningADraftDoesNotTouchContactsThatAlreadyExist(): void
    {
        $this->known['k@example.test'] = $this->contact('k@example.test', 'Katharina');

        $message              = new Message();
        $message->toAddresses = [['name' => 'Katharina', 'address' => 'k@example.test']];
        $message->ccAddresses = [['name' => 'New', 'address' => 'new@example.test']];

        $this->fields()->hydrate($this->form(), $message, $this->user);

        self::assertSame([[['email' => 'new@example.test', 'name' => 'New']]], $this->upserted);
    }

    /** Addresses are matched case-insensitively; a header spells them freely. */
    public function testAnAddressIsMatchedWhateverCaseItWasStoredIn(): void
    {
        $this->known['k@example.test'] = $this->contact('k@example.test', 'Katharina');

        $message              = new Message();
        $message->toAddresses = [['name' => 'Katharina', 'address' => 'K@Example.TEST']];

        $this->fields()->hydrate($this->form(), $message, $this->user);

        self::assertSame([$this->known['k@example.test']], $this->applied['toAddresses']);
        self::assertSame([], $this->upserted, 'a known contact was harvested again over its casing');
    }

    public function testADraftWithNoRecipientsAsksTheAddressBookNothing(): void
    {
        $repository = $this->createMock(ContactRepository::class);
        $repository->expects(self::never())->method('findByEmailsForUser');

        new DraftAddressFields($repository)->hydrate($this->form(), new Message(), $this->user);

        self::assertSame([], $this->applied);
    }

    // ── the autocomplete field → stored addresses ─────────────────────────

    public function testTheSelectedContactsBecomeTheDraftsAddresses(): void
    {
        $message = new Message();

        $form = $this->form([
            'toAddresses' => [$this->contact('k@example.test', 'Katharina')],
            'ccAddresses' => [$this->contact('t@example.test', null)],
        ]);

        $this->fields()->apply($form, $message);

        self::assertSame([['name' => 'Katharina', 'address' => 'k@example.test']], $message->toAddresses);
        self::assertSame([['name' => '', 'address' => 't@example.test']], $message->ccAddresses);
    }

    /**
     * The Tom Select fields and the mapped collection are two sources for one
     * property, so a field that submitted nothing means "unchanged". Writing
     * the empty selection through would clear recipients the form never asked
     * about.
     */
    public function testAFieldThatSubmittedNothingLeavesTheDraftAlone(): void
    {
        $message              = new Message();
        $message->toAddresses = [['name' => 'Katharina', 'address' => 'k@example.test']];

        $this->fields()->apply($this->form(), $message);

        self::assertSame([['name' => 'Katharina', 'address' => 'k@example.test']], $message->toAddresses);
    }

    /**
     * #1237. Emptying a row is how an address is taken off. An empty row used
     * to mean "unchanged", so a Cc taken off in the window came back when the
     * draft was opened again, and went out with the mail.
     */
    public function testARowEmptiedInASubmittedFormIsCleared(): void
    {
        $message                   = new Message();
        $message->ccAddresses      = [['name' => null, 'address' => 'carol@example.test']];
        $message->replyToAddresses = [['name' => null, 'address' => 'team@example.test']];

        $form = $this->form(['toAddresses' => [$this->contact('k@example.test', 'Katharina')]], submitted: true);

        $this->fields()->apply($form, $message);

        self::assertSame([['name' => 'Katharina', 'address' => 'k@example.test']], $message->toAddresses);
        self::assertNull($message->ccAddresses);
        self::assertNull($message->replyToAddresses);
    }

    public function testTheChosenReplyToIsStored(): void
    {
        $message = new Message();

        $this->fields()->apply($this->form(['replyToAddresses' => [$this->contact('team@example.test', 'Team')]], submitted: true), $message);

        self::assertSame([['name' => 'Team', 'address' => 'team@example.test']], $message->replyToAddresses);
    }

    /** A contact with no address cannot be a recipient. */
    public function testAContactWithoutAnAddressIsDropped(): void
    {
        $message = new Message();

        $this->fields()->apply(
            $this->form(['toAddresses' => [$this->contact('k@example.test', 'Katharina'), new Contact()]]),
            $message,
        );

        self::assertSame([['name' => 'Katharina', 'address' => 'k@example.test']], $message->toAddresses);
    }

    // ── the name a recipient goes by ──────────────────────────────────────

    /**
     * A shared address (a help desk) is written from by many people, and its
     * one contact row carries whichever name the harvest saw last. A reply
     * goes to the name the header gave, not to that one.
     */
    public function testASelectedRecipientKeepsTheNameTheDraftHasForIt(): void
    {
        $message              = new Message();
        $message->toAddresses = [['name' => 'Example Support', 'address' => 'desk@example.test']];

        $this->fields()->apply(
            $this->form(['toAddresses' => [$this->contact('desk@example.test', 'Agent Smith (Example)')]]),
            $message,
        );

        self::assertSame([['name' => 'Example Support', 'address' => 'desk@example.test']], $message->toAddresses);
    }

    /**
     * A reply's first autosave binds to a brand new message, which has no
     * names of its own: they arrive in the hidden field the window was opened
     * with.
     */
    public function testANewMessageTakesTheNamesTheWindowPosted(): void
    {
        $this->postedNames = '{"desk@example.test":"Example Support"}';
        $message           = new Message();

        $this->fields()->apply(
            $this->form(['toAddresses' => [$this->contact('Desk@Example.test', 'Agent Smith (Example)')]]),
            $message,
        );

        self::assertSame([['name' => 'Example Support', 'address' => 'desk@example.test']], $message->toAddresses);
    }

    /** A recipient the draft has no name for is named as the contact is. */
    public function testARecipientTheDraftHasNoNameForIsNamedByTheContact(): void
    {
        $this->postedNames = '{"desk@example.test":"Example Support"}';
        $message           = new Message();

        $this->fields()->apply(
            $this->form(['toAddresses' => [$this->contact('k@example.test', 'Katharina')]]),
            $message,
        );

        self::assertSame([['name' => 'Katharina', 'address' => 'k@example.test']], $message->toAddresses);
    }

    /** It ends up in a header: one line, and junk in the field is ignored. */
    public function testPostedNamesAreOneLineAndJunkIsIgnored(): void
    {
        $this->postedNames = '{"desk@example.test":"Example\r\nBcc: x@example.test"}';
        $message           = new Message();

        $this->fields()->apply(
            $this->form(['toAddresses' => [$this->contact('desk@example.test', null)]]),
            $message,
        );

        self::assertSame([['name' => 'Example Bcc: x@example.test', 'address' => 'desk@example.test']], $message->toAddresses);

        $this->postedNames = 'not json';
        $message           = new Message();

        $this->fields()->apply(
            $this->form(['toAddresses' => [$this->contact('desk@example.test', 'Desk')]]),
            $message,
        );

        self::assertSame([['name' => 'Desk', 'address' => 'desk@example.test']], $message->toAddresses);
    }

    public function testOpeningTheWindowPutsTheDraftsNamesInTheHiddenField(): void
    {
        $this->postedNames = '';
        $this->known['desk@example.test'] = $this->contact('desk@example.test', 'Agent Smith (Example)');

        $message              = new Message();
        $message->toAddresses = [['name' => 'Example Support', 'address' => 'Desk@example.test']];
        $message->ccAddresses = [['name' => '', 'address' => 'k@example.test']];

        $this->fields()->hydrate($this->form(), $message, $this->user);

        self::assertSame('{"desk@example.test":"Example Support"}', $this->applied[DraftAddressFields::NAMES_FIELD]);
    }

    /**
     * The default Reply-To (#1237) names nobody. One that is also the
     * recipient must not take the name the header gave them.
     */
    public function testAReplyToWithoutANameLeavesTheRecipientsNameAlone(): void
    {
        $this->postedNames = '';
        $this->known['desk@example.test'] = $this->contact('desk@example.test', 'Agent Smith (Example)');

        $message                   = new Message();
        $message->toAddresses      = [['name' => 'Example Support', 'address' => 'desk@example.test']];
        $message->replyToAddresses = [['name' => null, 'address' => 'desk@example.test']];

        $this->fields()->hydrate($this->form(), $message, $this->user);

        self::assertSame('{"desk@example.test":"Example Support"}', $this->applied[DraftAddressFields::NAMES_FIELD]);
    }

    // ── fixture ───────────────────────────────────────────────────────────

    private function fields(): DraftAddressFields
    {
        $repository = $this->createStub(ContactRepository::class);

        $repository->method('findByEmailsForUser')->willReturnCallback(
            fn (mixed $user, array $emails): array => array_intersect_key(
                $this->known,
                array_flip(array_map(mb_strtolower(...), $emails)),
            ),
        );

        $repository->method('upsertBatch')->willReturnCallback(
            function (mixed $user, array $addresses): void {
                $this->upserted[] = $addresses;

                foreach ($addresses as $address) {
                    $this->known[$address['email']] = $this->contact($address['email'], $address['name']);
                }
            },
        );

        return new DraftAddressFields($repository);
    }

    /**
     * @param array<string, list<Contact>> $selected what each field submitted
     */
    private function form(array $selected = [], bool $submitted = false): FormInterface
    {
        $form = $this->createStub(FormInterface::class);

        $form->method('isSubmitted')->willReturn($submitted);

        $form->method('has')->willReturnCallback(
            fn (string $name): bool => DraftAddressFields::NAMES_FIELD !== $name || null !== $this->postedNames,
        );

        $form->method('get')->willReturnCallback(
            fn (string $name): FormInterface => DraftAddressFields::NAMES_FIELD === $name
                ? $this->field($name, $this->postedNames)
                : $this->field($name, $selected[$name] ?? []),
        );

        return $form;
    }

    /**
     * @param list<Contact>|string|null $data
     */
    private function field(string $name, array|string|null $data): FormInterface
    {
        $field = $this->createStub(FormInterface::class);

        $field->method('getData')->willReturn($data);
        $field->method('setData')->willReturnCallback(
            function (mixed $value) use ($name, $field): FormInterface {
                $this->applied[$name] = $value;

                return $field;
            },
        );

        return $field;
    }

    private function contact(string $email, ?string $displayName): Contact
    {
        $contact              = new Contact();
        $contact->email       = $email;
        $contact->displayName = $displayName;

        return $contact;
    }
}

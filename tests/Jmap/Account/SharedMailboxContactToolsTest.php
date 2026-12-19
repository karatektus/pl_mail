<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Account;

use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\AddressBook\AddressBook;
use App\Entity\Contacts\Contact;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Jmap\Controller\JmapContactPhotoController;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Service\Contacts\ContactPhotoStore;
use App\Service\System\InstanceSwitches;
use App\Tests\Jmap\JmapTestCase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The plMail contact tools and photos on a shared mailbox's account (#1079):
 * photos of its contacts are served to its members, and duplicates, merges
 * and the mail about a contact stay with a person's own contacts.
 */
final class SharedMailboxContactToolsTest extends JmapTestCase
{
    private User $member;
    private Contact $contact;
    private ?string $photo = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->member            = new User();
        $this->member->email     = 'chris-' . uniqid('', true) . '@example.test';
        $this->member->nameFirst = 'Chris';
        $this->member->nameLast  = 'Member';
        $this->member->roles     = ['ROLE_USER'];
        $this->member->password  = 'x';
        $this->em->persist($this->member);

        $book = new AddressBook($this->user, $this->account, 'contacts/default', 'Suppliers');
        $this->em->persist($book);

        $this->photo                = self::getContainer()->get(ContactPhotoStore::class)->storeBytes(self::png(), 'image/png', (int) $this->user->id);
        $this->contact              = Contact::create($this->user, 'Acme Supplies');
        $this->contact->addressBook = $book;
        $this->contact->photoPath   = $this->photo;
        $this->em->persist($this->contact);

        $access            = AccountAccess::forUser($this->account, $this->member);
        $access->mailRight = MailRight::Read;
        $access->sendRight = SendRight::None;
        $this->em->persist($access);
        $this->em->flush();

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (null !== $this->photo) {
            self::getContainer()->get(ContactPhotoStore::class)->delete($this->photo);
        }

        parent::tearDown();
    }

    private static function png(): string
    {
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function testAMemberSeesASharedContactsPhoto(): void
    {
        $response = self::getContainer()->get(JmapContactPhotoController::class)->serve((string) $this->contact->id, $this->member);

        self::assertInstanceOf(BinaryFileResponse::class, $response);
        self::assertSame('image/png', $response->headers->get('Content-Type'));
    }

    public function testNobodyElseDoes(): void
    {
        $stranger            = new User();
        $stranger->email     = 'sam-' . uniqid('', true) . '@example.test';
        $stranger->nameFirst = 'Sam';
        $stranger->nameLast  = 'Stranger';
        $stranger->roles     = ['ROLE_USER'];
        $stranger->password  = 'x';
        $this->em->persist($stranger);
        $this->em->flush();

        $this->expectException(NotFoundHttpException::class);

        self::getContainer()->get(JmapContactPhotoController::class)->serve((string) $this->contact->id, $stranger);
    }

    public function testTheToolsForOnesOwnContactsAreRefused(): void
    {
        foreach ([
            ['Contact/duplicates', []],
            ['Contact/merge', ['keepId' => (string) $this->contact->id, 'mergeIds' => ['1']]],
            ['Contact/mergeUndo', ['mergeId' => '1']],
            ['Contact/referenceEmails', ['contactId' => (string) $this->contact->id]],
        ] as [$method, $arguments]) {
            $response = self::getContainer()->get(JmapProcessor::class)->process(JmapRequest::fromArray([
                'using'       => [Capability::CORE, Capability::CONTACTS],
                'methodCalls' => [[$method, ['accountId' => $this->accountId()] + $arguments, 'c']],
            ]), $this->member);

            $answer = json_decode((string) json_encode($response->methodResponses[0]), true);
            self::assertSame(['error', 'forbidden'], [$answer[0], $answer[1]['type'] ?? null], $method);
        }
    }
}

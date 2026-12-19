<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\SamplePdf;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use App\Service\Imap\MessageSendService;
use App\Tests\Support\Mail\OpensComposeWindow;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use ReflectionMethod;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mime\Email;

/**
 * A forward or a reply shows the images the original's body showed, in the
 * window and in the draft that is saved.
 *
 * The bug this holds (#1206), in two halves. The quote was sanitised without the
 * `cid:` scheme, so every embedded image arrived as an `<img>` with no src —
 * nothing where the screenshot was, not even a broken icon. And nothing copied
 * the part the reference named, so even a kept reference pointed at a part the
 * draft did not have, in the editor and in the mail that went out.
 *
 * Through the routes rather than ForwardedAttachments alone, because the fix
 * is four steps in a row — keep the reference, copy the part, mark the quote,
 * save the body again — and the window only shows the image when all four
 * happened. ForwardedAttachmentsTest covers the copying on its own.
 *
 * And as far as the wire: the recipient was the other half of the report, and
 * a draft that shows the picture proves nothing about the MIME built from it.
 * buildEmail() is private and reached by reflection, as
 * OutgoingSenderNameAndImagesTest does and for its reasons.
 */
final class QuotedInlineImagesTest extends WebTestCase
{
    use OpensComposeWindow;

    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';

    private const string CONTENT_ID = 'screenshot.png@01DB2A3F.5C6D7E80';

    private EntityManagerInterface $em;
    private Connection $connection;

    protected function tearDown(): void
    {
        if (true === isset($this->connection) && true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheForwardWindowShowsTheImageFromTheDraftsOwnCopy(): void
    {
        $client   = static::createClient();
        $original = $this->originalWithScreenshot($this->boot($client));

        $crawler = $client->request('GET', '/compose/forward/' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();

        $draft = $this->draftCopyOf($original);
        $copy  = $draft->messageParts->first();
        $body  = (string) $crawler->filter('input[name$="[bodyHtml]"]')->attr('value');

        self::assertSame('inline', $copy->disposition);
        self::assertSame('the screenshot', file_get_contents(
            static::getContainer()->get(AttachmentStorageHelper::class)->getAbsolutePath((string) $copy->storagePath),
        ));
        self::assertStringContainsString(
            sprintf('src="/mail/attachment/%d"', $copy->id),
            $body,
            'the editor needs a URL it can load, pointing at the draft\'s copy',
        );
        self::assertStringNotContainsString('src="cid:', $body, 'a browser cannot show a cid: image');
    }

    /** What goes on the wire, and what the window reopens: a cid the draft can pair with its part. */
    public function testTheSavedDraftReferencesItsCopyByContentId(): void
    {
        $client   = static::createClient();
        $original = $this->originalWithScreenshot($this->boot($client));

        $client->request('GET', '/compose/forward/' . $original->id, server: self::DOCK_FRAME);

        $draft = $this->draftCopyOf($original);

        self::assertStringContainsString('src="cid:' . self::CONTENT_ID . '"', (string) $draft->bodyHtml);
        // Decoded: the sanitiser writes `@` as `&#64;` in every attribute but
        // a `cid:` src, and InlineImageRewriter reads data-cid decoded.
        self::assertStringContainsString(
            'data-cid="' . self::CONTENT_ID . '"',
            html_entity_decode((string) $draft->bodyHtml, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        );
        self::assertFalse((bool) $draft->hasAttachments, 'a picture in the body is not a paperclip');
    }

    /** A reply quotes the same body a forward does, pictures included, and still carries no files. */
    public function testTheReplyWindowShowsTheImageToo(): void
    {
        $client   = static::createClient();
        $original = $this->originalWithScreenshot($this->boot($client));

        $crawler = $client->request('GET', '/compose/reply/' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();

        $draft = $this->draftCopyOf($original);
        $body  = (string) $crawler->filter('input[name$="[bodyHtml]"]')->attr('value');

        self::assertCount(1, $draft->messageParts, 'the image, and nothing else');
        self::assertStringContainsString(sprintf('src="/mail/attachment/%d"', $draft->messageParts->first()->id), $body);
        self::assertFalse((bool) $draft->hasAttachments);
        self::assertSame(
            'true',
            $crawler->filter('[data-compose--compose-opened-saved-value]')->attr('data-compose--compose-opened-saved-value'),
            'the window is told its draft was saved for it, so closing it untouched deletes it again',
        );
    }

    /** The recipient's half of the bug: the image leaves as a related part the body names. */
    public function testTheForwardThatLeavesCarriesTheImageItShows(): void
    {
        $client   = static::createClient();
        $original = $this->originalWithScreenshot($this->boot($client));

        $client->request('GET', '/compose/forward/' . $original->id, server: self::DOCK_FRAME);

        $draft = $this->draftCopyOf($original);
        $wire  = $this->wire($draft);

        self::assertStringContainsString('multipart/related', $wire);
        self::assertStringNotContainsString('Content-Disposition: attachment', $wire, 'the picture is in the body, not a file');
        self::assertSame(1, preg_match('~<img[^>]*src="cid:([^"]+)"~', quoted_printable_decode($wire), $reference));
        self::assertStringContainsString(sprintf('Content-ID: <%s>', $reference[1]), $wire, 'the reference pairs with the embedded part');
        self::assertStringContainsString(base64_encode('the screenshot'), $wire);
    }

    /** Reply all goes through the same window as Reply, and must keep the picture as well. */
    public function testReplyAllCarriesTheImageToo(): void
    {
        $client   = static::createClient();
        $original = $this->originalWithScreenshot($this->boot($client));

        $crawler = $client->request('GET', '/compose/reply-all/' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();

        $draft = $this->draftCopyOf($original);
        $body  = (string) $crawler->filter('input[name$="[bodyHtml]"]')->attr('value');

        self::assertCount(1, $draft->messageParts);
        self::assertStringContainsString(sprintf('src="/mail/attachment/%d"', $draft->messageParts->first()->id), $body);
    }

    /** The signed-PDF reply builds its own draft, and carries the picture beside the signed file. */
    public function testASignedReplyCarriesTheImageBesideTheSignedFile(): void
    {
        $client   = static::createClient();
        $original = $this->originalWithScreenshot($this->boot($client));
        $pdf      = $this->addPart($original, 'contract.pdf', 'application/pdf', SamplePdf::document('Contract', ['Sign here.']));

        $token = $this->csrf($client, 'reply_signed' . $pdf->id);
        $path  = (string) tempnam(sys_get_temp_dir(), 'signed');
        file_put_contents($path, SamplePdf::document('Contract', ['Signed.']));

        $client->request(
            'POST',
            '/compose/reply-signed/' . $pdf->id,
            ['_token' => $token],
            ['document' => new UploadedFile($path, 'contract.pdf', 'application/pdf', null, true)],
            self::DOCK_FRAME,
        );

        self::assertResponseIsSuccessful();

        $draft = $this->draftCopyOf($original);
        $names = array_map(static fn (MessagePart $part): ?string => $part->filename, $draft->messageParts->toArray());

        sort($names);

        self::assertSame(['contract-signed.pdf', 'screenshot.png'], $names);
    }

    /**
     * Saving a reply as it opens is the price of holding a copied picture; a
     * reply to mail without one pays nothing and stays unsaved until its
     * first autosave, as before the fix.
     */
    public function testAReplyToMailWithoutPicturesIsNotSavedOnOpening(): void
    {
        $client   = static::createClient();
        $original = $this->originalWithScreenshot($this->boot($client), showsScreenshot: false);
        $account  = $original->account;
        $before   = count($this->em->getRepository(Message::class)->findBy(['account' => $account]));

        $crawler = $client->request('GET', '/compose/reply/' . $original->id, server: self::DOCK_FRAME);

        self::assertResponseIsSuccessful();
        self::assertCount($before, $this->em->getRepository(Message::class)->findBy(['account' => $account]));
        self::assertCount(0, $crawler->filter('[data-compose--compose-opened-saved-value]'), 'no saved draft to delete on close');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function boot(KernelBrowser $client): User
    {
        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $user = $container->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);

        if (null === $user) {
            self::markTestSkipped('run `app:test:seed-user --admin` first');
        }

        $client->loginUser($user);
        $client->disableReboot();

        $this->connection->beginTransaction();

        $this->em->createQuery(
            'UPDATE ' . Account::class . ' a SET a.mailEnabled = false WHERE a.usr = :usr',
        )->setParameter('usr', $user)->execute();

        $this->em->clear();

        return $this->em->find(User::class, $user->id);
    }

    private function originalWithScreenshot(User $user, bool $showsScreenshot = true): Message
    {
        $account = new Account();

        $account->usr         = $user;
        $account->name        = 'work@joder.dev';
        $account->username    = 'work@joder.dev';
        $account->email       = 'work@joder.dev';
        $account->authType    = 'password';
        $account->mailEnabled = true;
        $account->isPrimary   = true;
        $account->sortOrder   = 0;
        $account->imapHost    = 'imap.example.test';
        $this->em->persist($account);

        $mailbox                = new Mailbox();
        $mailbox->account       = $account;
        $mailbox->name          = 'INBOX';
        $mailbox->fullPath      = 'INBOX';
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;
        $this->em->persist($mailbox);

        $original                 = new Message();
        $original->account        = $account;
        $original->addLocation($mailbox, null);
        $original->subject        = 'The error';
        $original->fromAddress    = 'colleague@example.test';
        $original->hasAttachments = false;
        $original->messageId      = sprintf('<forward-inline-%s@example.test>', uniqid('', true));
        $original->bodyHtml       = true === $showsScreenshot
            ? sprintf('<p>This is what I see:</p><p><img src="cid:%s" alt="screenshot"></p>', self::CONTENT_ID)
            : '<p>No picture today.</p>';
        $this->em->persist($original);
        $this->em->flush();

        if (true === $showsScreenshot) {
            $this->addPart($original, 'screenshot.png', 'image/png', 'the screenshot', self::CONTENT_ID);
        }

        return $original;
    }

    private function draftCopyOf(Message $original): Message
    {
        $this->em->clear();

        $parts = $this->em->getRepository(MessagePart::class)->findBy(['contentId' => self::CONTENT_ID]);
        $own   = array_values(array_filter(
            $parts,
            static fn (MessagePart $part): bool => $part->message->id !== $original->id,
        ));

        self::assertCount(1, $own, 'the forward should hold one copy of the image');

        $draft = $own[0]->message;

        self::assertTrue($draft->hasFlag(MessageFlag::DRAFT));

        return $draft;
    }

    /** A stored part, inline when it has a content id the body can name. */
    private function addPart(
        Message $message,
        string  $filename,
        string  $contentType,
        string  $contents,
        ?string $contentId = null,
    ): MessagePart {
        $part              = new MessagePart();
        $part->message     = $message;
        $part->contentType = $contentType;
        $part->filename    = $filename;
        $part->disposition = null === $contentId ? 'attachment' : 'inline';
        $part->contentId   = $contentId;
        $part->size        = strlen($contents);
        $part->isInline    = null !== $contentId;
        $part->storagePath = static::getContainer()->get(AttachmentStorageHelper::class)->store(
            (int) $message->account->id,
            0,
            (int) $message->id,
            $filename,
            $contents,
        );

        $message->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }

    /** The MIME the draft would be sent as. */
    private function wire(Message $draft): string
    {
        $service = static::getContainer()->get(MessageSendService::class);
        $email   = new ReflectionMethod($service, 'buildEmail')->invoke($service, $draft, $draft->account);

        self::assertInstanceOf(Email::class, $email);

        return $email->toString();
    }

    /** A token in the session the browser carries, as SharedMailboxTest does it. */
    private function csrf(KernelBrowser $client, string $id): string
    {
        $client->request('GET', '/settings/accounts');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $client->getRequest()->getSession()->save();
            $stack->pop();
        }
    }
}

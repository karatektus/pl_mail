<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\MessageFlag;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use App\Tests\Support\Mail\OpensComposeWindow;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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

    private function originalWithScreenshot(User $user): Message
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
        $original->bodyHtml       = sprintf('<p>This is what I see:</p><p><img src="cid:%s" alt="screenshot"></p>', self::CONTENT_ID);
        $this->em->persist($original);
        $this->em->flush();

        $contents = 'the screenshot';

        $part              = new MessagePart();
        $part->message     = $original;
        $part->contentType = 'image/png';
        $part->filename    = 'screenshot.png';
        $part->disposition = 'inline';
        $part->contentId   = self::CONTENT_ID;
        $part->size        = strlen($contents);
        $part->isInline    = true;
        $part->storagePath = static::getContainer()->get(AttachmentStorageHelper::class)->store(
            (int) $account->id,
            (int) $mailbox->id,
            (int) $original->id,
            'screenshot.png',
            $contents,
        );

        $original->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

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
}

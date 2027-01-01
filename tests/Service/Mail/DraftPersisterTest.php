<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Account;
use App\Entity\Mail\Mailbox;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Service\Mail\DraftPersister;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What saving a draft does to it.
 *
 * This sequence was written twice — once for the browser, once for JMAP — and
 * the copies drifted, which is how drafts written in an app stopped appearing
 * in the Drafts list. The assertions below are the things the two copies had to
 * agree on and did not: the label that files it, the flag that survives an
 * autosave, and the difference between the first save and the next one.
 */
final class DraftPersisterTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private DraftPersister $drafts;

    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container = self::getContainer();

        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->drafts     = $container->get(DraftPersister::class);

        $this->connection->beginTransaction();

        $this->seed();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    // ── what a saved draft becomes ────────────────────────────────────────

    public function testASavedDraftIsFiledUnderItsAccountsDraftsLabel(): void
    {
        $message = $this->draft();

        $this->drafts->save($message, $this->account);

        $roles = [];

        foreach ($message->labels as $label) {
            $roles[] = $label->role;
        }

        self::assertContains(LabelRole::Drafts, $roles);
        self::assertSame($this->account, $message->account);
    }

    /**
     * The $draft keyword is what tells every client this is unsent, and seenAt
     * is set because its own author has plainly read it — an unread badge on
     * your own draft is noise.
     */
    public function testASavedDraftIsMarkedAsADraftItsAuthorHasSeen(): void
    {
        $message = $this->draft();

        $this->drafts->save($message, $this->account);

        self::assertTrue($message->isDraft());
        self::assertNotNull($message->seenAt);
        self::assertSame($this->account->email, $message->fromAddress);
    }

    /** A draft belongs to a conversation like any other message. */
    public function testASavedDraftJoinsAConversation(): void
    {
        $message = $this->draft();

        $this->drafts->save($message, $this->account);

        self::assertNotNull($message->thread);
        self::assertTrue(
            $message->thread->messages->contains($message),
            'the conversation does not hold the draft, so its labels are derived from nothing',
        );
    }

    /**
     * A reply draft leaves its conversation's subject alone (#1223). It arrives
     * with the thread already set, as ReplyDraftBuilder copies it, and its
     * first save renamed the conversation to "Re: …": the guard read a counter
     * that was recounted only afterwards and still said one.
     */
    public function testAReplyDraftDoesNotRenameItsConversation(): void
    {
        $original = $this->draft();
        $original->subject = 'Bookshelf dimensions';
        $this->drafts->save($original, $this->account);
        $thread = $original->thread;
        self::assertNotNull($thread);

        // The answered mail is a received message, not a draft.
        $original->flags      = [];
        $original->receivedAt = new DateTimeImmutable('-1 hour');
        $this->em->flush();

        $reply          = $this->draft();
        $reply->subject = 'Re: Bookshelf dimensions';
        $reply->thread  = $thread;
        $this->drafts->save($reply, $this->account);

        self::assertSame('Bookshelf dimensions', $thread->subject, 'the reply renamed the conversation it answers');
        self::assertSame(2, $thread->messageCount);
    }

    /** A draft alone in its thread still names it, as its subject is edited. */
    public function testADraftOnItsOwnStillNamesItsThread(): void
    {
        $message = $this->draft();
        $this->drafts->save($message, $this->account);

        $message->subject = 'Persister fixture, renamed';
        $this->drafts->save($message, $this->account);

        self::assertSame('Persister fixture, renamed', $message->thread?->subject);
    }

    /**
     * Only the sync layer sanitises bodies, so an unsanitised draft renders
     * blank in the conversation until the sent copy comes back from IMAP.
     */
    public function testTheBodyIsSanitisedForRendering(): void
    {
        $message           = $this->draft();
        $message->bodyHtml = '<p>Hello<script>alert(1)</script></p>';

        $this->drafts->save($message, $this->account);

        self::assertNotNull($message->bodyHtmlSafe);
        self::assertStringNotContainsString('<script>', $message->bodyHtmlSafe);
    }

    /**
     * And bodyHtml itself, which is the field that actually goes somewhere.
     *
     * testTheBodyIsSanitisedForRendering above passed for as long as it has
     * existed while the hole was wide open, because sanitize() reads bodyHtml
     * and writes bodyHtmlSafe — it never touched the field it read. So the
     * draft rendered safely in the conversation and still held the script in
     * the field the compose window echoes back with `|raw` and the send path
     * puts on the wire.
     *
     * Every route into save() is a caller nobody here controls: a reply
     * quoting a stranger's mail, a paste out of a browser, a JMAP client, a
     * hand-written POST.
     */
    public function testTheStoredBodyIsSanitisedAndNotOnlyTheRenderedCopy(): void
    {
        $message           = $this->draft();
        $message->bodyHtml = '<p>Hello<script>alert(1)</script><img src=x onerror="alert(2)"></p>';

        $this->drafts->save($message, $this->account);

        self::assertNotNull($message->bodyHtml);
        self::assertStringNotContainsString('<script', $message->bodyHtml);
        self::assertStringNotContainsString('onerror', $message->bodyHtml);
        self::assertStringContainsString('Hello', $message->bodyHtml);
    }

    /**
     * Sanitising the stored body must not cost the composer its own markers.
     *
     * The mail allow-list drops every `data-` attribute, which is correct for a
     * stranger's HTML and would be quietly destructive here: `data-quoted` is
     * how the quote is found to collapse it and to cut it off the snippet,
     * `data-pl-signature` is what a changed From replaces, and `data-cid` is
     * the entire bridge between an inline image in the editor and the `cid:`
     * reference that goes out. A body that is safe and unmarked is a body whose
     * quote never collapses again.
     */
    public function testSanitisingTheStoredBodyKeepsTheComposersOwnMarkers(): void
    {
        $message           = $this->draft();
        $message->bodyHtml = '<p>Mine</p>'
            . '<div data-pl-signature>Paul</div>'
            . '<div data-quoted="1"><blockquote>theirs</blockquote></div>';

        $this->drafts->save($message, $this->account);

        self::assertStringContainsString('data-quoted', (string) $message->bodyHtml);
        self::assertStringContainsString('data-pl-signature', (string) $message->bodyHtml);
    }

    /**
     * Autosave runs on every keystroke and comes through here, so the flag has
     * to be derived from the parts. Assigning false used to wipe it off a
     * draft that had files attached to it.
     */
    public function testSavingDoesNotForgetTheFilesADraftAlreadyHas(): void
    {
        $message = $this->draft();

        // The window forces a save before it accepts an upload, so this is the
        // real order: draft, then file, then the next keystroke's autosave.
        $this->drafts->save($message, $this->account);

        $part              = new MessagePart();
        $part->message     = $message;
        $part->contentType = 'text/plain';
        $part->filename    = 'notes.txt';
        $part->disposition = 'attachment';
        $part->isInline    = false;
        $message->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

        $this->drafts->save($message, $this->account);

        self::assertTrue((bool) $message->hasAttachments);
    }

    // ── first save versus autosave ────────────────────────────────────────

    /**
     * The only moment a first save can be told from an autosave of the same
     * draft, and the whole reason storeAndThread() answers with a boolean:
     * afterwards every call looks identical, and a client would be handed
     * "created" for an id it already holds.
     */
    public function testOnlyTheFirstSaveMintsTheRow(): void
    {
        $message = $this->draft();

        self::assertTrue($this->drafts->storeAndThread($message, $this->account));

        $id = $message->id;

        self::assertFalse($this->drafts->storeAndThread($message, $this->account));
        self::assertSame($id, $message->id, 'the second save wrote a second draft');
    }

    // ── the plain-text body ───────────────────────────────────────────────

    /**
     * The draft snippet in the conversation list, and the text/plain part of
     * the mail when it goes out. Only the user's own writing: the quoted
     * original underneath it is marked by ReplyDraftBuilder and cut here, or
     * every reply would preview as the message it answers.
     */
    public function testOnlyTheUsersOwnWritingBecomesThePlainTextBody(): void
    {
        $text = $this->drafts->plainTextBody(
            '<p>Yes, Tuesday works.</p><div data-quoted="1">On Monday, Katharina wrote:'
            . '<blockquote>Does Tuesday work?</blockquote></div>',
        );

        self::assertSame('Yes, Tuesday works.', $text);
    }

    /** Drafts written before data-quoted existed are still cut correctly. */
    public function testABareBlockquoteIsTreatedAsAQuotedOriginal(): void
    {
        $text = $this->drafts->plainTextBody('<p>Sounds good.</p><blockquote>The original</blockquote>');

        self::assertSame('Sounds good.', $text);
    }

    /**
     * A signature that wraps its name in a blockquote is still the signature
     * (reported from the milestone build). The cut above took that blockquote
     * for the quoted original, so the text part ended before the signature —
     * and in a reply, before everything the quote was meant to follow.
     */
    public function testABlockquoteInTheSignatureIsNotTakenForTheQuote(): void
    {
        $text = $this->drafts->plainTextBody(
            '<p>Yes, Tuesday works.</p>'
            . '<div class="pl-signature" data-pl-signature><p>Kind regards,</p><blockquote style="margin:0"><p>Ada Lovelace</p></blockquote></div>'
            . '<div data-quoted="1">On Monday, Katharina wrote:<blockquote>Does Tuesday work?</blockquote></div>',
        );

        self::assertSame("Yes, Tuesday works.\nKind regards,\nAda Lovelace", $text);
    }

    /** Chromium and Safari indent with a blockquote; the text part used to end there. */
    public function testIndentedTextIsNotTakenForTheQuote(): void
    {
        $text = $this->drafts->plainTextBody(
            '<div>Before</div>'
            . '<blockquote style="margin: 0 0 0 40px; border: none; padding: 0px;"><blockquote style="margin: 0 0 0 40px; border: none; padding: 0px;"><div>indented</div></blockquote></blockquote>'
            . '<div>After</div>'
            . '<div data-quoted="1">On Monday, Katharina wrote:<blockquote>Does Tuesday work?</blockquote></div>',
        );

        self::assertSame("Before\nindented\nAfter", $text);
    }

    /** A quote the writer made is their text: it stays, and so does what follows it. */
    public function testAQuoteTheWriterMadeStaysInThePlainText(): void
    {
        $text = $this->drafts->plainTextBody(
            '<div>Please answer this:</div>'
            . '<blockquote data-pl-quote="1" style="border-left:3px solid #ccc"><div>Hello &amp; thanks</div><ol><li>red</li><li>blue</li></ol></blockquote>'
            . '<div>Then call me.</div>'
            . '<div data-quoted="1">On Monday, Katharina wrote:<blockquote>Does Tuesday work?</blockquote></div>',
        );

        self::assertSame("Please answer this:\n> Hello & thanks\n> red\n> blue\nThen call me.", $text);
    }

    public function testSavingKeepsTheMarkOfAQuoteTheWriterMade(): void
    {
        $message           = $this->draft();
        $message->bodyHtml = '<blockquote data-pl-quote="1"><div>mine</div></blockquote>';

        $this->drafts->save($message, $this->account);

        self::assertStringContainsString('data-pl-quote', (string) $message->bodyHtml);
        self::assertSame('> mine', $message->bodyText);
    }

    public function testLineBreaksSurviveAsLineBreaks(): void
    {
        self::assertSame("one\ntwo", $this->drafts->plainTextBody('<p>one<br>two</p>'));
    }

    /**
     * Null rather than an empty string: an empty draft has no snippet, and ''
     * would put a blank line in the conversation list where nothing belongs.
     */
    public function testABodyWithNoWritingInItHasNoPlainText(): void
    {
        self::assertNull($this->drafts->plainTextBody(null));
        self::assertNull($this->drafts->plainTextBody('   '));
        self::assertNull($this->drafts->plainTextBody('<p><br></p>'));
    }

    // ── inline images ─────────────────────────────────────────────────────

    /**
     * The round trip that decides whether an inline image survives the post.
     *
     * The compose window can only render an image it can fetch, so the editor
     * holds the attachment route; a recipient can only render one that is
     * embedded, so the wire has to hold `cid:`. Saving is where the one turns
     * into the other, and it has to happen on every save rather than only on
     * send — otherwise the autosaved draft, and the copy JMAP publishes to
     * every other client, points at a URL only a logged-in plMail session can
     * follow.
     */
    public function testAnInlineImageIsStoredAsACidReference(): void
    {
        $message = $this->draft();
        $part    = $this->inlinePart($message, 'logo-1@plmail');

        $message->bodyHtml = '<p>See:</p>'
            . '<img src="/mail/attachment/' . $part->id . '" data-cid="logo-1@plmail" style="max-width:100%">';

        $this->drafts->save($message, $this->account);

        self::assertStringContainsString('src="cid:logo-1@plmail"', (string) $message->bodyHtml);
        self::assertStringNotContainsString('/mail/attachment/', (string) $message->bodyHtml);

        // …and what the app itself renders resolves back to the route, so the
        // draft in the conversation is not a broken image.
        self::assertStringContainsString(
            '/mail/attachment/' . $part->id,
            (string) $message->bodyHtmlSafe,
        );
    }

    /**
     * Idempotent: autosave runs on every keystroke, and a body already
     * rewritten must not become `cid:cid:…` on the next pass.
     */
    public function testSavingAnAlreadyRewrittenBodyChangesNothing(): void
    {
        $message = $this->draft();
        $this->inlinePart($message, 'logo-2@plmail');

        $message->bodyHtml = '<img src="cid:logo-2@plmail" data-cid="logo-2@plmail">';

        $this->drafts->save($message, $this->account);
        $once = $message->bodyHtml;

        $this->drafts->save($message, $this->account);

        self::assertSame($once, $message->bodyHtml);
    }

    /**
     * An image the user pasted a link to is theirs, not ours. Without a
     * data-cid there is no part behind it, and rewriting it would turn a
     * working remote image into a reference to nothing.
     */
    public function testARemoteImageIsLeftAlone(): void
    {
        $message           = $this->draft();
        $message->bodyHtml = '<img src="https://example.test/banner.png">';

        $this->drafts->save($message, $this->account);

        self::assertStringContainsString('https://example.test/banner.png', (string) $message->bodyHtml);
    }

    /** The snippet is derived from the same HTML, so an image adds nothing. */
    public function testAnInlineImageDoesNotLeakIntoThePlainTextBody(): void
    {
        $message = $this->draft();
        $this->inlinePart($message, 'logo-3@plmail');

        $message->bodyHtml = '<p>Have a look.</p><img src="cid:logo-3@plmail" data-cid="logo-3@plmail">';

        $this->drafts->save($message, $this->account);

        self::assertSame('Have a look.', $message->bodyText);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private function inlinePart(Message $message, string $contentId): MessagePart
    {
        $this->em->persist($message);
        $this->em->flush();

        $part              = new MessagePart();
        $part->message     = $message;
        $part->contentType = 'image/png';
        $part->filename    = 'logo.png';
        $part->disposition = 'inline';
        $part->contentId   = $contentId;
        $part->isInline    = true;
        $part->storagePath = 'inline/logo.png';

        $message->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }


    /**
     * The From picker exists to let somebody send as an alias, and until now it
     * did not work: the address it chose was written onto the message and then
     * overwritten with the account's own one line later, inside this class. The
     * mail went out as the primary address and nothing anywhere said so.
     */
    public function testADraftKeepsTheSenderItWasSavedWith(): void
    {
        $message = $this->draft();

        $this->drafts->save($message, $this->account, 'alias@example.test');

        self::assertSame('alias@example.test', $message->fromAddress);
    }

    /**
     * A caller with no From picker — JmapDraftWriter, and the send path before
     * a token is resolved — still gets the account's own address.
     */
    public function testADraftWithNoChosenSenderFallsBackToTheAccount(): void
    {
        $message = $this->draft();

        $this->drafts->save($message, $this->account);

        self::assertSame($this->account->email, $message->fromAddress);
    }

    private function draft(): Message
    {
        $message                 = new Message();
        $message->account        = $this->account;
        $message->subject        = 'Persister fixture';
        $message->bodyHtml       = '<p>Body</p>';
        $message->hasAttachments = false;
        $message->messageId      = sprintf('<persister-%s@example.test>', uniqid('', true));

        return $message;
    }

    private function seed(): void
    {
        $user            = new User();
        $user->email     = 'persister-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Draft';
        $user->nameLast  = 'Persister';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $email = 'persister-fixture-' . uniqid('', true) . '@example.test';

        $this->account                 = new Account();
        $this->account->usr            = $user;
        $this->account->email          = $email;
        $this->account->username       = $email;
        $this->account->imapHost       = 'localhost';
        $this->account->imapPort       = 993;
        $this->account->imapEncryption = 'ssl';
        $this->account->smtpHost       = 'localhost';
        $this->account->smtpPort       = 587;
        $this->account->smtpEncryption = 'starttls';
        $this->account->password       = 'x';
        $this->account->authType       = 'password';
        $this->account->mailEnabled    = true;
        $this->em->persist($this->account);

        $mailbox                = new Mailbox();
        $mailbox->account       = $this->account;
        $mailbox->name          = 'INBOX';
        $mailbox->fullPath      = 'INBOX';
        $mailbox->isSyncEnabled = true;
        $mailbox->isIdleEnabled = false;
        $this->em->persist($mailbox);

        $this->em->flush();

        $user->addAccount($this->account);
    }
}

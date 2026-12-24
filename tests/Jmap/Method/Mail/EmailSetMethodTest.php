<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageFlag;
use App\Entity\Mail\Message;
use App\Jmap\Mapper\EmailMapper;
use App\Jmap\Method\Mail\EmailSetMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Tests\Jmap\JmapTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "Email/set" — how every JMAP client creates, updates and destroys mail.
 *
 * Most of what follows is not the happy path. Three of this method's decisions
 * are surprising enough that the Android client documented them after probing a
 * live server, and each one is surprising in a way that costs a client a bug if
 * it assumes the obvious instead:
 *
 * 1. **create always writes a draft**, whatever `mailboxIds` says. There is one
 *    creation path and it is the composer's, so a client cannot inject mail.
 * 2. **destroy adds Trash and removes Inbox**, which for a draft means it stays
 *    in Drafts. Right for received mail, startling for a draft.
 * 3. **`attachments` is a whole value on both create and update**, and an
 *    unresolvable blobId is refused on either. It used to be accepted and
 *    dropped on an update; EmailSetAttachmentsTest is where that now lives.
 *
 * The response shape is asserted throughout rather than "it did not throw": a
 * /set answers per-id maps, and a client reads `notUpdated[id].type` to decide
 * what to do next.
 */
final class EmailSetMethodTest extends JmapTestCase
{
    private EmailSetMethod $method;

    protected function setUp(): void
    {
        parent::setUp();

        $this->method = self::getContainer()->get(EmailSetMethod::class);
    }

    public function testItIsNamedEmailSet(): void
    {
        self::assertSame('Email/set', $this->method->name());
    }

    // ── create is the composer, and only the composer ─────────────────────

    /**
     * The documented surprise: a create names Inbox and lands in Drafts.
     *
     * JmapDraftWriter is the only creation path this method has, so "create an
     * Email" means "save a draft" and nothing else. A client that believed
     * `mailboxIds` would think it had injected received mail, and would then be
     * unable to explain why the message carries `$draft`.
     */
    public function testCreateFilesIntoDraftsWhateverMailboxIdsSays(): void
    {
        $inboxId = $this->mailboxIdFor(LabelRole::Inbox);

        $result = $this->handle([
            'create' => ['c1' => ['subject' => 'Filed where?', 'mailboxIds' => [$inboxId => true]]],
        ]);

        $message = $this->messageFrom($result, 'c1');

        self::assertSame(['drafts'], $this->rolesOn($message));
        self::assertTrue($message->hasFlag(MessageFlag::DRAFT));
    }

    /**
     * The spec requires the server-set properties back, because the client
     * cannot compute any of them and needs the id to do anything at all.
     */
    public function testCreateReturnsTheServerSetProperties(): void
    {
        $result = $this->handle(['create' => ['c1' => ['subject' => 'Hello']]]);

        $created = (array) $result['created'];

        self::assertArrayHasKey('c1', $created);
        self::assertArrayHasKey('id', $created['c1']);
        self::assertSame('m-'.$created['c1']['id'], $created['c1']['blobId']);
        self::assertNotNull($created['c1']['threadId'], 'a draft is threaded on creation');
        self::assertArrayHasKey('size', $created['c1']);
    }

    /** "#creationId" only resolves if the creation was recorded on the context. */
    public function testCreateRecordsTheCreationIdForLaterCallsInTheSameRequest(): void
    {
        $context = $this->context();

        $result = $this->method->handle(
            ['accountId' => $this->accountId(), 'create' => ['c1' => ['subject' => 'Referable']]],
            $context,
        );

        self::assertSame(
            ((array) $result['created'])['c1']['id'],
            $context->resolveId('#c1'),
        );
    }

    public function testCreateStoresTheHtmlBodyFromBodyValues(): void
    {
        $result = $this->handle([
            'create' => ['c1' => [
                'subject' => 'With a body',
                'htmlBody' => [['partId' => 'h1', 'type' => 'text/html']],
                'bodyValues' => ['h1' => ['value' => '<p>Written on the phone</p>']],
            ]],
        ]);

        self::assertStringContainsString('Written on the phone', (string) $this->messageFrom($result, 'c1')->bodyHtml);
    }

    /**
     * pl_mail_android#33: a draft is served over JMAP from bodyHtmlSafe, and
     * the inbound allow-list behind it dropped every data- attribute. An app
     * reopening the draft could not find where the quote and the signature
     * begin, and loaded both into its editor as the person's own writing.
     */
    public function testADraftKeepsTheComposersMarkersInTheBodyItServes(): void
    {
        $result = $this->handle([
            'create' => ['c1' => [
                'htmlBody' => [['partId' => 'h1', 'type' => 'text/html']],
                'bodyValues' => ['h1' => ['value' => '<p>Mine</p><div data-pl-signature="1">Sig</div><div data-quoted="1">Theirs</div><div data-evil="1">x</div><script>alert(1)</script>']],
            ]],
        ]);

        $safe = (string) $this->messageFrom($result, 'c1')->bodyHtmlSafe;

        self::assertStringContainsString('data-quoted', $safe);
        self::assertStringContainsString('data-pl-signature', $safe);
        self::assertStringNotContainsString('data-evil', $safe);
        self::assertStringNotContainsString('<script', $safe);
    }

    /** The same on an update, which also stored the client's HTML unsanitised. */
    public function testAnUpdatedDraftBodyIsSanitisedAndKeepsItsMarkers(): void
    {
        $message = $this->messageFrom($this->handle([
            'create' => ['c1' => ['subject' => 'Draft']],
        ]), 'c1');

        $this->handle([
            'update' => [(string) $message->id => [
                'htmlBody' => [['partId' => 'h1', 'type' => 'text/html']],
                'bodyValues' => ['h1' => ['value' => '<p>Mine</p><div data-quoted="1">Theirs</div><script>alert(1)</script>']],
            ]],
        ]);

        self::assertStringNotContainsString('<script', (string) $message->bodyHtml);
        self::assertStringContainsString('data-quoted', (string) $message->bodyHtml);
        self::assertStringContainsString('data-quoted', (string) $message->bodyHtmlSafe);
    }

    /**
     * A text-only composer sends no HTML, and its text must not be able to
     * become markup on the way in.
     */
    public function testATextOnlyBodyIsEscapedIntoHtml(): void
    {
        $result = $this->handle([
            'create' => ['c1' => [
                'textBody' => [['partId' => 't1', 'type' => 'text/plain']],
                'bodyValues' => ['t1' => ['value' => '<script>alert(1)</script>']],
            ]],
        ]);

        $html = (string) $this->messageFrom($result, 'c1')->bodyHtml;

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
    }

    public function testCreateTranslatesJmapAddressesIntoStoredOnes(): void
    {
        $result = $this->handle([
            'create' => ['c1' => ['to' => [['name' => 'Ada', 'email' => 'ada@example.test']]]],
        ]);

        self::assertSame(
            [['name' => 'Ada', 'address' => 'ada@example.test']],
            $this->messageFrom($result, 'c1')->toAddresses,
        );
    }

    /**
     * #1237. A draft's replyTo is kept, on create and on update, and comes
     * back from Email/get, so a phone composer reopening the draft finds it.
     */
    public function testADraftsReplyToIsKeptAndCanBeChangedOrCleared(): void
    {
        $result  = $this->handle([
            'create' => ['c1' => ['replyTo' => [['name' => 'Team', 'email' => 'team@example.test']]]],
        ]);
        $message = $this->messageFrom($result, 'c1');

        self::assertSame([['name' => 'Team', 'address' => 'team@example.test']], $message->replyToAddresses);
        self::assertSame(
            [['name' => 'Team', 'email' => 'team@example.test']],
            self::getContainer()->get(EmailMapper::class)->toJmap($message, ['replyTo'])['replyTo'] ?? 'missing',
        );

        $this->handle(['update' => [(string) $message->id => ['replyTo' => [['email' => 'ann@example.test']]]]]);
        self::assertSame([['name' => null, 'address' => 'ann@example.test']], $message->replyToAddresses);

        $this->handle(['update' => [(string) $message->id => ['replyTo' => null]]]);
        self::assertNull($message->replyToAddresses);
    }

    /**
     * One bad create must not take the others down with it — the per-id maps
     * exist precisely so a batch reports partial success.
     */
    public function testABadCreateIsReportedPerIdAndTheOthersStillLand(): void
    {
        $result = $this->handle([
            'create' => [
                'bad' => ['to' => 'not-an-array-of-addresses'],
                'good' => ['subject' => 'Fine'],
            ],
        ]);

        self::assertSame('invalidProperties', ((array) $result['notCreated'])['bad']['type']);
        self::assertArrayHasKey('good', (array) $result['created']);
    }

    public function testACreateThatIsNotAnObjectIsRefusedForThatIdAlone(): void
    {
        $result = $this->handle(['create' => ['c1' => 'a string']]);

        self::assertSame('invalidProperties', ((array) $result['notCreated'])['c1']['type']);
    }

    /** A malformed "create" argument is a request-level mistake, not a per-id one. */
    public function testANonObjectCreateArgumentFailsTheWholeCall(): void
    {
        $this->expectException(MethodException::class);

        $this->handle(['create' => 'not a map at all']);
    }

    // ── update ────────────────────────────────────────────────────────────

    public function testUpdateAppliesAKeywordPatchAndReportsNull(): void
    {
        $message = $this->receivedMessage();

        $result = $this->handle([
            'update' => [(string) $message->id => ['keywords/$seen' => true]],
        ]);

        self::assertSame([(string) $message->id => null], (array) $result['updated']);
        self::assertNotNull($message->seenAt);
    }

    /**
     * `$draft` is in the IMAP flags mirror, which the sync layer owns. Clearing
     * it is accepted and ignored rather than refused, because that is exactly
     * what EmailSubmission/set's onSuccessUpdateEmail sends on every send.
     *
     * The cost is that a client cannot turn a draft into received mail, which
     * is the point — but it is told the write succeeded, so this is pinned as
     * the deliberate half of the trade rather than left to be rediscovered.
     */
    public function testTheDraftKeywordCannotBeRemovedByAKeywordsPatch(): void
    {
        $message = $this->draftMessage();

        $result = $this->handle([
            // An empty JSON object decodes to an empty PHP array, which is what
            // "replace the whole keyword map with nothing" arrives as.
            'update' => [(string) $message->id => ['keywords' => []]],
        ]);

        self::assertArrayHasKey((string) $message->id, (array) $result['updated']);
        self::assertTrue($message->hasFlag(MessageFlag::DRAFT), '$draft was cleared after all');
    }

    /**
     * Removing the last mailbox is refused: an Email with no mailbox is
     * reachable from no list, which is a delete by another name and this
     * method has no delete.
     */
    // ── archiving marks read, for somebody who asked for that (#1242) ─────

    /**
     * The two shapes the apps send: iOS always names Archive, Android only
     * where the mail would otherwise be in no mailbox.
     *
     * @return iterable<string, array{bool}>
     */
    public static function waysAppsArchive(): iterable
    {
        yield 'into Archive'          => [true];
        yield 'out of the Inbox only' => [false];
    }

    #[DataProvider('waysAppsArchive')]
    public function testArchivingFromAnAppMarksReadAndPuttingItBackUndoesThat(bool $namesArchive): void
    {
        $this->user->archiveMarksRead = true;
        $message = $this->receivedMessage();
        $message->addLabel($this->customLabel('Work'));
        $this->em->flush();
        $inbox   = $this->mailboxIdFor(LabelRole::Inbox);
        $archive = $this->mailboxIdFor(LabelRole::Archive);

        $result = $this->patch($message, ['mailboxIds/'.$inbox => null] + ($namesArchive ? ['mailboxIds/'.$archive => true] : []));

        self::assertNotNull($message->seenAt);
        self::assertSame(['keywords' => ['$seen' => true]], $result, 'the client did not ask for it, so it is told');

        $result = $this->patch($message, ['mailboxIds/'.$inbox => true, 'mailboxIds/'.$archive => null]);

        self::assertNull($message->seenAt);
        self::assertEquals(['keywords' => new \stdClass()], $result);
        self::assertContains('inbox', $this->rolesOn($message));
    }

    public function testArchivingFromAnAppLeavesItUnreadForSomebodyWhoNeverAsked(): void
    {
        $message = $this->receivedMessage();

        self::assertNull($this->patch($message, $this->archivePatch()));
        self::assertNull($message->seenAt);
        self::assertSame(['archive'], $this->rolesOn($message), 'presence companion: it was archived');
    }

    /** Filed under a label or thrown away is not archived, on the web either. */
    public function testLeavingTheInboxForAnythingButArchiveMarksNothing(): void
    {
        $this->user->archiveMarksRead = true;
        $inbox = $this->mailboxIdFor(LabelRole::Inbox);
        $work  = (string) $this->customLabel('Work')->bindingFor($this->account)?->id;

        foreach ([$work, $this->mailboxIdFor(LabelRole::Trash), $this->mailboxIdFor(LabelRole::Spam)] as $target) {
            $message = $this->receivedMessage();

            self::assertNull($this->patch($message, ['mailboxIds/'.$inbox => null, 'mailboxIds/'.$target => true]));
            self::assertNull($message->seenAt);
        }
    }

    /** What the client says about reading wins, and is not taken back later. */
    public function testAnExplicitReadStateWins(): void
    {
        $this->user->archiveMarksRead = true;
        $back = ['mailboxIds/'.$this->mailboxIdFor(LabelRole::Inbox) => true, 'mailboxIds/'.$this->mailboxIdFor(LabelRole::Archive) => null];

        $kept = $this->receivedMessage();
        self::assertNull($this->patch($kept, $this->archivePatch() + ['keywords/$seen' => null]));
        self::assertNull($kept->seenAt);

        $read = $this->receivedMessage();
        $this->patch($read, $this->archivePatch());
        $this->patch($read, ['keywords/$seen' => true]);
        self::assertNull($this->patch($read, $back));
        self::assertNotNull($read->seenAt, 'the person read it in between');
    }

    /** Mail that was read before stays read when it comes back. */
    public function testPuttingBackMailThatWasReadBeforeLeavesItRead(): void
    {
        $this->user->archiveMarksRead = true;
        $message = $this->receivedMessage();
        $this->patch($message, ['keywords/$seen' => true]);

        self::assertNull($this->patch($message, $this->archivePatch()));
        self::assertNull($this->patch($message, ['mailboxIds/'.$this->mailboxIdFor(LabelRole::Inbox) => true]));
        self::assertNotNull($message->seenAt);
    }

    public function testRemovingTheLastMailboxIsRefused(): void
    {
        $message = $this->receivedMessage();
        $inboxId = $this->mailboxIdFor(LabelRole::Inbox);

        $result = $this->handle([
            'update' => [(string) $message->id => ['mailboxIds/'.$inboxId => null]],
        ]);

        $error = ((array) $result['notUpdated'])[(string) $message->id];

        self::assertSame('invalidProperties', $error['type']);
        self::assertStringContainsString('at least one Mailbox', $error['description']);
        self::assertSame(['inbox'], $this->rolesOn($message), 'the message was mutated before the refusal');
    }

    public function testAnUnknownEmailIsNotUpdated(): void
    {
        $result = $this->handle(['update' => ['999999' => ['keywords/$seen' => true]]]);

        self::assertSame('notFound', ((array) $result['notUpdated'])['999999']['type']);
    }

    /**
     * A creation-id key in an update map does NOT resolve, unlike every other
     * /set method here — Identity, Mailbox and PushSubscription all call
     * JmapContext::resolveId() and this one does not.
     *
     * Pinned as the current answer rather than endorsed. It is an
     * inconsistency, and a client that wrote a draft and patched it by
     * "#creationId" in the same request gets notFound for a message that
     * demonstrably exists.
     */
    public function testACreationIdInAnUpdateMapIsNotFound(): void
    {
        $context = $this->context();

        $result = $this->method->handle(
            [
                'accountId' => $this->accountId(),
                'create' => ['c1' => ['subject' => 'Just made']],
                'update' => ['#c1' => ['keywords/$seen' => true]],
            ],
            $context,
        );

        self::assertArrayHasKey('c1', (array) $result['created']);
        self::assertSame('notFound', ((array) $result['notUpdated'])['#c1']['type']);
    }

    public function testAPatchThatIsNotAnObjectIsAnInvalidPatch(): void
    {
        $message = $this->receivedMessage();

        $result = $this->handle(['update' => [(string) $message->id => 'nope']]);

        self::assertSame('invalidPatch', ((array) $result['notUpdated'])[(string) $message->id]['type']);
    }

    public function testAnUnknownPropertyIsRefusedForThatEmail(): void
    {
        $message = $this->receivedMessage();

        $result = $this->handle([
            'update' => [(string) $message->id => ['receivedAt' => '2020-01-01T00:00:00Z']],
        ]);

        self::assertSame('invalidPatch', ((array) $result['notUpdated'])[(string) $message->id]['type']);
    }

    // ── attachments ───────────────────────────────────────────────────────

    /**
     * An unresolvable blobId is refused on an update, and the rest of the patch
     * goes down with it.
     *
     * This used to be the opposite: `attachments` was in
     * EmailPatchApplier::DRAFT_PROPERTIES so the patch was accepted, and
     * JmapDraftWriter::update() never read the key, so the call answered
     * `updated` while storing nothing — the worst available outcome, because a
     * client that is told it succeeded has nothing to fall back to. The whole
     * behaviour now lives in EmailSetAttachmentsTest; what is pinned here is
     * the wire shape a batch caller reads.
     */
    public function testAnUnresolvableBlobIsRefusedOnAnUpdate(): void
    {
        $message = $this->draftMessage();

        $result = $this->handle([
            'update' => [(string) $message->id => [
                'subject' => 'Now with a file',
                'attachments' => [['blobId' => 'u-999999', 'name' => 'notes.txt', 'type' => 'text/plain']],
            ]],
        ]);

        self::assertSame('invalidProperties', ((array) $result['notUpdated'])[(string) $message->id]['type']);
        self::assertNotSame('Now with a file', $message->subject, 'the rest of the patch applied anyway');
        self::assertCount(0, $message->messageParts);
        self::assertFalse((bool) $message->hasAttachments);
    }

    /** The same blobId on a create is refused in the same words. */
    public function testTheSameUnresolvableBlobIsRefusedOnACreate(): void
    {
        $result = $this->handle([
            'create' => ['c1' => [
                'subject' => 'Now with a file',
                'attachments' => [['blobId' => 'u-999999', 'name' => 'notes.txt']],
            ]],
        ]);

        self::assertSame('invalidProperties', ((array) $result['notCreated'])['c1']['type']);
        self::assertNull(
            $this->em->getRepository(Message::class)->findOneBy(['subject' => 'Now with a file']),
            'notCreated, but the draft was saved anyway — the client has no id to ever delete it by',
        );
    }

    // ── destroy is a move to Trash ────────────────────────────────────────

    public function testDestroyMovesReceivedMailToTrashAndOutOfTheInbox(): void
    {
        $message = $this->receivedMessage();

        $result = $this->handle(['destroy' => [(string) $message->id]]);

        self::assertSame([(string) $message->id], $result['destroyed']);
        self::assertSame(['trash'], $this->rolesOn($message));
    }

    /**
     * The documented surprise: destroying a draft leaves it in Drafts.
     *
     * destroy adds Trash and removes *Inbox*, and a draft never had Inbox, so
     * it comes back in both Drafts and Trash and keeps appearing in the drafts
     * list. Deliberate — "destroy means move to Trash" is a product rule — but
     * the obvious call does the wrong thing, so a client discards a draft with
     * an explicit mailboxIds patch instead.
     */
    public function testDestroyingADraftLeavesItInDrafts(): void
    {
        $message = $this->draftMessage();

        $result = $this->handle(['destroy' => [(string) $message->id]]);

        self::assertSame([(string) $message->id], $result['destroyed']);
        self::assertSame(['drafts', 'trash'], $this->rolesOn($message));
    }

    /** The row survives, because the provider still holds the mail. */
    public function testDestroyKeepsTheRow(): void
    {
        $message = $this->receivedMessage();
        $id = (int) $message->id;

        $this->handle(['destroy' => [(string) $id]]);
        $this->em->clear();

        self::assertNotNull($this->em->find(\App\Entity\Mail\Message::class, $id));
    }

    public function testAnUnknownEmailIsNotDestroyed(): void
    {
        $result = $this->handle(['destroy' => ['999999']]);

        self::assertSame('notFound', ((array) $result['notDestroyed'])['999999']['type']);
    }

    /** Guessing an id from another account must reach nothing. */
    public function testANonNumericIdIsNotFoundRatherThanAnError(): void
    {
        $result = $this->handle(['destroy' => ['../../etc/passwd']]);

        self::assertSame('notFound', ((array) $result['notDestroyed'])['../../etc/passwd']['type']);
    }

    // ── state ─────────────────────────────────────────────────────────────

    /**
     * ifInState is a client's only defence against a lost update, so a stale
     * token has to fail the whole call rather than a single id.
     */
    public function testAStaleIfInStateFailsTheWholeCall(): void
    {
        $this->expectException(MethodException::class);

        $this->handle([
            'ifInState' => 'definitely-not-the-current-state',
            'update' => [],
        ]);
    }

    public function testACreateAdvancesTheEmailState(): void
    {
        $result = $this->handle(['create' => ['c1' => ['subject' => 'Moves the state']]]);

        self::assertNotSame($result['oldState'], $result['newState']);
    }

    /** A call that changes nothing must not move the state token. */
    public function testANoOpCallLeavesTheStateWhereItWas(): void
    {
        $result = $this->handle([]);

        self::assertSame($result['oldState'], $result['newState']);
    }

    /**
     * Empty JMAP maps must serialise as {} and empty lists as [], which is
     * why the method returns \stdClass rather than [] for the maps — json_encode
     * turns an empty PHP array into "[]" and clients typed against the spec
     * reject that.
     */
    public function testEmptyResultMapsSerialiseAsObjectsAndDestroyedAsAList(): void
    {
        $encoded = json_encode($this->handle([]), JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"created":{}', $encoded);
        self::assertStringContainsString('"notCreated":{}', $encoded);
        self::assertStringContainsString('"updated":{}', $encoded);
        self::assertStringContainsString('"notUpdated":{}', $encoded);
        self::assertStringContainsString('"notDestroyed":{}', $encoded);
        self::assertStringContainsString('"destroyed":[]', $encoded);
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /** @return array<string, bool|null> */
    private function archivePatch(): array
    {
        return [
            'mailboxIds/'.$this->mailboxIdFor(LabelRole::Inbox)   => null,
            'mailboxIds/'.$this->mailboxIdFor(LabelRole::Archive) => true,
        ];
    }

    /**
     * @param array<string, mixed> $patch
     *
     * @return array<string, mixed>|null what the answer says beside the patch
     */
    private function patch(Message $message, array $patch): ?array
    {
        $result = $this->handle(['update' => [(string) $message->id => $patch]]);

        self::assertEquals(new \stdClass(), $result['notUpdated']);

        return ((array) $result['updated'])[(string) $message->id];
    }

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function handle(array $arguments, ?JmapContext $context = null): array
    {
        return $this->method->handle(
            $arguments + ['accountId' => $this->accountId()],
            $context ?? $this->context(),
        );
    }

    /**
     * @param array<string,mixed> $result
     */
    private function messageFrom(array $result, string $creationId): \App\Entity\Mail\Message
    {
        $created = (array) $result['created'];

        self::assertArrayHasKey($creationId, $created, 'the create was refused: '.json_encode($result['notCreated']));

        $message = $this->em->find(\App\Entity\Mail\Message::class, (int) $created[$creationId]['id']);

        self::assertNotNull($message);

        return $message;
    }

    /**
     * A draft created over JMAP has to show up in Drafts, which sounds obvious
     * and was not true. ThreadLabelSynchronizer rebuilds a thread's labels from
     * the messages the thread can see, the threader attaches a message by its
     * owning side only, so the draft was invisible to the rebuild and the
     * Drafts label it had just been given was taken straight back off.
     */
    public function testADraftCreatedOverJmapKeepsItsThreadInDrafts(): void
    {
        $result = $this->handle(['create' => ['d1' => [
            'mailboxIds' => [$this->mailboxIdFor(LabelRole::Drafts) => true],
            'subject'    => 'Kept in drafts',
            'keywords'   => ['$draft' => true],
        ]]]);

        self::assertArrayHasKey('d1', (array) $result['created'], json_encode($result['notCreated'] ?? []));

        $message = $this->em->find(Message::class, (int) ((array) $result['created'])['d1']['id']);
        self::assertNotNull($message);
        $thread  = $message->thread;

        self::assertNotNull($thread, 'the draft was not threaded at all');

        $roles = [];

        foreach ($thread->labels as $label) {
            $roles[] = $label->role?->value;
        }

        self::assertContains('drafts', $roles, 'the thread lost the Drafts label it was just given');
    }

}

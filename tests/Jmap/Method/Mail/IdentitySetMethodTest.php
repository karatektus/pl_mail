<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Mail;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Jmap\Method\Mail\IdentityGetMethod;
use App\Jmap\Method\Mail\IdentitySetMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Tests\Jmap\JmapTestCase;

/**
 * "Identity/set" — the addresses a client may send from.
 *
 * An Identity is a plMail EmailAlias, and RFC 8621's Identity object is larger
 * than an alias: replyTo, bcc, a text signature and an HTML signature.
 *
 * Signatures ARE stored now — in the same setting the composer and the settings
 * panel read, so a signature written on a phone is what the browser signs with.
 * The round trip through Identity/get is pinned below, as is the sanitising:
 * this is HTML arriving over an API and going into every outgoing message.
 *
 * bcc is stored, as the address's default Bcc (#692), with plMail's
 * `bccInherited` saying which of its three states is meant; replyTo the same
 * way, as its default Reply-To (#1237). A property plMail cannot store is
 * REFUSED rather than accepted and dropped: a client told it saved one has no
 * way to discover the difference.
 *
 * The destroy rules are the other half. An alias the provider discovered is
 * not the client's to remove — it returns on the next sync, so honouring the
 * delete would produce a mailbox that resurrects a deleted identity and looks
 * broken.
 */
final class IdentitySetMethodTest extends JmapTestCase
{
    private IdentitySetMethod $method;
    private IdentityGetMethod $get;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->method = $container->get(IdentitySetMethod::class);
        $this->get    = $container->get(IdentityGetMethod::class);
    }

    public function testItIsNamedIdentitySet(): void
    {
        self::assertSame('Identity/set', $this->method->name());
    }

    // ── create ────────────────────────────────────────────────────────────

    public function testCreateAddsASendableIdentity(): void
    {
        $result = $this->handle([
            'create' => ['i1' => ['email' => 'Second@Example.Test', 'name' => 'Second Me']],
        ]);

        $created = ((array) $result['created'])['i1'];

        self::assertTrue($created['mayDelete'], 'a hand-added identity is the user\'s to remove');

        $identity = $this->identityById($created['id']);

        self::assertSame('second@example.test', $identity['email'], 'the address is normalised');
        self::assertSame('Second Me', $identity['name']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unstorableProperties(): iterable
    {
        // Server-set in RFC 8621 §6: a client does not decide it.
        yield 'mayDelete' => ['mayDelete'];
    }

    // ── signatures ────────────────────────────────────────────────────────

    /**
     * The round trip that makes the mobile client and the browser agree: what
     * Identity/set stored is what Identity/get publishes.
     */
    public function testASignatureSetOnCreateComesBackFromIdentityGet(): void
    {
        $result = $this->handle([
            'create' => ['i1' => [
                'email'         => 'signed@example.test',
                'htmlSignature' => '<p>Ada Lovelace</p>',
            ]],
        ]);

        $identity = $this->identityById(((array) $result['created'])['i1']['id']);

        self::assertSame('<p>Ada Lovelace</p>', $identity['htmlSignature']);
        self::assertSame('Ada Lovelace', $identity['textSignature']);
    }

    public function testASignatureSetOnUpdateComesBackFromIdentityGet(): void
    {
        $alias = $this->alias('signed@example.test');

        $this->handle(['update' => [(string) $alias->id => ['htmlSignature' => '<p>Ada</p>']]]);

        self::assertSame('<p>Ada</p>', $this->identityById((string) $alias->id)['htmlSignature']);
    }

    /**
     * HTML arriving over an API, on its way into every message this address
     * sends. It goes through the same allow-list as inbound mail.
     */
    public function testASignatureIsSanitisedBeforeItIsStored(): void
    {
        $alias = $this->alias('signed@example.test');

        $this->handle(['update' => [(string) $alias->id => [
            'htmlSignature' => '<p>Ada</p><script>alert(1)</script>',
        ]]]);

        $stored = $this->identityById((string) $alias->id)['htmlSignature'];

        self::assertStringNotContainsString('script', $stored);
        self::assertStringContainsString('Ada', $stored);
    }

    /**
     * A plain-text signature is text, not markup — a client that sends
     * "<b>Ada</b>" in textSignature means those nine characters.
     */
    public function testATextSignatureIsEscapedRatherThanParsed(): void
    {
        $alias = $this->alias('signed@example.test');

        $this->handle(['update' => [(string) $alias->id => ['textSignature' => "<b>Ada</b>\nAcme"]]]);

        $identity = $this->identityById((string) $alias->id);

        self::assertStringContainsString('&lt;b&gt;', $identity['htmlSignature']);
        self::assertSame("<b>Ada</b>\nAcme", $identity['textSignature']);
    }

    /**
     * An explicitly empty signature is an ANSWER — this address signs with
     * nothing — and must survive as one rather than falling back to the
     * account signature. That is the same presence-versus-value distinction
     * the settings panel's "use the account signature" box expresses.
     */
    public function testAnEmptySignatureMeansThisAddressSignsWithNothing(): void
    {
        $alias = $this->alias('unsigned@example.test');

        $this->account->setSetting(\App\Entity\Mail\Account::SETTING_SIGNATURE, '<p>Account wide</p>');
        $this->em->flush();

        self::assertSame(
            '<p>Account wide</p>',
            $this->identityById((string) $alias->id)['htmlSignature'],
            'with no key of its own the alias inherits',
        );

        $this->handle(['update' => [(string) $alias->id => ['htmlSignature' => '']]]);

        self::assertSame('', $this->identityById((string) $alias->id)['htmlSignature']);
    }

    /**
     * A patch that says nothing about the signature leaves it alone. RFC 8620
     * updates are patches, and renaming an identity is not a statement about
     * how it signs.
     */
    public function testAPatchThatDoesNotMentionTheSignatureLeavesItAlone(): void
    {
        $alias = $this->alias('signed@example.test');

        $this->handle(['update' => [(string) $alias->id => ['htmlSignature' => '<p>Ada</p>']]]);
        $this->handle(['update' => [(string) $alias->id => ['name' => 'Renamed']]]);

        self::assertSame('<p>Ada</p>', $this->identityById((string) $alias->id)['htmlSignature']);
    }

    /**
     * Refused, not dropped. The refusal even names the property, because
     * "invalidProperties" alone leaves a client guessing which field it may
     * not send.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unstorableProperties')]
    public function testAPropertyPlmailCannotStoreIsRefusedByName(string $property): void
    {
        $result = $this->handle([
            'create' => ['i1' => ['email' => 'new@example.test', $property => 'something']],
        ]);

        $error = ((array) $result['notCreated'])['i1'];

        self::assertSame('invalidProperties', $error['type']);
        self::assertStringContainsString($property, $error['description']);
        self::assertCount(0, $this->account->aliases);
    }

    public function testAnAddressThatIsNotAMailboxIsRefused(): void
    {
        $result = $this->handle(['create' => ['i1' => ['email' => 'not an address']]]);

        self::assertSame('invalidProperties', ((array) $result['notCreated'])['i1']['type']);
    }

    public function testANonStringAddressIsRefused(): void
    {
        $result = $this->handle(['create' => ['i1' => ['email' => ['a@example.test']]]]);

        self::assertSame('invalidProperties', ((array) $result['notCreated'])['i1']['type']);
    }

    /**
     * Uniqueness is enforced here rather than left to the unique index, so the
     * client gets a SetError for that one id instead of the whole request
     * dying on a database constraint.
     */
    public function testADuplicateAddressIsRefused(): void
    {
        $this->alias('taken@example.test');

        $result = $this->handle(['create' => ['i1' => ['email' => 'TAKEN@example.test']]]);

        $error = ((array) $result['notCreated'])['i1'];

        self::assertSame('invalidProperties', $error['type']);
        self::assertStringContainsString('already an identity', $error['description']);
    }

    public function testANonObjectCreateArgumentFailsTheWholeCall(): void
    {
        $this->expectException(MethodException::class);

        $this->handle(['create' => 'not a map']);
    }

    // ── other names (#764) ────────────────────────────────────────────────

    /** An address the account has, under a name it does not send under yet, gains that name. */
    public function testCreatingAnIdentityForAKnownAddressUnderANewNameAddsTheName(): void
    {
        $alias = $this->alias('a@example.test', displayName: 'A');

        $result  = $this->handle(['create' => ['n1' => ['email' => 'a@example.test', 'name' => 'Arnaud']]]);
        $created = ((array) $result['created'])['n1'];

        self::assertSame(['Arnaud'], $alias->otherNames);
        self::assertNotSame((string) $alias->id, $created['id'], 'the name has an identity of its own');

        $listed = $this->identityById($created['id']);

        self::assertSame('Arnaud', $listed['name']);
        self::assertSame('a@example.test', $listed['email']);
        self::assertSame('A', $this->identityById((string) $alias->id)['name'], 'the address keeps its own identity');
    }

    /** A rename answers with the new id, because the old one now names nothing. */
    public function testRenamingANameIdentityGivesItANewId(): void
    {
        $alias = $this->alias('a@example.test', displayName: 'A');
        $alias->addOtherName('Arnaud');
        $this->em->flush();

        $old    = $this->idOfName('Arnaud');
        $result = $this->handle(['update' => [$old => ['name' => 'Arnie']]]);
        $new    = ((array) $result['updated'])[$old]['id'];

        self::assertSame(['Arnie'], $alias->otherNames);
        self::assertSame('Arnie', $this->identityById($new)['name']);
        self::assertSame($new, $this->idOfName('Arnie'));
    }

    public function testDestroyingANameIdentityTakesTheNameOffAndKeepsTheAddress(): void
    {
        $alias = $this->alias('a@example.test', EmailAliasSource::Provider, displayName: 'A');
        $alias->addOtherName('Arnaud');
        $this->em->flush();

        $id     = $this->idOfName('Arnaud');
        $result = $this->handle(['destroy' => [$id]]);

        self::assertSame([$id], $result['destroyed']);
        self::assertSame([], $alias->otherNames);
        self::assertCount(1, $this->account->aliases, 'the address itself stays, even one the provider gave');
    }

    // ── update ────────────────────────────────────────────────────────────

    public function testUpdateChangesTheDisplayName(): void
    {
        $alias = $this->alias('renamed@example.test', displayName: 'Before');

        $result = $this->handle(['update' => [(string) $alias->id => ['name' => 'After']]]);

        self::assertSame([(string) $alias->id => null], (array) $result['updated']);
        self::assertSame('After', $alias->displayName);
    }

    /**
     * "email" is create-only in the spec, and for good reason: repointing an
     * identity at another address would silently change who a client that
     * remembered the id sends as.
     */
    public function testTheAddressCannotBeChangedByAnUpdate(): void
    {
        $alias = $this->alias('fixed@example.test');

        $result = $this->handle(['update' => [(string) $alias->id => ['email' => 'moved@example.test']]]);

        self::assertSame('invalidProperties', ((array) $result['notUpdated'])[(string) $alias->id]['type']);
        self::assertSame('fixed@example.test', $alias->address);
    }

    public function testAnUnknownIdentityIsNotUpdated(): void
    {
        $result = $this->handle(['update' => ['999999' => ['name' => 'Nobody']]]);

        self::assertSame('notFound', ((array) $result['notUpdated'])['999999']['type']);
    }

    /** A creation id from earlier in the same request resolves to the new row. */
    public function testAnIdentityCreatedInThisRequestCanBeUpdatedByCreationId(): void
    {
        $context = $this->context();

        $result = $this->method->handle(
            [
                'accountId' => $this->accountId(),
                'create' => ['i1' => ['email' => 'fresh@example.test']],
                'update' => ['#i1' => ['name' => 'Named after the fact']],
            ],
            $context,
        );

        self::assertArrayHasKey('#i1', (array) $result['updated']);
        self::assertSame('Named after the fact', $this->identityById($context->resolveId('#i1') ?? '')['name']);
    }

    // ── destroy ───────────────────────────────────────────────────────────

    public function testDestroyRemovesAHandAddedIdentity(): void
    {
        $alias = $this->alias('temporary@example.test');
        $id = (string) $alias->id;

        $result = $this->handle(['destroy' => [$id]]);

        self::assertSame([$id], $result['destroyed']);
        self::assertCount(0, $this->account->aliases);
    }

    /**
     * The primary address is what the account sends as. Destroying it would
     * leave the account with nothing to put in a From header.
     */
    public function testThePrimaryIdentityCannotBeDestroyed(): void
    {
        $alias = $this->alias('primary@example.test', status: EmailAliasStatus::Primary);

        $result = $this->handle(['destroy' => [(string) $alias->id]]);

        self::assertSame('forbidden', ((array) $result['notDestroyed'])[(string) $alias->id]['type']);
        self::assertCount(1, $this->account->aliases);
    }

    /**
     * A provider-discovered alias comes back on the next sync, so deleting it
     * would be a change that undoes itself — the client would show a row it
     * had removed, with no event to explain the reappearance.
     */
    public function testAProviderDiscoveredIdentityCannotBeDestroyed(): void
    {
        $alias = $this->alias('sendas@example.test', source: EmailAliasSource::Provider);

        $result = $this->handle(['destroy' => [(string) $alias->id]]);

        $error = ((array) $result['notDestroyed'])[(string) $alias->id];

        self::assertSame('forbidden', $error['type']);
        self::assertStringContainsString('next sync', $error['description']);
    }

    public function testAnUnknownIdentityIsNotDestroyed(): void
    {
        $result = $this->handle(['destroy' => ['999999']]);

        self::assertSame('notFound', ((array) $result['notDestroyed'])['999999']['type']);
    }

    // ── state ─────────────────────────────────────────────────────────────

    public function testAStaleIfInStateFailsTheWholeCall(): void
    {
        $this->expectException(MethodException::class);

        $this->handle(['ifInState' => 'not-the-current-state', 'update' => []]);
    }

    public function testACreateAdvancesTheIdentityState(): void
    {
        $result = $this->handle(['create' => ['i1' => ['email' => 'moves-state@example.test']]]);

        self::assertNotSame($result['oldState'], $result['newState']);
    }

    // ── what Identity/get then shows ──────────────────────────────────────

    /**
     * An account with no alias rows still has an address to send from, so
     * Identity/get degrades to a synthetic identity for the account itself
     * rather than reporting that the user may send from nowhere.
     */
    public function testAnAccountWithNoAliasesReportsOneSyntheticIdentity(): void
    {
        $result = $this->get->handle(['accountId' => $this->accountId()], $this->context());

        self::assertCount(1, $result['list']);
        self::assertSame((string) $this->account->id, $result['list'][0]['id']);
        self::assertSame($this->account->email, $result['list'][0]['email']);
        self::assertFalse($result['list'][0]['mayDelete'], 'the account address is not deletable');
    }

    /**
     * mayDelete has to agree with what Identity/set will actually do, or a
     * client draws a delete button that always fails.
     */
    public function testMayDeleteMatchesWhatDestroyWillAllow(): void
    {
        $manual   = $this->alias('manual@example.test');
        $primary  = $this->alias('primary@example.test', status: EmailAliasStatus::Primary);
        $provider = $this->alias('provider@example.test', source: EmailAliasSource::Provider);

        $byId = [];

        foreach ($this->get->handle(['accountId' => $this->accountId()], $this->context())['list'] as $identity) {
            $byId[$identity['id']] = $identity['mayDelete'];
        }

        self::assertTrue($byId[(string) $manual->id]);
        self::assertFalse($byId[(string) $primary->id]);
        self::assertFalse($byId[(string) $provider->id]);
    }

    /**
     * RFC 8621 §6's `bcc` is the composer's Always Bcc (#692): the account's
     * list for an address with none of its own, null for one that says
     * nobody — so an app copies a mail to the same places the browser does.
     */
    public function testIdentityGetPublishesTheDefaultBcc(): void
    {
        $work     = $this->alias('work@example.test', status: EmailAliasStatus::Primary);
        $personal = $this->alias('personal@example.test');

        $this->account->setSetting(Account::SETTING_DEFAULT_BCC, ['backup@example.test']);
        $this->account->setSetting(Account::defaultBccAliasSetting((int) $personal->id), []);
        $this->em->flush();

        self::assertSame(
            [['name' => null, 'email' => 'backup@example.test']],
            $this->identityById((string) $work->id)['bcc'],
        );
        self::assertNull($this->identityById((string) $personal->id)['bcc']);
    }

    public function testIdentityGetSaysWhetherTheBccIsTheAccounts(): void
    {
        $inheriting = $this->alias('inherits@example.test');
        $own        = $this->alias('own@example.test');

        $this->account->setSetting(Account::defaultBccAliasSetting((int) $own->id), []);
        $this->em->flush();

        self::assertTrue($this->identityById((string) $inheriting->id)['bccInherited']);
        self::assertFalse($this->identityById((string) $own->id)['bccInherited']);
    }

    // ── default Bcc ───────────────────────────────────────────────────────

    public function testABccListSetOnUpdateIsTheAddresssOwn(): void
    {
        $alias = $this->alias('work@example.test');
        $this->account->setSetting(Account::SETTING_DEFAULT_BCC, ['backup@example.test']);
        $this->em->flush();

        $result = $this->handle(['update' => [(string) $alias->id => [
            'bcc' => [['name' => 'Boss', 'email' => 'Boss@Example.test'], ['email' => 'boss@example.test']],
        ]]]);

        self::assertArrayHasKey((string) $alias->id, (array) $result['updated']);

        $identity = $this->identityById((string) $alias->id);
        self::assertSame([['name' => null, 'email' => 'boss@example.test']], $identity['bcc']);
        self::assertFalse($identity['bccInherited']);
    }

    /**
     * The spec's null — no Bcc — is stored as the deliberate "nobody", so an
     * account-wide list does not come back in through the inheritance.
     */
    public function testANullBccMeansThisAddressBccsNobody(): void
    {
        $alias = $this->alias('quiet@example.test');
        $this->account->setSetting(Account::SETTING_DEFAULT_BCC, ['backup@example.test']);
        $this->em->flush();

        $this->handle(['update' => [(string) $alias->id => ['bcc' => null]]]);

        $identity = $this->identityById((string) $alias->id);
        self::assertNull($identity['bcc']);
        self::assertFalse($identity['bccInherited']);
    }

    public function testBccInheritedPutsTheAccountsListBack(): void
    {
        $alias = $this->alias('back@example.test');
        $this->account->setSetting(Account::SETTING_DEFAULT_BCC, ['backup@example.test']);
        $this->account->setSetting(Account::defaultBccAliasSetting((int) $alias->id), []);
        $this->em->flush();

        $this->handle(['update' => [(string) $alias->id => ['bccInherited' => true]]]);

        $identity = $this->identityById((string) $alias->id);
        self::assertSame([['name' => null, 'email' => 'backup@example.test']], $identity['bcc']);
        self::assertTrue($identity['bccInherited']);
    }

    /** As the Settings page's "override": an own list, starting from what was in force. */
    public function testBccInheritedFalseAloneStartsAnOwnListFromTheAccounts(): void
    {
        $alias = $this->alias('split@example.test');
        $this->account->setSetting(Account::SETTING_DEFAULT_BCC, ['backup@example.test']);
        $this->em->flush();

        $this->handle(['update' => [(string) $alias->id => ['bccInherited' => false]]]);

        self::assertSame(
            ['backup@example.test'],
            $this->account->getSetting(Account::defaultBccAliasSetting((int) $alias->id)),
        );
        self::assertFalse($this->identityById((string) $alias->id)['bccInherited']);
    }

    /**
     * @return iterable<string, array{array<string,mixed>}>
     */
    public static function badBcc(): iterable
    {
        yield 'not an address' => [['bcc' => [['email' => 'nope']]]];
        yield 'not a list' => [['bcc' => 'a@example.test']];
        yield 'inherit and a list' => [['bcc' => [['email' => 'a@example.test']], 'bccInherited' => true]];
        yield 'flag not a boolean' => [['bccInherited' => 'yes']];
        yield 'too many' => [['bcc' => array_map(static fn (int $i): array => ['email' => "a{$i}@example.test"], range(1, 11))]];
    }

    /**
     * @param array<string,mixed> $patch
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('badBcc')]
    public function testABccTheSettingsPageWouldRefuseIsRefused(array $patch): void
    {
        $alias = $this->alias('strict@example.test', displayName: 'Before');

        $result = $this->handle(['update' => [(string) $alias->id => $patch + ['name' => 'After']]]);

        self::assertSame('invalidProperties', ((array) $result['notUpdated'])[(string) $alias->id]['type']);
        self::assertNull($this->account->getSetting(Account::defaultBccAliasSetting((int) $alias->id)));
        // Nothing else in the patch was applied either.
        self::assertSame('Before', $alias->displayName);
    }

    public function testABccGivenOnCreateIsStored(): void
    {
        $result = $this->handle([
            'create' => ['i1' => ['email' => 'new@example.test', 'bcc' => [['email' => 'log@example.test']]]],
        ]);

        $id = ((array) $result['created'])['i1']['id'];

        self::assertSame([['name' => null, 'email' => 'log@example.test']], $this->identityById($id)['bcc']);
    }

    public function testACreateRefusedForItsBccLeavesNoAlias(): void
    {
        $result = $this->handle([
            'create' => ['i1' => ['email' => 'new@example.test', 'bcc' => [['email' => 'nope']]]],
        ]);

        self::assertSame('invalidProperties', ((array) $result['notCreated'])['i1']['type']);
        self::assertCount(0, $this->account->aliases);
    }

    // ── default Reply-To (#1237) ──────────────────────────────────────────

    /**
     * RFC 8621 §6's `replyTo` is the composer's default Reply-To: the
     * account's for an address with none of its own, null for one that says
     * none — so an app sends where replies go the way the browser does.
     */
    public function testIdentityGetPublishesTheDefaultReplyTo(): void
    {
        $work = $this->alias('work@example.test', status: EmailAliasStatus::Primary);
        $team = $this->alias('team@example.test');

        $this->account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);
        $this->account->setSetting(Account::defaultReplyToAliasSetting((int) $team->id), []);
        $this->em->flush();

        $identity = $this->identityById((string) $work->id);
        self::assertSame([['name' => null, 'email' => 'me@example.test']], $identity['replyTo']);
        self::assertTrue($identity['replyToInherited']);

        $none = $this->identityById((string) $team->id);
        self::assertNull($none['replyTo']);
        self::assertFalse($none['replyToInherited']);
    }

    public function testAReplyToSetOnUpdateIsTheAddresssOwnAndInheritedPutsTheAccountsBack(): void
    {
        $alias = $this->alias('team@example.test');
        $this->account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);
        $this->em->flush();

        $this->handle(['update' => [(string) $alias->id => ['replyTo' => [['email' => 'Ann@Example.test']]]]]);

        $identity = $this->identityById((string) $alias->id);
        self::assertSame([['name' => null, 'email' => 'ann@example.test']], $identity['replyTo']);
        self::assertFalse($identity['replyToInherited']);

        $this->handle(['update' => [(string) $alias->id => ['replyTo' => null]]]);
        $stored = $this->account->getSetting(Account::defaultReplyToAliasSetting((int) $alias->id));
        self::assertSame([], $stored, 'null is the deliberate "none"');

        $this->handle(['update' => [(string) $alias->id => ['replyToInherited' => true]]]);
        self::assertSame([['name' => null, 'email' => 'me@example.test']], $this->identityById((string) $alias->id)['replyTo']);
    }

    /** `replyToInherited: false` alone starts a list of its own from the account's. */
    public function testReplyToInheritedFalseStartsAnOwnListFromTheAccounts(): void
    {
        $alias = $this->alias('team@example.test');
        $this->account->setSetting(Account::SETTING_DEFAULT_REPLY_TO, ['me@example.test']);
        $this->em->flush();

        $this->handle(['update' => [(string) $alias->id => ['replyToInherited' => false]]]);

        $identity = $this->identityById((string) $alias->id);
        self::assertSame([['name' => null, 'email' => 'me@example.test']], $identity['replyTo']);
        self::assertFalse($identity['replyToInherited']);
    }

    public function testAReplyToGivenOnCreateIsStoredAndABadOneLeavesNoAlias(): void
    {
        $result = $this->handle([
            'create' => ['i1' => ['email' => 'new@example.test', 'replyTo' => [['email' => 'ann@example.test']]]],
        ]);

        $identity = $this->identityById(((array) $result['created'])['i1']['id']);
        self::assertSame([['name' => null, 'email' => 'ann@example.test']], $identity['replyTo']);

        $result = $this->handle([
            'create' => ['i2' => ['email' => 'other@example.test', 'replyTo' => [['email' => 'nope']]]],
        ]);

        $error = ((array) $result['notCreated'])['i2'];
        self::assertSame('invalidProperties', $error['type']);
        self::assertStringContainsString('replyTo', $error['description']);
        self::assertCount(1, $this->account->aliases);
    }

    public function testIdentityGetRefusesANonArrayIdsArgument(): void
    {
        $this->expectException(MethodException::class);

        $this->get->handle(['accountId' => $this->accountId(), 'ids' => 'one'], $this->context());
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $arguments
     *
     * @return array<string,mixed>
     */
    private function handle(array $arguments): array
    {
        return $this->method->handle(
            $arguments + ['accountId' => $this->accountId()],
            $this->context(),
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function identityById(string $id): array
    {
        foreach ($this->get->handle(['accountId' => $this->accountId()], $this->context())['list'] as $identity) {
            if ($identity['id'] === $id) {
                return $identity;
            }
        }

        self::fail(sprintf('Identity/get does not list "%s"', $id));
    }

    private function idOfName(string $name): string
    {
        foreach ($this->get->handle(['accountId' => $this->accountId()], $this->context())['list'] as $identity) {
            if ($identity['name'] === $name) {
                return (string) $identity['id'];
            }
        }

        self::fail(sprintf('Identity/get lists no identity named "%s"', $name));
    }

    private function alias(
        string $address,
        EmailAliasSource $source = EmailAliasSource::Manual,
        EmailAliasStatus $status = EmailAliasStatus::Active,
        ?string $displayName = null,
    ): EmailAlias {
        $alias = new EmailAlias($this->account, $address, $source, $status, $displayName);

        $this->account->addAlias($alias);
        $this->em->persist($alias);
        $this->em->flush();

        return $alias;
    }
}

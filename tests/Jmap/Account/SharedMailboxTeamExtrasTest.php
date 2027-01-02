<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Account;

use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\MessageThread;
use App\Entity\Template\MailTemplate;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Jmap\Session\SessionBuilder;
use App\Service\Mail\ConversationPresence;
use App\Service\Mail\MailboxAccess;
use App\Service\Policy\PolicyEditor;
use App\Service\Policy\PolicyResolver;
use App\Service\System\InstanceSwitches;
use App\Service\Template\SignaturePresets;
use App\Tests\Jmap\JmapTestCase;
use App\Tests\Support\Mercure\RecordingHub;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * What the web has for teams, over JMAP (#1070): the people on a shared
 * mailbox, assigning a conversation, who has it open, who wrote a draft, and
 * the organisation's templates.
 *
 * The seed's account is the owner's; Chris is the member.
 */
final class SharedMailboxTeamExtrasTest extends JmapTestCase
{
    private User $member;
    private AccountAccess $access;

    protected function replaceServices(): void
    {
        $container = self::getContainer();
        $container->get('app.presence')->clear();
        $container->set(ConversationPresence::class, new ConversationPresence(
            $container->get('app.presence'),
            $container->get(MailboxAccess::class),
            new RecordingHub(),
            new NullLogger(),
            new MockClock(),
        ));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->member = $this->person('Chris');

        $this->access            = AccountAccess::forUser($this->account, $this->member);
        $this->access->mailRight = MailRight::Read;
        $this->access->sendRight = SendRight::OnBehalf;
        $this->em->persist($this->access);
        $this->em->flush();

        self::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        self::getContainer()->get('app.presence')->clear();

        parent::tearDown();
    }

    public function testTheSessionListsThePeopleOnTheMailbox(): void
    {
        $reader                  = $this->person('Robin');
        $row                     = AccountAccess::forUser($this->account, $reader);
        $row->mailRight          = MailRight::Read;
        $row->sendRight          = SendRight::None;
        $this->em->persist($row);
        $this->em->flush();
        self::getContainer()->get(MailboxAccess::class)->reset();

        $session = json_decode((string) json_encode(self::getContainer()->get(SessionBuilder::class)->build($this->member)), true);
        $people  = $session['accounts'][$this->accountId()]['accountCapabilities'][Capability::SHARED_MAILBOX]['people'];

        self::assertSame(
            [[(string) $this->user->id, true], [(string) $this->member->id, true], [(string) $reader->id, false]],
            array_map(static fn (array $p): array => [$p['id'], $p['mayBeAssigned']], $people),
            'the owner first; only those who may send can be given a conversation',
        );
    }

    public function testAMemberWhoMaySendAssignsAConversation(): void
    {
        $thread = $this->receivedMessage()->thread;
        self::assertInstanceOf(MessageThread::class, $thread);
        $id = (string) $thread->id;

        $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['assigneeId' => (string) $this->member->id]]]);
        self::assertArrayHasKey($id, (array) $set[1]['updated'], json_encode($set[1]) ?: '');

        $get = $this->call($this->user, 'Thread/get', ['ids' => [$id]]);
        self::assertSame((string) $this->member->id, $get[1]['list'][0]['assigneeId']);

        $stranger = $this->person('Sam');
        $set      = $this->call($this->member, 'Thread/set', ['update' => [$id => ['assigneeId' => (string) $stranger->id]]]);
        self::assertSame('invalidProperties', $set[1]['notUpdated'][$id]['type']);

        $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['assigneeId' => null]]]);
        self::assertArrayHasKey($id, (array) $set[1]['updated']);
        self::assertNull($this->call($this->user, 'Thread/get', ['ids' => [$id]])[1]['list'][0]['assigneeId']);
    }

    /**
     * The others' apps hear of it (#1281): the change used to be recorded
     * after the method's only flush, so the answer's newState was its
     * oldState and Thread/changes had nothing to report.
     */
    public function testAnAssignmentIsAChangeTheOthersCanAskFor(): void
    {
        $id     = (string) $this->receivedMessage()->thread?->id;
        $before = $this->call($this->user, 'Thread/get', ['ids' => [$id]])[1]['state'];

        foreach ([(string) $this->member->id, null] as $assigneeId) {
            $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['assigneeId' => $assigneeId]]])[1];
            self::assertArrayHasKey($id, (array) $set['updated'], json_encode($set) ?: '');
            self::assertNotSame($set['oldState'], $set['newState']);

            $changes = $this->call($this->user, 'Thread/changes', ['sinceState' => $before])[1];
            self::assertSame([$id], $changes['updated']);
            self::assertSame($set['newState'], $changes['newState']);

            $before = $set['newState'];
        }

        // Given to whom it already is: nothing changed, nothing to report.
        $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['assigneeId' => null]]])[1];
        self::assertSame($set['oldState'], $set['newState']);
    }

    public function testAReaderNeitherAssignsNorSnoozes(): void
    {
        $this->access->sendRight = SendRight::None;
        $this->em->flush();
        self::getContainer()->get(MailboxAccess::class)->reset();

        $id = (string) $this->receivedMessage()->thread?->id;

        $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['assigneeId' => (string) $this->member->id]]]);
        self::assertSame('forbidden', $set[1]['notUpdated'][$id]['type']);

        $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['snoozedUntil' => '2099-01-01T08:00:00Z']]]);
        self::assertSame('forbidden', $set[1]['notUpdated'][$id]['type']);

        $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['isNew' => false]]]);
        self::assertArrayHasKey($id, (array) $set[1]['updated'], 'retiring the New marker is reading');
    }

    /** The beat a member's app sends shows up on the owner's Thread/get. */
    public function testPresenceIsSeenByTheOthers(): void
    {
        $id = (string) $this->receivedMessage()->thread?->id;

        $set = $this->call($this->member, 'Thread/set', ['update' => [$id => ['presence' => 'replying']]]);
        self::assertArrayHasKey($id, (array) $set[1]['updated']);

        $seen = $this->call($this->user, 'Thread/get', ['ids' => [$id]])[1]['list'][0]['presence'];
        self::assertSame([['userId' => (string) $this->member->id, 'name' => 'Chris', 'state' => 'replying']], $seen);
        self::assertSame([], $this->call($this->member, 'Thread/get', ['ids' => [$id]])[1]['list'][0]['presence'], 'never one\'s own');

        $this->call($this->member, 'Thread/set', ['update' => [$id => ['presence' => null]]]);
        self::assertSame([], $this->call($this->user, 'Thread/get', ['ids' => [$id]])[1]['list'][0]['presence']);

        $bad = $this->call($this->member, 'Thread/set', ['update' => [$id => ['presence' => 'dancing']]]);
        self::assertSame('invalidProperties', $bad[1]['notUpdated'][$id]['type']);
    }

    public function testADraftSaysWhoWroteIt(): void
    {
        $create = $this->call($this->member, 'Email/set', ['create' => ['d' => [
            'mailboxIds' => [$this->mailboxIdFor(\App\Domain\Enum\Mail\LabelRole::Drafts) => true],
            'keywords'   => ['$draft' => true],
            'subject'    => 'Re: order',
        ]]]);
        $id = $create[1]['created']['d']['id'] ?? null;
        self::assertNotNull($id, json_encode($create[1]) ?: '');

        $get = $this->call($this->user, 'Email/get', ['ids' => [$id], 'properties' => ['id', 'writers']]);
        self::assertSame(
            ['startedBy' => (string) $this->member->id, 'sentBy' => (string) $this->member->id, 'onBehalf' => false],
            $get[1]['list'][0]['writers'],
        );
    }

    /**
     * Organisation templates come with the user's own, marked and read-only,
     * and stay offered when the user's own are switched off.
     */
    public function testOrganisationTemplatesAreOffered(): void
    {
        $template           = new MailTemplate();
        $template->everyone = true;
        $template->name     = 'Opening hours';
        $template->body     = '<p>We are open 9 to 5.</p>';
        $this->em->persist($template);
        $this->em->flush();

        $editor = self::getContainer()->get(PolicyEditor::class);
        $editor->set(PolicyKey::Templates, PolicyKey::OFF, null, $this->member);
        self::getContainer()->get(PolicyResolver::class)->reset();

        $get = $this->call($this->member, 'Template/get', [], [Capability::TEMPLATES], withAccount: false);
        self::assertSame('Template/get', $get[0], json_encode($get[1]) ?: '');
        $listed = array_values(array_filter($get[1]['list'], static fn (array $t): bool => $t['id'] === (string) $template->id));
        self::assertSame(['everyone' => true, 'group' => null], $listed[0]['organisation'] ?? null);

        $render = $this->call($this->member, 'Template/render', ['id' => (string) $template->id], [Capability::TEMPLATES, Capability::MAIL]);
        self::assertSame('Template/render', $render[0], json_encode($render[1]) ?: '');
        self::assertStringContainsString('We are open 9 to 5.', $render[1]['htmlBody']);

        $set = $this->call($this->member, 'Template/set', ['update' => [(string) $template->id => ['name' => 'Mine now']]], [Capability::TEMPLATES], withAccount: false);
        self::assertSame('error', $set[0], 'own templates are off; organisation ones are never changed here');
    }

    /** The organisation's signature reaches the apps through Identity/get (#1060). */
    public function testAFixedSignaturePresetIsTheIdentitysSignature(): void
    {
        $container = self::getContainer();
        $container->get(SignaturePresets::class)->save(null, '<p>Kind regards from the team</p>');
        $container->get(PolicyEditor::class)->set(PolicyKey::Signature, PolicyKey::OFF, null, $this->user);
        $container->get(PolicyResolver::class)->reset();

        $identities = $this->call($this->user, 'Identity/get', []);

        self::assertStringContainsString('Kind regards from the team', $identities[1]['list'][0]['htmlSignature']);
    }

    private function person(string $first): User
    {
        $user            = new User();
        $user->email     = strtolower($first) . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = $first;
        $user->nameLast  = '';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param list<string>         $using
     *
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function call(User $as, string $method, array $arguments, array $using = [Capability::MAIL], bool $withAccount = true): array
    {
        $response = self::getContainer()->get(JmapProcessor::class)->process(JmapRequest::fromArray([
            'using'       => [Capability::CORE, ...$using],
            'methodCalls' => [[$method, ($withAccount ? ['accountId' => $this->accountId()] : []) + $arguments, 'c']],
        ]), $as);

        /** @var array{0: string, 1: array<string, mixed>, 2: string} */
        return json_decode((string) json_encode($response->methodResponses[0]), true);
    }
}

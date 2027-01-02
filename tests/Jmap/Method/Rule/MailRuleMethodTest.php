<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Rule;

use App\Entity\Label\Label;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\ApplyMailRuleMessage;
use App\Jmap\Method\Rule\MailRuleGetMethod;
use App\Jmap\Method\Rule\MailRulePreviewMethod;
use App\Jmap\Method\Rule\MailRuleRunMethod;
use App\Jmap\Method\Rule\MailRuleSetMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Tests\Jmap\JmapTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * MailRule/get, /set and /run (#1121): a person's filters for the apps.
 *
 * The claims: a rule written here is the one the settings page then shows,
 * labels named by their id as Mailbox.labelId gives it; a
 * condition or action the page would not store is refused by name, not
 * dropped; other people's rules and accounts are out of reach; a shared
 * mailbox's own rules are reached by those who manage it; preview answers
 * with the server's validation and count; run queues what the page's Run
 * queues.
 */
final class MailRuleMethodTest extends JmapTestCase
{
    public function testARuleWrittenHereIsStoredAsThePageStoresIt(): void
    {
        $label   = $this->customLabel('Receipts');
        $labelId = (string) $label->id;

        $result = $this->set(['create' => ['r' => [
            'name'       => '  Receipts ',
            'accountId'  => $this->accountId(),
            'conditions' => ['operator' => 'AND', 'conditions' => [['fromDomain' => 'shop.example'], ['notLabel' => $labelId]]],
            'actions'    => [['type' => 'applyLabel', 'labelId' => $labelId], ['type' => 'fileInCategory', 'inboxTabId' => 'updates'], ['type' => 'markRead']],
        ]]]);

        $created = $result['created']['r'];
        self::assertSame('Receipts', $created['name'], 'trimmed, and so reported');
        self::assertSame('idle', $created['runState']);
        self::assertArrayNotHasKey('actions', $created, 'stored as sent');

        $this->em->clear();
        $rule = $this->em->find(MailRule::class, (int) $created['id']);
        self::assertInstanceOf(MailRule::class, $rule);
        self::assertSame($this->account->id, $rule->account?->id);
        self::assertSame(['operator' => 'AND', 'conditions' => [['fromDomain' => 'shop.example'], ['notLabel' => $label->id]]], $rule->conditions);
        self::assertSame([['type' => 'applyLabel', 'labelId' => $label->id], ['type' => 'fileInCategory', 'builtIn' => 'updates'], ['type' => 'markRead']], $rule->actions);

        $listed = $this->get()['list'][0];
        self::assertSame($labelId, $listed['actions'][0]['labelId']);
        self::assertSame($labelId, $listed['conditions']['conditions'][1]['notLabel']);
        self::assertFalse($listed['ofMailbox']);
    }

    public function testWhatThePageWouldNotStoreIsRefusedByName(): void
    {
        $result = $this->set(['create' => [
            'condition' => ['name' => 'x', 'conditions' => ['nonsense' => 'y'], 'actions' => [['type' => 'star']]],
            'mailbox'   => ['name' => 'x', 'conditions' => ['hasLabel' => '999999'], 'actions' => [['type' => 'star']]],
            'action'    => ['name' => 'x', 'conditions' => [], 'actions' => [['type' => 'star'], ['type' => 'applyLabel', 'labelId' => '999999']]],
            'none'      => ['name' => 'x', 'conditions' => [], 'actions' => []],
            'nameless'  => ['name' => ' ', 'conditions' => [], 'actions' => [['type' => 'star']]],
        ]]);

        self::assertSame([], (array) $result['created']);
        self::assertStringContainsString('nonsense', $result['notCreated']['condition']['description']);
        self::assertStringContainsString('999999', $result['notCreated']['mailbox']['description']);
        self::assertStringContainsString('Action 1', $result['notCreated']['action']['description']);
        self::assertSame('invalidProperties', $result['notCreated']['none']['type']);
        self::assertSame('invalidProperties', $result['notCreated']['nameless']['type']);
        self::assertSame([], $this->em->getRepository(MailRule::class)->findBy(['usr' => $this->user]));
    }

    public function testUpdateDestroyAndOrder(): void
    {
        $id = $this->set(['create' => ['r' => ['name' => 'Stars', 'actions' => [['type' => 'star']]]]])['created']['r']['id'];

        $result = $this->set(['update' => [$id => ['isEnabled' => false, 'sortOrder' => 7, 'stopProcessing' => true]]]);
        self::assertArrayHasKey($id, (array) $result['updated']);
        self::assertNotSame($result['oldState'], $result['newState']);

        $object = $this->get()['list'][0];
        self::assertFalse($object['isEnabled']);
        self::assertTrue($object['stopProcessing']);
        self::assertSame(7, $object['sortOrder']);
        self::assertStringContainsString('"conditions":{}', $this->get()['json'], '{} on the wire: every message');

        $refused = $this->set(['update' => [$id => ['runState' => 'idle']]]);
        self::assertSame('invalidProperties', $refused['notUpdated'][$id]['type'], 'read only');

        self::assertSame([$id], $this->set(['destroy' => [$id]])['destroyed']);
        self::assertSame([], $this->get()['list']);
    }

    public function testOtherPeoplesRulesAndAccountsAreOutOfReach(): void
    {
        $other = new User();
        $other->email = 'rules-other-' . uniqid('', true) . '@example.test';
        $other->nameFirst = 'Other';
        $other->nameLast = 'Person';
        $other->roles = ['ROLE_USER'];
        $other->password = 'x';
        $this->em->persist($other);

        $theirs = new MailRule();
        $theirs->usr = $other;
        $theirs->name = 'Theirs';
        $theirs->actions = [['type' => 'star']];
        $this->em->persist($theirs);
        $this->em->flush();
        $id = (string) $theirs->id;

        self::assertSame([], $this->get()['list']);
        self::assertSame([$id], $this->get([$id])['notFound']);
        self::assertSame('notFound', $this->set(['update' => [$id => ['name' => 'Mine']]])['notUpdated'][$id]['type']);
        self::assertSame('notFound', $this->set(['destroy' => [$id]])['notDestroyed'][$id]['type']);
        self::assertSame('notFound', $this->runRules([$id])['notQueued'][$id]['type']);

        $foreign = $this->set(['create' => ['r' => ['name' => 'x', 'accountId' => '999999', 'actions' => [['type' => 'star']]]]]);
        self::assertSame('invalidProperties', $foreign['notCreated']['r']['type']);
    }

    public function testRunQueuesWhatThePagesRunQueues(): void
    {
        $id = $this->set(['create' => ['r' => ['name' => 'Stars', 'actions' => [['type' => 'star']]]]])['created']['r']['id'];

        $result = $this->runRules([$id]);
        self::assertSame([$id], $result['queued']);
        self::assertSame('queued', $this->get()['list'][0]['runState']);
        self::assertSame('alreadyRunning', $this->runRules([$id])['notQueued'][$id]['type'], 'not twice at once');

        $transport = self::getContainer()->get('messenger.transport.maintenance');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $sent = array_filter($transport->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof ApplyMailRuleMessage);
        self::assertCount(1, $sent);
    }

    public function testAMailboxsOwnRulesAreReachedByThoseWhoManageIt(): void
    {
        $mailbox             = $this->secondAccount();
        $mailbox->ownsLabels = true;
        $this->em->flush();

        $label          = new Label();
        $label->account = $mailbox;
        $label->name    = 'Support queue';
        $this->em->persist($label);
        $this->em->flush();

        $own = $this->customLabel('Mine');

        self::assertContains((string) $mailbox->id, $this->get()['mailboxes']);

        $result = $this->set(['create' => [
            'ok'      => ['name' => 'Queue', 'ofMailbox' => true, 'accountId' => (string) $mailbox->id, 'actions' => [['type' => 'applyLabel', 'labelId' => (string) $label->id]]],
            'foreign' => ['name' => 'Mine', 'ofMailbox' => true, 'accountId' => (string) $mailbox->id, 'actions' => [['type' => 'applyLabel', 'labelId' => (string) $own->id]]],
            'nowhere' => ['name' => 'X', 'ofMailbox' => true, 'actions' => [['type' => 'star']]],
        ]]);

        self::assertTrue($result['created']['ok']['ofMailbox']);
        self::assertSame('invalidProperties', $result['notCreated']['foreign']['type'], 'a personal label on the mailbox\'s rule');
        self::assertSame('invalidProperties', $result['notCreated']['nowhere']['type'], 'a mailbox rule names its mailbox');

        $id = $result['created']['ok']['id'];
        self::assertSame('invalidProperties', $this->set(['update' => [$id => ['ofMailbox' => false]]])['notUpdated'][$id]['type'], 'set on create only');

        $this->em->clear();
        $rule = $this->em->find(MailRule::class, (int) $id);
        self::assertInstanceOf(MailRule::class, $rule);
        self::assertNull($rule->usr, 'the mailbox\'s, not the person\'s');
        self::assertSame($mailbox->id, $rule->account?->id);

    }

    public function testPreviewAnswersWithTheServersValidationAndCount(): void
    {
        $this->receivedMessage();

        $valid = $this->preview(['conditions' => []]);
        self::assertTrue($valid['valid']);
        self::assertGreaterThanOrEqual(1, $valid['count']);
        self::assertFalse($valid['capped']);

        $invalid = $this->preview(['conditions' => ['minSize' => 'big']]);
        self::assertFalse($invalid['valid']);
        self::assertStringContainsString('minSize', $invalid['error']);

        self::assertFalse($this->preview(['conditions' => ['hasLabel' => '999999']])['valid']);
    }

    public function testItIsTheUsersAndTheSessionCarriesTheVocabulary(): void
    {
        try {
            self::getContainer()->get(MailRuleGetMethod::class)->handle(['accountId' => $this->accountId()], $this->context());
            self::fail('An accountId was accepted.');
        } catch (MethodException $exception) {
            self::assertSame('invalidArguments', $exception->errorType);
        }

        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);
        $rules   = $session['capabilities'][Capability::RULES];
        self::assertContains('fromDomain', $rules['conditions']['sender']);
        self::assertSame(['hasLabel', 'notLabel'], $rules['conditions']['label']);
        self::assertContains('fileInCategory', $rules['actions']);
    }

    /**
     * @param list<string>|null $ids
     *
     * @return array<string, mixed>
     */
    /** A person's filter runs as a copy on each mailbox in runsOn (#1347). */
    public function testRunsOnMakesAndTakesTheCopies(): void
    {
        $mailbox             = $this->secondAccount();
        $mailbox->ownsLabels = true;
        $this->em->flush();

        $label = $this->customLabel('Receipts');

        $result = $this->set(['create' => [
            'r'       => ['name' => 'Receipts', 'runsOn' => [(string) $mailbox->id], 'actions' => [['type' => 'applyLabel', 'labelId' => (string) $label->id]]],
            'foreign' => ['name' => 'X', 'runsOn' => ['999999999'], 'actions' => [['type' => 'star']]],
        ]]);
        self::assertSame('invalidProperties', $result['notCreated']['foreign']['type'], 'a mailbox whose filters are not yours');

        $id = $result['created']['r']['id'];

        $this->em->clear();
        $copy = $this->em->getRepository(MailRule::class)->findOneBy(['template' => (int) $id]);
        self::assertInstanceOf(MailRule::class, $copy);
        self::assertSame($mailbox->id, $copy->account?->id);

        $own = $this->em->getRepository(Label::class)->findOneBy(['account' => $mailbox->id, 'name' => 'Receipts']);
        self::assertInstanceOf(Label::class, $own, 'the copy names the mailbox\'s own Receipts, made for it');
        self::assertSame($own->id, $copy->actions[0]['labelId']);

        $listed = $this->get()['list'];
        self::assertCount(1, $listed, 'the copy is the filter\'s, not listed beside it');
        self::assertSame([(string) $mailbox->id], $listed[0]['runsOn']);

        // As a request holds the person: managed, not the one cleared above.
        $this->user = $this->em->find(User::class, $this->user->id);
        self::assertSame([$id], $this->runRules([$id])['queued']);
        $this->em->clear();
        self::assertSame('queued', $this->em->find(MailRule::class, $copy->id)?->runState->value, 'run walks the copy');

        $this->set(['update' => [$id => ['runsOn' => []]]]);
        $this->em->clear();
        self::assertNull($this->em->find(MailRule::class, $copy->id), 'unticked, the copy went');
    }

    private function get(?array $ids = null): array
    {
        // As a client reads it: through JSON, so {} and [] are told apart.
        $json = json_encode(self::getContainer()->get(MailRuleGetMethod::class)->handle(['ids' => $ids], $this->context()), JSON_THROW_ON_ERROR);

        return json_decode($json, true, 64, JSON_THROW_ON_ERROR) + ['json' => $json];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function set(array $arguments): array
    {
        return self::getContainer()->get(MailRuleSetMethod::class)->handle($arguments, $this->context());
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, mixed>
     */
    private function runRules(array $ids): array
    {
        return self::getContainer()->get(MailRuleRunMethod::class)->handle(['ids' => $ids], $this->context());
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function preview(array $arguments): array
    {
        return self::getContainer()->get(MailRulePreviewMethod::class)->handle($arguments, $this->context());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\RuleRunState;
use App\Entity\Label\Label;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\Message;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Handler\ApplyMailRuleHandler;
use App\Infrastructure\Messaging\Message\ApplyMailRuleMessage;
use App\Service\Label\MailboxLabels;
use App\Service\Mail\MailboxHolders;
use App\Service\Rule\MailRuleEngine;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A shared mailbox's rules are its own (#1016): the owner's rules that reached
 * it go over when its labels do, only the mailbox's run on its mail, and
 * Manage edits them from Settings → Filters.
 *
 * The owner is the fixture's user, with a managed account and one thread.
 */
final class SharedMailboxRulesTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private const array FROM_SENDER = ['operator' => 'AND', 'conditions' => [['fromAddress' => 'sender@example.test']]];

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->account->managed = true;
        $this->em->flush();

        static::getContainer()->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * A rule limited to the mailbox moves to it; one for every account is
     * copied onto it with its label pointed at the mailbox's; one for another
     * account stays the owner's.
     */
    public function testSharingHandsTheOwnersRulesToTheMailbox(): void
    {
        $other    = $this->otherAccount();
        $receipts = $this->seedLabel('Receipts');
        $this->bound($receipts, $this->account);
        $this->bound($receipts, $other);

        $here      = $this->rule('Here', $this->account, [['type' => 'star']]);
        $all       = $this->rule('Everywhere', null, [['type' => 'applyLabel', 'labelId' => $receipts->id]]);
        $elsewhere = $this->rule('Elsewhere', $other, [['type' => 'markRead']]);

        $this->adopt();
        $this->em->clear();

        $moved = $this->em->find(MailRule::class, $here->id);
        self::assertInstanceOf(MailRule::class, $moved);
        self::assertTrue($moved->ofMailbox);
        self::assertSame($this->account->id, $moved->account?->id);

        $original = $this->em->find(MailRule::class, $all->id);
        self::assertSame($this->user->id, $original?->usr?->id, 'the owner lost their rule for every account');
        self::assertSame($receipts->id, $original->actions[0]['labelId']);

        $copy = $this->em->getRepository(MailRule::class)->findOneBy(['account' => $this->account->id, 'name' => 'Everywhere']);
        self::assertInstanceOf(MailRule::class, $copy);
        self::assertTrue($copy->ofMailbox);

        $mailboxReceipts = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Receipts']);
        self::assertInstanceOf(Label::class, $mailboxReceipts);
        self::assertSame($mailboxReceipts->id, $copy->actions[0]['labelId']);

        self::assertSame($this->user->id, $this->em->find(MailRule::class, $elsewhere->id)?->usr?->id);
    }

    /** Only the mailbox's own rules run on its mail, not its owner's. */
    public function testOnlyTheMailboxsOwnRulesRunOnItsMail(): void
    {
        $this->adopt();

        // Made after the mailbox owns its rules, so nothing copies it over.
        $this->rule('Personal star', null, [['type' => 'star']]);

        $message = $this->message();
        $this->runRules($message);
        self::assertNull($this->em->find(Message::class, $message->id)?->starredAt, 'the owner\'s personal rule ran on shared mail');

        $mailboxRule          = $this->rule('Mailbox star', $this->account, [['type' => 'star']]);
        $mailboxRule->usr     = null;
        $this->em->flush();

        $this->runRules($message);
        self::assertNotNull($this->em->find(Message::class, $message->id)?->starredAt);
    }

    /** "Run now" on a mailbox's rule walks the mailbox's mail. */
    public function testApplyingAMailboxsRuleReachesItsMail(): void
    {
        $this->adopt();

        $message   = $this->message();
        $rule      = $this->rule('Mailbox star', $this->account, [['type' => 'star']]);
        $rule->usr = null;
        $this->em->flush();
        $this->em->clear();

        static::getContainer()->get(ApplyMailRuleHandler::class)(new ApplyMailRuleMessage((int) $rule->id));
        $this->em->clear();

        self::assertNotNull($this->em->find(Message::class, $message->id)?->starredAt);
        self::assertSame(RuleRunState::Completed, $this->em->find(MailRule::class, $rule->id)?->runState);
    }

    /** A member with Manage writes the mailbox's rule; one who may only organize cannot. */
    public function testManageEditsTheMailboxsRules(): void
    {
        $this->adopt();

        $manager   = $this->person('manager');
        $organizer = $this->person('organizer');
        $this->share($manager, MailRight::Organize, manage: true);
        $this->share($organizer, MailRight::Organize);

        $this->client->loginUser($organizer);
        $this->client->request('GET', '/settings/filters/new?mailbox=' . $this->account->id);
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($manager);
        $this->client->request('GET', '/settings/filters/new?mailbox=' . $this->account->id);
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/settings/filters/save', [
            '_token'     => $this->csrf('mail_rule_save'),
            'name'       => 'Team star',
            'account'    => (string) $this->account->id,
            'conditions' => json_encode(self::FROM_SENDER),
            'actions'    => json_encode([['type' => 'star']]),
        ]);
        self::assertResponseIsSuccessful();

        $rule = $this->em->getRepository(MailRule::class)->findOneBy(['name' => 'Team star']);
        self::assertInstanceOf(MailRule::class, $rule);
        self::assertTrue($rule->ofMailbox, 'a manager\'s rule for the mailbox became theirs');
        self::assertSame($this->account->id, $rule->account?->id);

        $this->client->loginUser($organizer);
        $this->client->request('GET', sprintf('/settings/filters/%d/edit', $rule->id));
        self::assertResponseStatusCodeSame(403);
    }

    /** The Filters page lists the mailbox's rules for Manage, and not for a reader. */
    public function testTheFiltersPageShowsTheMailboxsSectionToManage(): void
    {
        $this->adopt();
        $rule      = $this->rule('Team archive', $this->account, [['type' => 'archive']]);
        $rule->usr = null;
        $this->em->flush();

        $manager = $this->person('manager');
        $reader  = $this->person('reader');
        $this->share($manager, MailRight::Read, manage: true);
        $this->share($reader, MailRight::Read);

        $this->client->loginUser($manager);
        $page = $this->client->request('GET', '/settings/filters/list');
        self::assertCount(1, $page->filter(sprintf('[data-mailbox-rules="%d"]', $this->account->id)));
        self::assertStringContainsString('Team archive', $page->text());

        $this->client->loginUser($reader);
        $page = $this->client->request('GET', '/settings/filters/list');
        self::assertCount(0, $page->filter('[data-mailbox-rules]'));
        self::assertStringNotContainsString('Team archive', $page->text());
    }

    /** A member's label is not one a mailbox's rule may apply. */
    public function testAMailboxRuleTakesOnlyTheMailboxsLabels(): void
    {
        $this->adopt();

        $manager  = $this->person('manager');
        $this->share($manager, MailRight::Organize, manage: true);
        $personal = new Label();
        $personal->usr  = $manager;
        $personal->name = 'Mine';
        $this->em->persist($personal);
        $this->em->flush();

        $this->client->loginUser($manager);
        $this->client->request('POST', '/settings/filters/save', [
            '_token'     => $this->csrf('mail_rule_save'),
            'name'       => 'Sneaky',
            'account'    => (string) $this->account->id,
            'conditions' => json_encode(self::FROM_SENDER),
            'actions'    => json_encode([['type' => 'applyLabel', 'labelId' => $personal->id], ['type' => 'star']]),
        ]);

        $rule = $this->em->getRepository(MailRule::class)->findOneBy(['name' => 'Sneaky']);
        self::assertInstanceOf(MailRule::class, $rule);
        self::assertSame([['type' => 'star']], $rule->actions);
    }

    private function runRules(Message $message): void
    {
        $this->em->clear();
        $message = $this->em->find(Message::class, $message->id);
        self::assertInstanceOf(Message::class, $message);

        static::getContainer()->get(MailRuleEngine::class)->applyToBatch([$message], $message->account);
        $this->em->flush();
        $this->em->clear();
    }

    private function message(): Message
    {
        $message = $this->thread('Hello')->messages->first();
        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    /** @param list<array<string, mixed>> $actions */
    private function rule(string $name, ?Account $account, array $actions): MailRule
    {
        $rule             = new MailRule();
        $rule->usr        = $this->em->find(User::class, $this->user->id);
        $rule->name       = $name;
        $rule->account    = null === $account ? null : $this->em->find(Account::class, $account->id);
        $rule->conditions = self::FROM_SENDER;
        $rule->actions    = $actions;

        $this->em->persist($rule);
        $this->em->flush();

        return $rule;
    }

    /**
     * An organisation mailbox's own tabs (#1112): its Manage members file
     * into them, a built-in or the mailbox's own, never a tab of theirs; and
     * the rule files the mailbox's mail there.
     */
    public function testAnOrganisationMailboxsRuleFilesIntoItsOwnTabs(): void
    {
        $holder = static::getContainer()->get(MailboxHolders::class)->convert($this->em->find(Account::class, $this->account->id));
        $this->em->flush();

        $invoices       = new InboxCategory();
        $invoices->usr  = $holder;
        $invoices->name = 'Invoices';
        $this->em->persist($invoices);

        $manager   = $this->person('manager');
        $this->share($manager, MailRight::Organize, manage: true);
        $mine       = new InboxCategory();
        $mine->usr  = $manager;
        $mine->name = 'Mine';
        $this->em->persist($mine);
        $this->em->flush();

        $this->client->loginUser($manager);
        $editor = $this->client->request('GET', '/settings/filters/new?mailbox=' . $this->account->id);
        self::assertResponseIsSuccessful();
        $offered = (string) $editor->filter('[data-rules--rule-builder-categories-value]')->attr('data-rules--rule-builder-categories-value');
        self::assertStringContainsString('Invoices', $offered);
        self::assertStringNotContainsString('Mine', $offered);
        self::assertStringContainsString('fileInCategory', $editor->html());

        $this->client->request('POST', '/settings/filters/save', [
            '_token'     => $this->csrf('mail_rule_save'),
            'name'       => 'Team invoices',
            'account'    => (string) $this->account->id,
            'conditions' => json_encode(self::FROM_SENDER),
            'actions'    => json_encode([
                ['type' => 'fileInCategory', 'categoryId' => $mine->id],
                ['type' => 'fileInCategory', 'categoryId' => $invoices->id],
            ]),
        ]);
        self::assertResponseIsSuccessful();

        $rule = $this->em->getRepository(MailRule::class)->findOneBy(['name' => 'Team invoices']);
        self::assertInstanceOf(MailRule::class, $rule);
        self::assertSame([['type' => 'fileInCategory', 'categoryId' => $invoices->id]], $rule->actions);

        // The requests above left the fixture's entities detached.
        $this->account = $this->em->find(Account::class, $this->account->id) ?? $this->account;
        $this->inbox   = $this->em->find(Label::class, $this->inbox->id) ?? $this->inbox;

        $message = $this->message();
        $this->runRules($message);
        self::assertSame($invoices->id, $this->em->find(Message::class, $message->id)?->ruleCategory?->id);
    }

    /** A person's shared mailbox's tabs stay its owner's: a member cannot file into them. */
    public function testAPersonsSharedMailboxsTabsStayTheOwners(): void
    {
        $this->adopt();

        $theirs       = new InboxCategory();
        $theirs->usr  = $this->em->find(User::class, $this->user->id);
        $theirs->name = 'Invoices';
        $this->em->persist($theirs);
        $manager = $this->person('manager');
        $this->share($manager, MailRight::Organize, manage: true);
        $this->em->flush();

        $this->client->loginUser($manager);
        $this->client->request('POST', '/settings/filters/save', [
            '_token'     => $this->csrf('mail_rule_save'),
            'name'       => 'Not mine to file',
            'account'    => (string) $this->account->id,
            'conditions' => json_encode(self::FROM_SENDER),
            'actions'    => json_encode([['type' => 'fileInCategory', 'categoryId' => $theirs->id], ['type' => 'star']]),
        ]);

        $rule = $this->em->getRepository(MailRule::class)->findOneBy(['name' => 'Not mine to file']);
        self::assertInstanceOf(MailRule::class, $rule);
        self::assertSame([['type' => 'star']], $rule->actions);
    }

    private function adopt(): void
    {
        $account = $this->em->find(Account::class, $this->account->id);
        self::assertInstanceOf(Account::class, $account);

        static::getContainer()->get(MailboxLabels::class)->adopt($account);
    }

    private function bound(Label $label, Account $account): Label
    {
        $binding          = new LabelBinding();
        $binding->label   = $label;
        $binding->account = $account;
        $label->addBinding($binding);

        $this->em->persist($binding);
        $this->em->flush();

        return $label;
    }

    private function otherAccount(): Account
    {
        $account                 = new Account();
        $account->usr            = $this->user;
        $account->name           = 'Other';
        $account->email          = uniqid('other-', true) . '@example.test';
        $account->username       = uniqid('other-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;

        $this->em->persist($account);
        $this->em->flush();

        return $account;
    }

    private function share(User $member, MailRight $mail, bool $manage = false): void
    {
        $row            = AccountAccess::forUser($this->em->find(Account::class, $this->account->id), $member);
        $row->mailRight = $mail;
        $row->manage    = $manage;

        $this->em->persist($row);
        $this->em->flush();
    }

    private function person(string $tag): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Shared';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function csrf(string $id): string
    {
        $this->client->request('GET', '/settings/accounts');

        $stack   = static::getContainer()->get('request_stack');
        $carrier = new Request();
        $carrier->setSession($this->client->getRequest()->getSession());
        $stack->push($carrier);

        try {
            return static::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $this->client->getRequest()->getSession()->save();
            $stack->pop();
        }
    }
}

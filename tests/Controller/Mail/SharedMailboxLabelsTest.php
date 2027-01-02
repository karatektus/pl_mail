<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MailRight;
use App\Entity\Label\Label;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Service\Label\LabelGroups;
use App\Service\Label\LabelResolver;
use App\Service\Label\MailboxLabels;
use App\Service\System\InstanceSwitches;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * A shared mailbox's labels are its own (#1014): they move over when it is
 * first shared, the sync files new folders under them, members who may
 * organize use and change them, readers only see them, and nobody puts a
 * person's label on the mailbox's mail.
 *
 * The owner is the fixture's user, with a managed account and one thread.
 */
final class SharedMailboxLabelsTest extends WebTestCase
{
    use SeedsMarkerFixtures;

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

    /** A label on this mailbox alone moves as it is: same id, and the mail keeps it. */
    public function testSharingMovesALabelOnThisMailboxAloneToIt(): void
    {
        $thread   = $this->thread('Project kickoff');
        $projects = $this->bound($this->seedLabel('Projects'), $this->account);
        $thread->addLabel($projects);
        $thread->messages->first()?->addLabel($projects);
        $this->em->flush();

        $this->adopt();

        $this->em->clear();
        $label = $this->em->find(Label::class, $projects->id);

        self::assertInstanceOf(Label::class, $label);
        self::assertSame($this->account->id, $label->account?->id);
        self::assertNull($label->usr);
        self::assertTrue($this->em->find(Account::class, $this->account->id)?->ownsLabels);
        self::assertContains($projects->id, $this->threadLabels($thread->id));
    }

    /**
     * A label the owner also has on another account is split: the mailbox gets
     * its own, with this mailbox's binding and mail, and the other account
     * keeps the owner's. A rule limited to the mailbox follows.
     */
    public function testALabelAlsoOnAnotherAccountIsSplit(): void
    {
        $thread   = $this->thread('Invoice 42');
        $receipts = $this->seedLabel('Receipts');
        $other    = $this->otherAccount();
        $this->bound($receipts, $this->account);
        $this->bound($receipts, $other);
        $thread->addLabel($receipts);
        $thread->messages->first()?->addLabel($receipts);

        $rule          = new MailRule();
        $rule->usr     = $this->user;
        $rule->name    = 'Receipts here';
        $rule->account = $this->account;
        $rule->actions = [['type' => 'applyLabel', 'labelId' => $receipts->id]];
        $this->em->persist($rule);
        $this->em->flush();

        $this->adopt();

        $this->em->clear();
        $mine    = $this->em->find(Label::class, $receipts->id);
        $mailbox = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Receipts']);

        self::assertInstanceOf(Label::class, $mine);
        self::assertSame($this->user->id, $mine->usr?->id);
        self::assertInstanceOf(Label::class, $mailbox);
        self::assertNotSame($mine->id, $mailbox->id);

        self::assertNotNull($mailbox->bindingFor($this->em->find(Account::class, $this->account->id)));
        self::assertNull($mine->bindingFor($this->em->find(Account::class, $this->account->id)));
        self::assertNotNull($mine->bindingFor($this->em->find(Account::class, $other->id)));

        $labels = $this->threadLabels($thread->id);
        self::assertContains($mailbox->id, $labels);
        self::assertNotContains($mine->id, $labels);

        self::assertSame($mailbox->id, $this->em->find(MailRule::class, $rule->id)?->actions[0]['labelId']);
    }

    /** From then on the sync finds and makes the mailbox's folders among its own labels. */
    public function testTheSyncFilesFoldersUnderTheMailboxsLabels(): void
    {
        $this->adopt();

        $label = static::getContainer()->get(LabelResolver::class)->customChain(['Clients', 'Acme'], $this->account);

        self::assertInstanceOf(Label::class, $label);
        self::assertSame($this->account, $label->account);
        self::assertSame($this->account, $label->parent?->account);
        self::assertNull($label->usr);
    }

    /** The administrator giving the first access row is what moves them. */
    public function testGivingAccessAdoptsTheLabels(): void
    {
        $admin = $this->person('admin', ['ROLE_ADMIN']);
        $label = $this->bound($this->seedLabel('Projects'), $this->account);

        $this->client->loginUser($admin);
        $token = $this->csrf('admin-mailbox-access-' . $this->account->id);

        $this->client->request('POST', sprintf('/admin/mailboxes/%d/access/add', $this->account->id), [
            '_token' => $token,
            'member' => 'user:' . $this->person('member')->id,
        ]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame($this->account->id, $this->em->find(Label::class, $label->id)?->account?->id);
    }

    /**
     * A member who may organize puts the mailbox's label on its mail; a
     * person's label never goes on it, the owner's included. Picked for the
     * mailbox's mail, a person's label names a path, and the mailbox's own
     * label with it goes on instead, made there if it has none (#1347).
     */
    public function testAnOrganizerLabelsWithTheMailboxsLabelsOnly(): void
    {
        $thread   = $this->thread('Project kickoff');
        $projects = $this->bound($this->seedLabel('Projects'), $this->account);
        $this->adopt();

        $member   = $this->person('member');
        $personal = $this->personalLabel($member, 'Mine');
        $this->share($member, MailRight::Organize);

        $this->client->loginUser($member);

        $this->act($thread->id, 'label', ['labelId' => $projects->id, 'attach' => true]);
        self::assertResponseIsSuccessful();
        self::assertContains($projects->id, $this->threadLabels($thread->id));

        $this->act($thread->id, 'label', ['labelId' => $personal->id, 'attach' => true]);
        self::assertResponseIsSuccessful();
        $mailboxMine = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Mine']);
        self::assertInstanceOf(Label::class, $mailboxMine, 'the mailbox was not given its own "Mine"');
        self::assertContains($mailboxMine->id, $this->threadLabels($thread->id));
        self::assertNotContains($personal->id, $this->threadLabels($thread->id), 'the member\'s own label is on the mailbox\'s mail');

        // Picked again, from the toolbar: the same label, not a second one.
        $this->bulk('label', [$thread->id], ['labelId' => $personal->id]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->em->getRepository(Label::class)->findBy(['account' => $this->account->id, 'name' => 'Mine']));

        $owner  = $this->em->find(User::class, $this->user->id);
        self::assertInstanceOf(User::class, $owner);
        $owners = $this->personalLabel($owner, 'Owner only');
        $this->client->loginUser($owner);

        $this->act($thread->id, 'label', ['labelId' => $owners->id, 'attach' => true]);
        self::assertResponseIsSuccessful();
        self::assertNotContains($owners->id, $this->threadLabels($thread->id), 'the owner\'s own label is on the mailbox\'s mail');

        $this->bulk('label', [$thread->id], ['labelId' => $projects->id, 'attach' => false]);
        self::assertResponseIsSuccessful();
        self::assertNotContains($projects->id, $this->threadLabels($thread->id));
    }

    /** A reader sees the mailbox's labels and opens their lists, and changes nothing. */
    public function testAReaderSeesTheLabelsAndUsesNone(): void
    {
        $thread   = $this->thread('Project kickoff');
        $projects = $this->bound($this->seedLabel('Projects'), $this->account);
        $thread->addLabel($projects);
        $thread->messages->first()?->addLabel($projects);
        $this->em->flush();
        $this->adopt();

        $reader = $this->person('reader');
        $this->share($reader);
        $this->client->loginUser($reader);

        $page = $this->client->request('GET', sprintf('/mail/label/%d?account=%d', $projects->id, $this->account->id));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Project kickoff', $page->text());

        $this->act($thread->id, 'label', ['labelId' => $projects->id, 'attach' => false]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', sprintf('/labels/%d/edit', $projects->id));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', sprintf('/labels/%d/delete', $projects->id));
        self::assertResponseStatusCodeSame(403);

        $stranger = $this->person('stranger');
        $this->client->loginUser($stranger);
        $this->client->request('GET', sprintf('/mail/label/%d?account=%d', $projects->id, $this->account->id));
        self::assertResponseStatusCodeSame(403);
    }

    /** Made under the mailbox, a new label is the mailbox's; a member renames it. */
    public function testAnOrganizerMakesAndRenamesTheMailboxsLabels(): void
    {
        $this->adopt();
        $member = $this->person('member');
        $this->share($member, MailRight::Organize);
        $this->client->loginUser($member);

        $page = $this->client->request('GET', sprintf('/labels/new?account=%d', $this->account->id));
        self::assertResponseIsSuccessful();

        $form = $page->filter('form')->form();
        $this->client->submit($form, ['label[name]' => 'Escalations']);
        self::assertResponseIsSuccessful();

        $label = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->account->id, 'name' => 'Escalations']);
        self::assertInstanceOf(Label::class, $label);
        self::assertNull($label->usr);

        $page = $this->client->request('GET', sprintf('/labels/%d/edit', $label->id));
        self::assertResponseIsSuccessful();

        $form = $page->filter('form')->form();
        $this->client->submit($form, ['label[name]' => 'Escalated']);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame('Escalated', $this->em->find(Label::class, $label->id)?->name);

        // Another mailbox's label of the same name is no conflict.
        $page = $this->client->request('GET', '/labels/new');
        $form = $page->filter('form')->form();
        $this->client->submit($form, ['label[name]' => 'Escalated']);
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->em->getRepository(Label::class)->findOneBy(['usr' => $member->id, 'name' => 'Escalated']));
    }

    /**
     * The conversation's pickers offer the mailbox's labels, and the reader's
     * own as names to be made there (#1347) — nothing to somebody who only
     * reads it.
     */
    public function testTheConversationOffersTheMailboxsLabels(): void
    {
        $thread   = $this->thread('Project kickoff');
        $projects = $this->bound($this->seedLabel('Projects'), $this->account);
        $this->adopt();

        $member   = $this->person('member');
        $personal = $this->personalLabel($member, 'Mine');
        $this->share($member, MailRight::Organize);

        $this->client->loginUser($member);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $page->filter(sprintf('[data-controller~="mail--label-menu"] [data-label-id="%d"]', $projects->id))->count());
        self::assertGreaterThan(0, $page->filter(sprintf('[data-controller~="mail--label-menu"] [data-label-id="%d"]', $personal->id))->count());

        $reader = $this->person('reader');
        $this->share($reader);
        $this->client->loginUser($reader);
        $page = $this->client->request('GET', '/mail/thread/' . $thread->id);

        self::assertCount(0, $page->filter(sprintf('[data-controller~="mail--label-menu"] [data-label-id="%d"]', $projects->id)));
    }

    private function adopt(): void
    {
        static::getContainer()->get(MailboxLabels::class)->adopt($this->account);
    }

    private function bound(Label $label, Account $account): Label
    {
        $binding          = new LabelBinding();
        $binding->label   = $label;
        $binding->account = $account;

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

    private function personalLabel(User $user, string $name): Label
    {
        $label            = new Label();
        $label->usr       = $user;
        $label->name      = $name;
        $label->isVisible = true;

        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }

    /** @return list<int> */
    private function threadLabels(int $threadId): array
    {
        return array_map(intval(...), $this->connection->fetchFirstColumn(
            'SELECT label_id FROM thread_label WHERE message_thread_id = ?',
            [$threadId],
        ));
    }

    /** @param array<string, mixed> $body */
    private function act(int $threadId, string $action, array $body = []): void
    {
        $token = $this->csrf('ajax');

        $this->client->request('POST', sprintf('/status/thread/%d/%s', $threadId, $action), [], [], [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_X-CSRF-Token' => $token,
        ], (string) json_encode($body));
    }

    /**
     * @param list<int>            $ids
     * @param array<string, mixed> $extra
     */
    private function bulk(string $action, array $ids, array $extra = []): void
    {
        $token = $this->csrf('ajax');

        $this->client->request('POST', '/status/bulk/' . $action, [], [], [
            'CONTENT_TYPE'      => 'application/json',
            'HTTP_X-CSRF-Token' => $token,
        ], (string) json_encode(['ids' => $ids, 'type' => 'thread', ...$extra]));
    }

    /**
     * A member who put the mailbox in their inbox sees its labels with theirs
     * (#1347), until they switch "Show its labels" off, which keeps the mail
     * and leaves the labels out of their list.
     */
    public function testAMemberSeesItsLabelsWithTheirsUntilTheySwitchThemOff(): void
    {
        $this->bound($this->seedLabel('Projects'), $this->account);
        $this->adopt();

        $member = $this->person('member');
        $this->share($member);

        $inbox = new UnifiedInbox($member, null);
        $this->em->persist($inbox);

        $preference        = new SharedMailboxPreference($this->account, $member);
        $preference->inbox = $inbox;
        $this->em->persist($preference);
        $this->em->flush();

        self::assertSame(['Projects'], $this->memberRows($member));

        $preference->showLabels = false;
        $this->em->flush();

        self::assertSame([], $this->memberRows($member));
    }

    /** @return list<string> the names of the member's merged label rows */
    private function memberRows(User $member): array
    {
        $groups = new LabelGroups(static::getContainer()->get(LabelRepository::class));

        return array_map(static fn ($row): string => $row->name, $groups->roots($member));
    }

    private function share(User $member, MailRight $mail = MailRight::Read): void
    {
        $row            = AccountAccess::forUser($this->account, $member);
        $row->mailRight = $mail;

        $this->em->persist($row);
        $this->em->flush();
    }

    /** @param list<string> $roles */
    private function person(string $tag, array $roles = ['ROLE_USER']): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Shared';
        $user->roles     = $roles;
        $user->password  = 'x';

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /** A token in the session the browser carries, as SharedMailboxTest does it. */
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

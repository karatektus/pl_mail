<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * One filter, ticked per mailbox (#1347).
 *
 * Every mailbox owns its labels and runs its own rules, so a person's filter
 * runs as a copy on each mailbox ticked. The claims: saving makes a copy per
 * tick, naming each mailbox's own label with the path; unticking takes the
 * copy away; an edit reaches every copy; deleting the filter takes them
 * along; the list says where a filter runs; a new filter is ticked for every
 * mailbox of the person's own.
 */
final class FilterCopiesTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private const array FROM_SHOP = ['operator' => 'AND', 'conditions' => [['fromDomain' => 'shop.example']]];

    private KernelBrowser $client;
    private Connection $connection;
    private Account $second;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $container        = static::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->second                 = new Account();
        $this->second->usr            = $this->user;
        $this->second->name           = 'Second';
        $this->second->nickname       = 'Second';
        $this->second->email          = uniqid('second-', true) . '@example.test';
        $this->second->username       = uniqid('second-', true);
        $this->second->imapHost       = 'imap.example.test';
        $this->second->imapPort       = 993;
        $this->second->imapEncryption = 'ssl';
        $this->second->authType       = 'password';
        $this->second->mailEnabled    = true;
        $this->em->persist($this->second);

        $this->account->ownsLabels = true;
        $this->second->ownsLabels  = true;
        $this->em->flush();

        $this->client->loginUser($this->user);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testANewFilterIsTickedForEveryMailboxOfYourOwn(): void
    {
        $editor = $this->client->request('GET', '/settings/filters/new');
        self::assertResponseIsSuccessful();

        $ticked = $editor->filter('[data-filter-runs-on] input[name="runsOn[]"]:checked')->each(static fn ($box): string => (string) $box->attr('value'));
        sort($ticked);

        $expected = [(string) $this->account->id, (string) $this->second->id];
        sort($expected);

        self::assertSame($expected, $ticked);
    }

    public function testSavingMakesACopyPerMailboxWithItsOwnLabel(): void
    {
        $receipts = $this->label($this->account, 'Receipts');

        $this->save('Shop receipts', $receipts, [$this->account, $this->second]);

        $filter = $this->filter('Shop receipts');
        self::assertNotNull($filter->usr, 'the filter stays the person\'s');

        $copies = $this->copiesOf($filter);
        self::assertCount(2, $copies);

        $madeOnSecond = $this->em->getRepository(Label::class)->findOneBy(['account' => $this->second->id, 'name' => 'Receipts']);
        self::assertInstanceOf(Label::class, $madeOnSecond, 'the second mailbox was not given its own Receipts');

        self::assertSame($receipts->id, $copies[(int) $this->account->id]->actions[0]['labelId']);
        self::assertSame($madeOnSecond->id, $copies[(int) $this->second->id]->actions[0]['labelId']);
        self::assertSame(self::FROM_SHOP, $copies[(int) $this->second->id]->conditions);
    }

    /** The mailbox's "invoices" is the copy's "Invoices": no second one is made. */
    public function testACopyTakesTheMailboxsLabelWhateverItsCase(): void
    {
        $receipts = $this->label($this->account, 'Invoices');
        $theirs   = $this->label($this->second, 'invoices');

        $this->save('Shop receipts', $receipts, [$this->account, $this->second]);

        $copies = $this->copiesOf($this->filter('Shop receipts'));
        self::assertSame($theirs->id, $copies[(int) $this->second->id]->actions[0]['labelId']);
        self::assertCount(1, $this->em->getRepository(Label::class)->findBy(['account' => $this->second->id]), 'a second spelling was made');
    }

    public function testUntickingTakesTheCopyAwayAndAnEditReachesTheRest(): void
    {
        $receipts = $this->label($this->account, 'Receipts');
        $this->save('Shop receipts', $receipts, [$this->account, $this->second]);
        $filter = $this->filter('Shop receipts');

        $this->save('Shop receipts, renamed', $receipts, [$this->account], $filter);

        $copies = $this->copiesOf($this->filter('Shop receipts, renamed'));
        self::assertSame([(int) $this->account->id], array_keys($copies));
        self::assertSame('Shop receipts, renamed', $copies[(int) $this->account->id]->name);
    }

    public function testDeletingTheFilterTakesItsCopiesAlong(): void
    {
        $receipts = $this->label($this->account, 'Receipts');
        $this->save('Shop receipts', $receipts, [$this->account, $this->second]);
        $filter = $this->filter('Shop receipts');

        $this->client->request('POST', sprintf('/settings/filters/%d/delete', $filter->id), ['_token' => $this->csrf('mail_rule_delete' . $filter->id)]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        self::assertSame([], $this->em->getRepository(MailRule::class)->findBy(['template' => $filter->id]));
        self::assertSame([], $this->em->getRepository(MailRule::class)->findBy(['name' => 'Shop receipts']));
    }

    public function testTheListSaysWhereAFilterRunsAndLeavesItsCopiesOut(): void
    {
        $receipts = $this->label($this->account, 'Receipts');
        $this->save('Shop receipts', $receipts, [$this->second]);
        $this->save('Nowhere', $receipts, []);

        $list = $this->client->request('GET', '/settings/filters/list');
        self::assertResponseIsSuccessful();

        $badges = $list->filter('[data-filter-runs-on-badge]')->each(static fn ($badge): string => trim($badge->text()));
        self::assertContains('Second', $badges);
        self::assertContains('Runs nowhere', $badges);
        self::assertCount(1, $list->filter('[data-rule-position]')->reduce(static fn ($row): bool => str_contains((string) $row->closest('li')?->text(), 'Shop receipts')), 'a copy was listed beside its filter');
    }

    public function testEditingAMailboxsCopyOnItsOwnUnlinksIt(): void
    {
        $receipts = $this->label($this->account, 'Receipts');
        $this->save('Shop receipts', $receipts, [$this->account]);
        $copy = $this->copiesOf($this->filter('Shop receipts'))[(int) $this->account->id];

        $this->client->request('POST', '/settings/filters/save', [
            '_token'     => $this->csrf('mail_rule_save'),
            'id'         => (string) $copy->id,
            'name'       => 'Mailbox only',
            'conditions' => json_encode(self::FROM_SHOP),
            'actions'    => json_encode([['type' => 'star']]),
        ]);
        self::assertResponseIsSuccessful();

        $this->em->clear();
        $edited = $this->em->find(MailRule::class, $copy->id);
        self::assertInstanceOf(MailRule::class, $edited);
        self::assertNull($edited->template, 'the mailbox\'s own edit is no longer a copy');
        self::assertSame('Shop receipts', $this->filter('Shop receipts')->name);
    }

    // ---------------------------------------------------------------- helpers

    /** @param list<Account> $runsOn */
    private function save(string $name, Label $label, array $runsOn, ?MailRule $rule = null): void
    {
        $this->client->request('POST', '/settings/filters/save', [
            '_token'     => $this->csrf('mail_rule_save'),
            'id'         => null === $rule ? '' : (string) $rule->id,
            'name'       => $name,
            'conditions' => json_encode(self::FROM_SHOP),
            'actions'    => json_encode([['type' => 'applyLabel', 'labelId' => $label->id]]),
            'runsOn'     => array_map(static fn (Account $account): string => (string) $account->id, $runsOn),
        ]);
        self::assertResponseIsSuccessful();
    }

    private function label(Account $account, string $name): Label
    {
        $label          = new Label();
        $label->account = $this->em->find(Account::class, $account->id);
        $label->name    = $name;
        $this->em->persist($label);
        $this->em->flush();

        return $label;
    }

    private function filter(string $name): MailRule
    {
        $this->em->clear();
        $filter = $this->em->getRepository(MailRule::class)->findOneBy(['name' => $name, 'template' => null, 'account' => null]);
        self::assertInstanceOf(MailRule::class, $filter);

        return $filter;
    }

    /** @return array<int, MailRule> by mailbox id */
    private function copiesOf(MailRule $filter): array
    {
        $copies = [];

        foreach ($this->em->getRepository(MailRule::class)->findBy(['template' => $filter->id]) as $copy) {
            $copies[(int) $copy->account?->id] = $copy;
        }

        return $copies;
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

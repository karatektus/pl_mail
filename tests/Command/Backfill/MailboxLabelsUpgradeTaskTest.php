<?php

declare(strict_types=1);

namespace App\Tests\Command\Backfill;

use App\Command\Backfill\MailboxLabelsUpgradeTask;
use App\Domain\DTO\Push\NotifyScope;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Label\Label;
use App\Entity\Label\LabelBinding;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Every mailbox ends up owning its labels and filters (#1347), with nothing
 * lost on the way: each account keeps its binding and its mail on a label of
 * its own, a filter for every account reaches each mailbox as a linked copy,
 * and a notification switch follows the label it was for.
 *
 * The person has two mailboxes with an "Invoices" label on both, a "Bank"
 * only on the first and a "Someday" on neither — the case the issue is
 * written around. Against the real container and database: the task is only
 * worth anything as what MailboxLabels, MailboxRules and the label
 * repository do together.
 */
final class MailboxLabelsUpgradeTaskTest extends KernelTestCase
{
    use SeedsMarkerFixtures;

    private const array FROM_SENDER = ['operator' => 'AND', 'conditions' => [['fromAddress' => 'sender@example.test']]];

    private Connection $connection;
    private Account $second;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);

        // Never committed, so the suite leaves nothing behind.
        $this->connection->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->second  = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    /**
     * A label on both mailboxes becomes one label per mailbox, each with the
     * binding and the mail it had; one on a single mailbox moves as it is.
     */
    public function testEachMailboxKeepsItsBindingAndItsMailOnALabelOfItsOwn(): void
    {
        $invoices = $this->seedLabel('Invoices');
        $bank     = $this->seedLabel('Bank');
        $first    = $this->bound($invoices, $this->account);
        $second   = $this->bound($invoices, $this->second);
        $this->bound($bank, $this->account);

        $onFirst  = $this->labelledMessage($this->account, $invoices);
        $onSecond = $this->labelledMessage($this->second, $invoices);

        $this->runTask();

        $firstInvoices  = $this->mailboxLabel($this->account, 'Invoices');
        $secondInvoices = $this->mailboxLabel($this->second, 'Invoices');

        self::assertNotSame($firstInvoices->id, $secondInvoices->id, 'the two mailboxes still share one label');
        self::assertSame($first->id, $firstInvoices->bindingFor($this->find($this->account))?->id, 'the first mailbox\'s binding was not kept');
        self::assertSame($second->id, $secondInvoices->bindingFor($this->find($this->second))?->id, 'the second mailbox\'s binding was not kept');

        self::assertTrue($this->labelsOf($onFirst)->contains($firstInvoices), 'mail on the first mailbox lost its label');
        self::assertTrue($this->labelsOf($onSecond)->contains($secondInvoices), 'mail on the second mailbox lost its label');

        $movedBank = $this->em->find(Label::class, $bank->id);
        self::assertSame($this->account->id, $movedBank?->account?->id, 'a label on one mailbox was not moved as it is');
    }

    /** A label on no mailbox has no mail to say whose it is, and stays the person's. */
    public function testALabelOnNoMailboxStaysThePersons(): void
    {
        $someday = $this->seedLabel('Someday');

        $this->runTask();

        $kept = $this->em->find(Label::class, $someday->id);
        self::assertSame($this->user->id, $kept?->usr?->id);
        self::assertNull($kept->account);
    }

    /**
     * A filter for every account reaches each mailbox as a copy linked to it,
     * pointed at that mailbox's label, rather than running nowhere.
     */
    public function testAFilterForEveryAccountReachesEachMailboxAsALinkedCopy(): void
    {
        $invoices = $this->seedLabel('Invoices');
        $this->bound($invoices, $this->account);
        $this->bound($invoices, $this->second);

        $rule = $this->rule('Invoices', null, [['type' => 'applyLabel', 'labelId' => $invoices->id]]);

        $this->runTask();

        foreach ([$this->account, $this->second] as $mailbox) {
            $copy = $this->em->getRepository(MailRule::class)->findOneBy(['account' => $mailbox->id, 'name' => 'Invoices']);

            self::assertInstanceOf(MailRule::class, $copy, 'a mailbox got no copy of the filter');
            self::assertTrue($copy->ofMailbox);
            self::assertSame($rule->id, $copy->template?->id, 'the copy does not remember the filter it came from');
            self::assertSame($this->mailboxLabel($mailbox, 'Invoices')->id, $copy->actions[0]['labelId']);
        }
    }

    /** A notification switch for a label that was split is on for every mailbox's. */
    public function testANotificationSwitchFollowsTheLabelItWasFor(): void
    {
        $invoices = $this->seedLabel('Invoices');
        $this->bound($invoices, $this->account);
        $this->bound($invoices, $this->second);

        $this->user->notifyScopes = [NotifyScope::label((int) $invoices->id)];
        $this->em->flush();

        $this->runTask();

        $user = $this->em->find(User::class, $this->user->id);
        self::assertInstanceOf(User::class, $user);

        foreach ([$this->account, $this->second] as $mailbox) {
            self::assertTrue($user->notifiesFor(NotifyScope::label((int) $this->mailboxLabel($mailbox, 'Invoices')->id)));
        }
    }

    /** Run again, it finds nothing left to do, so a killed run can simply be repeated. */
    public function testASecondRunChangesNothing(): void
    {
        $invoices = $this->seedLabel('Invoices');
        $this->bound($invoices, $this->account);
        $this->bound($invoices, $this->second);
        $this->rule('Invoices', null, [['type' => 'applyLabel', 'labelId' => $invoices->id]]);

        $this->runTask();
        $copies = $this->em->getRepository(MailRule::class)->count(['name' => 'Invoices']);

        self::assertStringContainsString('0 mailbox(es)', $this->runTask());
        self::assertTrue($this->find($this->account)->ownsLabels);
        self::assertTrue($this->find($this->second)->ownsLabels);
        self::assertSame($copies, $this->em->getRepository(MailRule::class)->count(['name' => 'Invoices']), 'a second run copied the filter again');
    }

    // ---------------------------------------------------------------- helpers

    private function runTask(): string
    {
        $output = new BufferedOutput();

        self::getContainer()->get(MailboxLabelsUpgradeTask::class)->run(new SymfonyStyle(new ArrayInput([]), $output));

        $this->em->clear();

        return $output->fetch();
    }

    private function bound(Label $label, Account $account): LabelBinding
    {
        $binding          = new LabelBinding();
        $binding->label   = $label;
        $binding->account = $account;
        $label->addBinding($binding);

        $this->em->persist($binding);
        $this->em->flush();

        return $binding;
    }

    private function labelledMessage(Account $account, Label $label): Message
    {
        $mine          = $this->account;
        $this->account = $account;
        $thread        = $this->thread('Invoice');
        $this->account = $mine;

        $message = $thread->messages->first();
        self::assertInstanceOf(Message::class, $message);

        $message->addLabel($label);
        $thread->addLabel($label);
        $this->em->flush();

        return $message;
    }

    /** @param list<array<string, mixed>> $actions */
    private function rule(string $name, ?Account $account, array $actions): MailRule
    {
        $rule             = new MailRule();
        $rule->usr        = $this->user;
        $rule->name       = $name;
        $rule->account    = $account;
        $rule->conditions = self::FROM_SENDER;
        $rule->actions    = $actions;

        $this->em->persist($rule);
        $this->em->flush();

        return $rule;
    }

    private function mailboxLabel(Account $account, string $name): Label
    {
        $label = $this->em->getRepository(Label::class)->findOneBy(['account' => $account->id, 'name' => $name]);
        self::assertInstanceOf(Label::class, $label, sprintf('no %s of the mailbox\'s own', $name));

        return $label;
    }

    private function find(Account $account): Account
    {
        $found = $this->em->find(Account::class, $account->id);
        self::assertInstanceOf(Account::class, $found);

        return $found;
    }

    /** @return Collection<int, Label> */
    private function labelsOf(Message $message): Collection
    {
        $found = $this->em->find(Message::class, $message->id);
        self::assertInstanceOf(Message::class, $found);

        return $found->labels;
    }
}

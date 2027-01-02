<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Entity\Mail\Account;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Service\Mail\AccountCreator;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A mailbox added from now on owns its labels and filters from the start
 * (#1347), and the person's filters for every account reach it as copies.
 *
 * Without this, a new account would file its folders under the person's
 * labels until the upgrade task — which has run once already — came round
 * again, which it never does, and a filter for every account would run on
 * none of its mail: the person's own rule runs nowhere once their mailboxes
 * own their filters.
 */
final class AccountCreatorLabelsTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em         = self::getContainer()->get(EntityManagerInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);

        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testANewMailboxOwnsItsLabelsAndGetsThePersonsFilters(): void
    {
        $user = new User();
        $user->email     = uniqid('creator-', true) . '@example.test';
        $user->nameFirst = 'Creator';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        $rule             = new MailRule();
        $rule->usr        = $user;
        $rule->name       = 'Star the boss';
        $rule->conditions = ['operator' => 'AND', 'conditions' => [['fromAddress' => 'boss@example.test']]];
        $rule->actions    = [['type' => 'star']];
        $this->em->persist($rule);
        $this->em->flush();

        $creator = self::getContainer()->get(AccountCreator::class);
        $account = $creator->blank();

        $account->name     = 'New';
        $account->email    = uniqid('new-', true) . '@example.test';
        $account->username = $account->email;
        $account->imapHost = 'imap.example.test';
        $account->smtpHost = 'smtp.example.test';

        // Managed, so the person's mailbox policy is not what is tested here.
        $creator->createManaged($account, $user);
        $this->em->clear();

        $stored = $this->em->find(Account::class, $account->id);
        self::assertInstanceOf(Account::class, $stored);
        self::assertTrue($stored->ownsLabels, 'a new mailbox does not own its labels');

        $copy = $this->em->getRepository(MailRule::class)->findOneBy(['account' => $account->id, 'name' => 'Star the boss']);
        self::assertInstanceOf(MailRule::class, $copy, 'the person\'s filter for every account did not reach the new mailbox');
        self::assertSame($rule->id, $copy->template?->id);
    }
}

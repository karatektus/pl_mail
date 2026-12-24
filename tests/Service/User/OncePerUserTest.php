<?php

declare(strict_types=1);

namespace App\Tests\Service\User;

use App\Entity\Calendar\Calendar;
use App\Entity\Mail\Account;
use App\Entity\Task\TaskList;
use App\Entity\User\User;
use App\Service\Calendar\CalendarProvisioner;
use App\Service\Task\TaskListProvisioner;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Two callers setting up the same user at the same moment (#1273): what they
 * would each create is created once, for the calendars and the task list alike.
 *
 * Two kernels, so two database connections. The first creates the row and
 * has not committed; the second must wait for it instead of creating its own.
 * One process cannot wait on itself, so waiting is seen as the lock timeout.
 *
 * The user is committed, because the other connection has to see them, and
 * deleted afterwards.
 */
final class OncePerUserTest extends KernelTestCase
{
    private KernelInterface $other;
    private ContainerInterface $first;
    private ContainerInterface $second;
    private int $userId;
    private int $accountId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->first = self::getContainer();

        $this->other = self::createKernel();
        $this->other->boot();
        $second = $this->other->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $second);
        $this->second = $second;

        $user            = new User();
        $user->email     = 'provision-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Provision';
        $user->nameLast  = 'Fixture';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $account                 = new Account();
        $account->usr            = $user;
        $account->email          = 'Provision Fixture';
        $account->username       = 'provision-fixture@example.test';
        $account->imapHost       = 'localhost';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost       = 'localhost';
        $account->smtpPort       = 587;
        $account->smtpEncryption = 'starttls';
        $account->password       = 'x';
        $account->authType       = 'password';

        $em = $this->em($this->first);
        $em->persist($user);
        $em->persist($account);
        $em->flush();

        $this->userId    = (int) $user->id;
        $this->accountId = (int) $account->id;
    }

    protected function tearDown(): void
    {
        foreach ([$this->first, $this->second] as $container) {
            $connection = $container->get(Connection::class);

            while (true === $connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }

        $connection = $this->first->get(Connection::class);
        $connection->executeStatement('DELETE FROM calendar WHERE usr_id = ?', [$this->userId]);
        $connection->executeStatement('DELETE FROM task_list WHERE usr_id = ?', [$this->userId]);
        $connection->executeStatement('DELETE FROM account WHERE id = ?', [$this->accountId]);
        $connection->executeStatement('DELETE FROM "user" WHERE id = ?', [$this->userId]);

        $this->other->shutdown();

        parent::tearDown();
    }

    public function testTheDefaultCalendarIsCreatedOnce(): void
    {
        $this->assertCreatedOnce(
            fn (ContainerInterface $container): Calendar => $this->provisioner($container)->defaultFor($this->user($container)),
        );
    }

    public function testAnAccountsCalendarIsCreatedOnce(): void
    {
        $this->assertCreatedOnce(function (ContainerInterface $container): ?Calendar {
            $account = $this->em($container)->find(Account::class, $this->accountId);
            self::assertInstanceOf(Account::class, $account);

            return $this->provisioner($container)->forAccount($account);
        });
    }

    public function testTheDefaultTaskListIsCreatedOnce(): void
    {
        $this->assertCreatedOnce(
            fn (ContainerInterface $container): TaskList => $container->get(TaskListProvisioner::class)->defaultFor($this->user($container)),
            'task_list',
        );
    }

    /** @param callable(ContainerInterface): (Calendar|TaskList|null) $provision */
    private function assertCreatedOnce(callable $provision, string $table = 'calendar'): void
    {
        $connection = $this->first->get(Connection::class);
        $connection->beginTransaction();
        $created = $provision($this->first);
        $this->em($this->first)->flush();

        $this->second->get(Connection::class)->executeStatement("SET lock_timeout = '200ms'");

        try {
            $provision($this->second);
            $this->em($this->second)->flush();
            self::fail('the second caller created its own instead of waiting for the first');
        } catch (DriverException $e) {
            self::assertSame('55P03', $e->getSQLState(), 'it waited, and gave up only for the timeout');
            // A second default task list is held up by its unique index as well,
            // but only to be refused with an error once the first is committed.
            self::assertStringContainsString('pg_advisory', (string) $e->getQuery()?->getSQL(), 'and it waited before creating anything');
        }

        $connection->commit();
        $this->second->get('doctrine')->resetManager();

        self::assertSame($created?->id, $provision($this->second)?->id, 'and then it finds the one that is there');
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM ' . $table . ' WHERE usr_id = ?', [$this->userId]));
    }

    private function user(ContainerInterface $container): User
    {
        $user = $this->em($container)->find(User::class, $this->userId);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function em(ContainerInterface $container): EntityManagerInterface
    {
        return $container->get(EntityManagerInterface::class);
    }

    private function provisioner(ContainerInterface $container): CalendarProvisioner
    {
        return $container->get(CalendarProvisioner::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Repository\Mail\Account;

use App\Domain\Enum\Account\IncomingProtocol;
use App\Entity\Mail\Account;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * @extends ServiceEntityRepository<Account>
 */
class AccountRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Account::class);
    }

    /**
     * The pictures plMail itself holds for each of these addresses, keyed by
     * the lower-cased address, in two maps:
     *
     * - `users`: the profile picture of the plMail user behind the address
     *   (#639), when one of their accounts is that address. Across users on
     *   purpose: a colleague on the same server is a sender like any other,
     *   and the picture they chose for themselves is the one they would want
     *   shown on their mail — it is what the top bar shows them.
     * - `accounts`: the account's own picture (#707), worn by its address and
     *   every alias of it, for accounts with a picture.
     *
     * The oldest user or account wins where two claim one address.
     *
     * One query for all three ways in, because this runs for every page with
     * a sender row on it and the list pages have a query budget
     * (ThreadListQueryBudgetTest): #707 adding its two as queries of their
     * own put the label and search lists over theirs. SQL for the UNION,
     * which DQL cannot say.
     *
     * @param list<string> $emails lower-cased
     *
     * @return array{
     *     users: array<string, array{userId: int, avatar: string}>,
     *     accounts: array<string, array{accountId: int, picture: string}>,
     * }
     */
    public function picturesByEmail(array $emails): array
    {
        $pictures = ['users' => [], 'accounts' => []];

        if ([] === $emails) {
            return $pictures;
        }

        /** @var list<array{kind: string, email: string, owner: int|string, file: string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT \'users\' AS kind, LOWER(a.email) AS email, u.id AS owner, u.avatar AS file
               FROM account a
               JOIN "user" u ON u.id = a.usr_id
              WHERE u.avatar IS NOT NULL AND LOWER(a.email) IN (:emails)
             UNION ALL
             SELECT \'accounts\', LOWER(a.email), a.id, a.picture
               FROM account a
              WHERE a.picture IS NOT NULL AND LOWER(a.email) IN (:emails)
             UNION ALL
             SELECT \'accounts\', LOWER(al.address), a.id, a.picture
               FROM email_alias al
               JOIN account a ON a.id = al.account_id
              WHERE a.picture IS NOT NULL AND LOWER(al.address) IN (:emails)
             ORDER BY owner',
            ['emails' => $emails],
            ['emails' => ArrayParameterType::STRING],
        );

        foreach ($rows as $row) {
            if ('users' === $row['kind']) {
                $pictures['users'][$row['email']] ??= ['userId' => (int) $row['owner'], 'avatar' => (string) $row['file']];
            } else {
                $pictures['accounts'][$row['email']] ??= ['accountId' => (int) $row['owner'], 'picture' => (string) $row['file']];
            }
        }

        return $pictures;
    }

    /**
     * Every account a JMAP push channel should be held open for.
     *
     * JMAP, push left on — the same switch the Gmail and Graph subscriptions
     * honour — and at least one service switched on (#575). Any one, not mail
     * alone: a JMAP server pushes one stream of state changes for mail,
     * calendars and contacts together, and JmapPushFanout hands each type to
     * a handler that checks its own switch. A Fastmail account kept for its
     * calendar still wants to hear about a moved meeting at once rather than
     * at the next sweep. QueryBuilder for the OR, which findBy() cannot say.
     * Fetched whole: the listener needs the credentials on each to open its
     * stream.
     *
     * @return list<Account>
     */
    public function findJmapForPush(): array
    {
        return $this->createQueryBuilder('account')
            ->andWhere('account.incomingProtocol = :jmap')
            ->andWhere('account.pushEnabled = true')
            ->andWhere('account.mailEnabled = true OR account.calendarEnabled = true OR account.contactsEnabled = true OR account.tasksEnabled = true')
            ->setParameter('jmap', IncomingProtocol::Jmap)
            ->orderBy('account.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * QueryBuilder because the ordering is an expression, not a field:
     * LOWER(COALESCE(email, username)) sorts an account that has no display
     * address under the one it logs in with, case-insensitively. findBy()
     * orders by mapped fields and can express neither the fallback nor the
     * case folding.
     *
     * @return iterable<Account>
     */
    public function findForUserOrderedByName(UserInterface $user): array
    {
        return $this->createQueryBuilder('account')
            ->addSelect('LOWER(COALESCE(account.email, account.username)) AS HIDDEN sortName')
            ->andWhere('account.usr = :usr')
            ->setParameter('usr', $user)
            ->orderBy('sortName', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The same expression ordering as findForUserOrderedByName(), used as the
     * tiebreak behind the user's own arrangement.
     *
     * @return iterable<Account>
     */
    public function findForUserOrdered(UserInterface $user): array
    {
        return $this->createQueryBuilder('account')
            ->addSelect('LOWER(COALESCE(account.email, account.username)) AS HIDDEN sortName')
            ->andWhere('account.usr = :usr')
            ->setParameter('usr', $user)
            ->orderBy('account.sortOrder', SortDirection::Ascending)
            ->addOrderBy('sortName', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * findForUserOrdered(), restricted to the accounts whose mail is switched on.
     *
     * The sidebar's list, and the reason this exists rather than a findBy():
     * the sidebar used to order by sortOrder alone. sortOrder defaults to 0 and
     * is only ever rewritten by a drag or a delete, so on an install where
     * nobody has dragged anything every account sits at 0 and Postgres returns
     * them in whatever order it likes — which is not the order the settings
     * page showed, and not a stable order either. The name tiebreak is what
     * makes an untouched install agree with settings instead of disagreeing
     * arbitrarily.
     *
     * @return list<Account>
     */
    public function findActiveForUserOrdered(UserInterface $user): array
    {
        return $this->createQueryBuilder('account')
            ->addSelect('LOWER(COALESCE(account.email, account.username)) AS HIDDEN sortName')
            ->andWhere('account.usr = :usr')
            ->andWhere('account.mailEnabled = true AND account.hidden = false')
            ->setParameter('usr', $user)
            ->orderBy('account.sortOrder', SortDirection::Ascending)
            ->addOrderBy('sortName', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function countForUser(UserInterface $user): int
    {
        return $this->count(['usr' => $user]);
    }

    /**
     * The mailboxes a person added themselves: what Maximum mailboxes counts.
     * One an administrator set up for them (#988) is not theirs to spend.
     */
    public function countOwnForUser(UserInterface $user): int
    {
        return $this->count(['usr' => $user, 'managed' => false]);
    }

    /**
     * Every mailbox an administrator set up (#988), by owner and address: the
     * ones Admin → Mailboxes can share (#597). Deleted people's are left out.
     *
     * @return list<Account>
     */
    public function findManagedOrdered(): array
    {
        /** @var list<Account> */
        return $this->createQueryBuilder('a')
            ->join('a.usr', 'u')->addSelect('u')
            ->where('a.managed = true')
            ->andWhere('u.deletedAt IS NULL')
            ->orderBy('LOWER(a.email)', SortDirection::Ascending)
            ->addOrderBy('a.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The mailboxes an administrator may send the instance's own mail from
     * (#97): those set up by an administrator, and their own. Never another
     * person's own mailbox, which nobody asked to have mail sent from.
     * With aliases, for the addresses each one offers.
     *
     * @return list<Account>
     */
    public function findSystemMailCandidates(User $admin): array
    {
        /** @var list<Account> */
        return $this->createQueryBuilder('a')
            ->join('a.usr', 'u')->addSelect('u')
            ->leftJoin('a.aliases', 'al')->addSelect('al')
            ->where('a.managed = true OR a.usr = :admin')
            ->andWhere('u.deletedAt IS NULL')
            ->setParameter('admin', $admin)
            ->orderBy('LOWER(a.email)', SortDirection::Ascending)
            ->addOrderBy('a.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Volume and last activity per account, for the admin sync overview.
     *
     * Raw SQL and correlated subqueries because a message attaches to an
     * account through the folders that keep it (IMAP) or through its thread
     * (Gmail API) — counted once however many folders keep it — and
     * that OR is not something Doctrine's API can traverse. Counted in the
     * database rather than by hydrating accounts and walking their collections:
     * the whole page is three numbers per account, and the alternative loads
     * every message on the install to produce them.
     *
     * @return list<array<string,mixed>>
     */
    public function findSyncOverviewRows(): array
    {
        return $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT
                a.id,
                a.email,
                a.mail_enabled,
                (SELECT COUNT(*) FROM message_thread t WHERE t.account_id = a.id) AS threads,
                (SELECT COUNT(*)
                   FROM message m
                   LEFT JOIN message_thread mt ON m.thread_id = mt.id
                  WHERE mt.account_id = a.id
                     OR EXISTS (SELECT 1 FROM message_location l JOIN mailbox mb ON mb.id = l.mailbox_id
                                 WHERE l.message_id = m.id AND mb.account_id = a.id)) AS messages,
                (SELECT MAX(t.last_message_at) FROM message_thread t WHERE t.account_id = a.id) AS last_activity
             FROM account a
             ORDER BY a.email',
        );
    }

    /**
     * One account that has something encrypted stored on it, or null when the
     * install has none yet.
     *
     * Hydrating the result is the point: EncryptedStringType decrypts on read,
     * so a wrong APP_ENCRYPTION_KEY surfaces here as a conversion error rather
     * than silently later. See EncryptionKeyProbe.
     *
     * Criteria rather than a QueryBuilder because it is still Doctrine's own
     * API — matching() is what expresses an OR of three null tests without
     * dropping to DQL.
     */
    public function findOneWithStoredCredentials(): ?Account
    {
        $criteria = Criteria::create()
            ->where(Criteria::expr()->orX(
                Criteria::expr()->neq('password', null),
                Criteria::expr()->neq('oauthRefreshToken', null),
                Criteria::expr()->neq('oauthAccessToken', null),
            ))
            ->setMaxResults(1);

        return $this->matching($criteria)->first() ?: null;
    }

    /**
     * Which of a user's mail-off accounts still hold mail, by id.
     *
     * Mail switched off keeps what was fetched (#575), and an account in that
     * state stays in the sidebar for as long as there is anything to read —
     * while one that never had mail, a Google account connected for its
     * calendar alone, has no business in a mail sidebar at all. This is the
     * line between the two.
     *
     * Only the switched-off accounts are asked about, because a switched-on one
     * is in the sidebar whatever it holds. EXISTS rather than a count: the
     * answer is yes or no, and idx_message_thread_account_last_message leads on
     * account_id, so the first thread found settles it.
     *
     * @return list<int>
     */
    public function findMailOffIdsHoldingMail(UserInterface $user): array
    {
        $rows = $this->createQueryBuilder('account')
            ->select('account.id')
            ->andWhere('account.usr = :usr')
            ->andWhere('account.mailEnabled = false')
            ->andWhere(sprintf('EXISTS (SELECT 1 FROM %s thread WHERE thread.account = account)', MessageThread::class))
            ->setParameter('usr', $user)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $rows);
    }

    /**
     * The ids of a user's mail-on accounts, as values a query can bind.
     *
     * @return list<int>
     */
    public function findActiveIdsForUser(User $user): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM account WHERE usr_id = ? AND mail_enabled = true AND hidden = false',
            [$user->id],
        );

        return array_map(intval(...), $ids);
    }

    /**
     * The accounts whose custom labels are still their owner's (#1347), for
     * the upgrade task that gives every mailbox its own. By owner, then in the
     * owner's order, so one person's accounts are adopted one after another.
     *
     * @return list<int>
     */
    public function findIdsNotOwningLabels(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM account WHERE owns_labels = false ORDER BY usr_id, sort_order, id',
        );

        return array_map(intval(...), $ids);
    }

    /**
     * Shared mailboxes with addresses in the Web Key Directory (#1035), for
     * WkdDirectory::find(). Few, if any; the JSON is compared as text, since
     * the column is plain JSON.
     *
     * @return list<Account>
     */
    public function findWithWkdPublished(): array
    {
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            "SELECT id FROM account WHERE wkd_published::text <> '[]' ORDER BY id",
        );

        return [] === $ids ? [] : $this->findBy(['id' => $ids], ['id' => 'ASC']);
    }

    /**
     * Everything that hangs off a mailbox through its owner, given to a new
     * owner (#1092, making it an organisation mailbox): its calendars and
     * their events, its task lists and their tasks, its address books and
     * their contacts, the date proposals found in its mail. And it taken out
     * of the old owner's own inboxes, which are theirs and not the mailbox's.
     *
     * Bulk updates rather than entities, because a mailbox can hold years of
     * events and contacts; the caller clears what it holds afterwards.
     */
    public function handOverCollections(Account $account, User $from, User $to): void
    {
        $em = $this->getEntityManager();

        $calendars = 'SELECT c.id FROM App\\Entity\\Calendar\\Calendar c WHERE c.account = :account';
        $books     = 'SELECT b.id FROM App\\Entity\\AddressBook\\AddressBook b WHERE b.account = :account';

        foreach ([
            'UPDATE App\\Entity\\Calendar\\Calendar x SET x.usr = :to WHERE x.usr = :from AND x.account = :account',
            'UPDATE App\\Entity\\Calendar\\CalendarEvent x SET x.usr = :to WHERE x.usr = :from AND x.calendar IN (' . $calendars . ')',
            'UPDATE App\\Entity\\Calendar\\CalendarEventOccurrence x SET x.usr = :to WHERE x.usr = :from AND x.calendar IN (' . $calendars . ')',
            'UPDATE App\\Entity\\Task\\TaskList x SET x.usr = :to WHERE x.usr = :from AND x.account = :account',
            'UPDATE App\\Entity\\Task\\Task x SET x.usr = :to WHERE x.usr = :from AND x.taskList IN (SELECT l.id FROM App\\Entity\\Task\\TaskList l WHERE l.account = :account)',
            'UPDATE App\\Entity\\Task\\TaskAttachment x SET x.usr = :to WHERE x.usr = :from AND x.task IN (SELECT t.id FROM App\\Entity\\Task\\Task t JOIN t.taskList l WHERE l.account = :account)',
            'UPDATE App\\Entity\\AddressBook\\AddressBook x SET x.usr = :to WHERE x.usr = :from AND x.account = :account',
            'UPDATE App\\Entity\\Contacts\\Contact x SET x.usr = :to WHERE x.usr = :from AND x.addressBook IN (' . $books . ')',
            'UPDATE App\\Entity\\Calendar\\EventProposal x SET x.usr = :to WHERE x.usr = :from AND x.message IN (SELECT m.id FROM App\\Entity\\Mail\\Message m WHERE m.account = :account)',
        ] as $dql) {
            $em->createQuery($dql)
                ->setParameter('to', $to)
                ->setParameter('from', $from)
                ->setParameter('account', $account)
                ->execute();
        }

        $em->createQuery('DELETE FROM App\\Entity\\Mail\\UnifiedInboxAccount x WHERE x.account = :account')
            ->setParameter('account', $account)
            ->execute();
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Security\AccessSweep;

use App\Domain\Enum\Mail\MailRight;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Jmap\Protocol\Capability;
use App\Jmap\Method\MethodRegistry;
use App\Jmap\Protocol\JmapProcessor;
use App\Jmap\Protocol\JmapRequest;
use App\Service\System\InstanceSwitches;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Every JMAP method refuses whoever may not reach Alice's things (#1091).
 *
 * Two ways in, both asked of every method the registry holds:
 *
 * 1. **Her account by id.** A stranger and an administrator naming Alice's
 *    `accountId` get `accountNotFound` or `forbidden`; a member with Read
 *    only gets `forbidden` from every method that writes. A method that
 *    answers anything else, or that judges its arguments before the account,
 *    fails here until it is listed with why.
 * 2. **Her ids under one's own account.** Alice lists her things with every
 *    `/get`; the stranger then asks for those very ids in their own account,
 *    with `/get` (none may come back) and `/set` destroy (none may go).
 *
 * Her rows are compared whole before and after, as in RouteAccessSweepTest.
 */
final class JmapAccessSweepTest extends KernelTestCase
{
    use SeedsAlice;

    /**
     * Methods with no account to refuse, with why: they act on the caller's
     * own settings or on nothing at all, whatever accountId says.
     *
     * @var array<string, string>
     */
    private const array NO_ACCOUNT = [
        'Core/echo'                => 'echoes its arguments back',
        'PushSubscription/get'     => 'the caller\'s own devices (RFC 8620 §7.2 has no accountId)',
        'PushSubscription/set'     => 'the caller\'s own devices',
        'Appearance/get'           => 'per user; refuses an accountId',
        'Appearance/set'           => 'per user; refuses an accountId',
        'NotificationSettings/get' => 'per user; refuses an accountId',
        'NotificationSettings/set' => 'per user; refuses an accountId',
        'Preferences/get'          => 'per user; refuses an accountId',
        'Preferences/set'          => 'per user; refuses an accountId',
        'UserSettings/get'         => 'per user; refuses an accountId',
        'UserSettings/set'         => 'per user; refuses an accountId',
        'MailRule/get'             => 'per user; refuses an accountId',
        'MailRule/set'             => 'per user; refuses an accountId',
        'MailRule/run'             => 'per user; refuses an accountId',
        'MailRule/preview'         => 'per user; refuses an accountId',
        'TrustedImageSender/get'   => 'per user; refuses an accountId',
        'TrustedImageSender/set'   => 'per user; refuses an accountId',
        'Integration/get'          => 'per user; refuses an accountId',
        'Integration/browse'       => 'the caller\'s own integration, by integrationId',
        'Keyring/get'              => 'the caller\'s own keyring',
        'ContactKey/get'           => 'the caller\'s own contact keys',
        'RecipientPolicy/set'      => 'the caller\'s own encryption choice for an address',
        'SharedMailbox/get'        => 'the caller\'s own settings for the mailboxes shared with them',
        'SharedMailbox/set'        => 'the caller\'s own settings for the mailboxes shared with them',
        'Template/get'             => 'the caller\'s own templates and their groups\'',
        'Template/set'             => 'the caller\'s own templates',
        'TemplateFolder/get'       => 'the caller\'s own template folders',
        'TemplateFolder/set'       => 'the caller\'s own template folders',
    ];

    /**
     * Writes a Read-only member may make in Alice's mailbox, with why.
     *
     * @var array<string, string>
     */
    private const array READER_MAY_WRITE = [
        // The account needs only Read; each operation then needs its own
        // right. testAReaderChangesNoneOfAlicesThings proves the operations.
        'Email/set'              => 'per operation (#1068)',
        'Thread/set'             => 'per operation',
        'Contact/set'            => 'per operation; a shared book is read-only to a reader',
        'AiJob/set'              => 'the job is the reader\'s own, about mail they may read',
        'ContactKey/smimeSigner' => 'keeps the signer\'s certificate for the mailbox; Read is enough by design',
        'Blob/copy'              => 'from an account it may read, into one it may draft in: Draft is checked on the target',
        // Open question (#1091): stores the decrypted copy a key holder's
        // browser made, which everybody then reads, searches and filters, and
        // which the server cannot check against the ciphertext. Read is
        // enough today, on the web too (POST /mail/message/{id}/plaintext).
        'InboxTab/set'           => 'the caller\'s own tabs; the account only names whose change log the state is',
        'UnifiedInbox/set'       => 'the caller\'s own inboxes and accounts; the account only names whose change log the state is',
        'LabelGroup/set'         => 'the caller\'s own colour and hiding for a row of their label list (#1347); the account only names where the call is made',
        'DecryptedMail/store'    => 'Read today, on the web as well; whether it should need Organize is open',
    ];

    /** Answers that only reading: they change nothing. */
    private const array READ_SUFFIXES = ['/get', '/query', '/changes', '/queryChanges', '/parse', '/lookup', '/pending', '/autocomplete'];

    private EntityManagerInterface $em;
    private Connection $connection;
    private JmapProcessor $processor;


    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->processor  = $container->get(JmapProcessor::class);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');
        $container->get(InstanceSwitches::class)->setTeamFeatures(true);
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testNoMethodLetsAnybodyAtAlicesAccount(): void
    {
        $this->seedAlice();
        $stranger = $this->person('stranger', ['ROLE_USER']);
        $admin    = $this->person('admin', ['ROLE_USER', 'ROLE_ADMIN']);
        $reader   = $this->person('reader', ['ROLE_USER']);
        $this->share($reader, MailRight::Read);
        $this->em->clear();
        $before   = $this->fingerprints();
        $alice    = (string) $this->things['account'];
        $failures = [];

        foreach ($this->methods() as $name) {
            if (isset(self::NO_ACCOUNT[$name])) {
                continue;
            }

            $write = false === $this->reads($name);

            foreach ([['stranger', $stranger], ['admin', $admin], ['reader', $reader]] as [$who, $person]) {
                if ('reader' === $who && (false === $write || isset(self::READER_MAY_WRITE[$name]))) {
                    continue;
                }

                [$answer, $arguments] = $this->call($person, $name, ['accountId' => $alice, ...$this->arguments($name)]);
                $refused              = 'error' === $answer && in_array($arguments['type'] ?? null, ['accountNotFound', 'forbidden', 'accountReadOnly'], true);

                if (false === $refused) {
                    $failures[] = sprintf('%-9s %-32s answered %s %s', $who, $name, $answer, substr((string) json_encode($arguments), 0, 140));
                }
            }
        }

        self::assertSame([], $failures, "These answered somebody naming Alice's account:\n" . implode("\n", $failures));
        self::assertSame([], array_keys(array_diff_assoc($before, $this->fingerprints())), 'Alice\'s rows changed');
    }

    public function testAlicesIdsGetNobodyAnywhereUnderTheirOwnAccount(): void
    {
        $this->seedAlice();
        $stranger = $this->person('stranger', ['ROLE_USER']);
        $own      = $this->ownAccount($stranger);
        $this->em->clear();
        $before   = $this->fingerprints();
        // Ids everybody has (a "singleton", the inbox tab names) are nobody's.
        $ids      = $this->alicesIds();
        $theirs   = $this->alicesIds($stranger, $own);

        foreach ($ids as $type => $list) {
            $ids[$type] = array_values(array_diff($list, $theirs[$type] ?? []));

            if ([] === $ids[$type]) {
                unset($ids[$type]);
            }
        }

        $failures = [];
        foreach (['Email', 'Thread', 'Mailbox', 'Identity', 'Calendar', 'CalendarEvent', 'TaskList', 'Task', 'AddressBook', 'Contact', 'Template', 'UnifiedInbox'] as $type) {
            self::assertArrayHasKey($type, $ids, sprintf('Alice lists no %s, so this proves nothing for it', $type));
        }

        foreach ($ids as $type => $list) {
            $scope                = isset(self::NO_ACCOUNT[$type . '/get']) ? [] : ['accountId' => $own];
            [$answer, $arguments] = $this->call($stranger, $type . '/get', [...$scope, 'ids' => $list]);
            $leaked               = 'error' === $answer ? [] : array_column($arguments['list'] ?? [], 'id');

            if ([] !== $leaked) {
                $failures[] = sprintf('%s/get gave the stranger %s', $type, implode(', ', $leaked));
            }

            if (null === self::getContainer()->get(MethodRegistry::class)->get($type . '/set')) {
                continue;
            }

            [$answer, $arguments] = $this->call($stranger, $type . '/set', [...$scope, 'destroy' => $list]);
            $gone                 = 'error' === $answer ? [] : (array) ($arguments['destroyed'] ?? []);

            if ([] !== $gone) {
                $failures[] = sprintf('%s/set destroyed %s for the stranger', $type, implode(', ', $gone));
            }
        }

        self::assertSame([], $failures, implode("\n", $failures));
        self::assertSame([], array_keys(array_diff_assoc($before, $this->fingerprints())), 'Alice\'s rows changed');
    }

    public function testAReaderChangesNoneOfAlicesThings(): void
    {
        $this->seedAlice();
        $reader = $this->person('reader', ['ROLE_USER']);
        $this->share($reader, MailRight::Read);
        $this->em->clear();

        $ids      = $this->alicesIds();
        $before   = $this->fingerprints();
        $alice    = (string) $this->things['account'];
        $failures = [];

        self::assertArrayHasKey('Email', $ids, 'Alice lists no mail, so this proves nothing');

        foreach ($ids as $type => $list) {
            if (isset(self::NO_ACCOUNT[$type . '/get']) || null === self::getContainer()->get(MethodRegistry::class)->get($type . '/set')) {
                continue;
            }

            [$answer, $arguments] = $this->call($reader, $type . '/set', ['accountId' => $alice, 'destroy' => $list]);

            if ('error' !== $answer && [] !== (array) ($arguments['destroyed'] ?? [])) {
                $failures[] = sprintf('%s/set destroyed %s for a reader', $type, implode(', ', $arguments['destroyed']));
            }
        }

        $patches = [
            'Email'   => ['keywords/$flagged' => true],
            'Thread'  => ['keywords/$flagged' => true],
            'Mailbox' => ['name' => 'Renamed by a reader'],
        ];

        foreach ($patches as $type => $patch) {
            $update               = array_fill_keys($ids[$type] ?? [], $patch);
            [$answer, $arguments] = $this->call($reader, $type . '/set', ['accountId' => $alice, 'update' => $update]);

            if ('error' !== $answer && [] !== (array) ($arguments['updated'] ?? [])) {
                $failures[] = sprintf('%s/set updated %s for a reader', $type, implode(', ', array_keys((array) $arguments['updated'])));
            }
        }

        self::assertSame([], $failures, implode("\n", $failures));
        self::assertSame([], array_keys(array_diff_assoc($before, $this->fingerprints())), 'Alice\'s rows changed');
    }

    /**
     * What Alice herself lists with every /get, by type.
     *
     * @return array<string, list<string>>
     */
    private function alicesIds(?User $whose = null, ?string $account = null): array
    {
        $alice = $whose ?? $this->em->find(User::class, $this->things['alice']);
        $account ??= (string) $this->things['account'];
        $ids   = [];

        foreach ($this->methods() as $name) {
            if (false === str_ends_with($name, '/get')) {
                continue;
            }

            $type                 = substr($name, 0, -4);
            [$answer, $arguments] = $this->call($alice, $name, ['accountId' => $account, 'ids' => null]);
            $list                 = 'error' === $answer ? [] : array_values(array_filter(array_column($arguments['list'] ?? [], 'id'), is_string(...)));

            // Per user: asked without an account.
            if ('error' === $answer && 'invalidArguments' === ($arguments['type'] ?? null)) {
                [$answer, $arguments] = $this->call($alice, $name, ['ids' => null]);
                $list                 = 'error' === $answer ? [] : array_values(array_filter(array_column($arguments['list'] ?? [], 'id'), is_string(...)));
            }

            // Some only list what they are asked for: the query names them.
            if ([] === $list && null !== self::getContainer()->get(MethodRegistry::class)->get($type . '/query')) {
                [$answer, $arguments] = $this->call($alice, $type . '/query', ['accountId' => $account]);
                $list                 = 'error' === $answer ? [] : array_values(array_filter($arguments['ids'] ?? [], is_string(...)));
            }

            if ([] !== $list) {
                $ids[$type] = $list;
            }
        }

        // Threads are only got by id: the mail names them.
        if (isset($ids['Email'])) {
            [$answer, $arguments] = $this->call($alice, 'Email/get', ['accountId' => $account, 'ids' => $ids['Email'], 'properties' => ['threadId']]);
            $threads              = 'error' === $answer ? [] : array_values(array_unique(array_filter(array_column($arguments['list'] ?? [], 'threadId'), is_string(...))));

            if ([] !== $threads) {
                $ids['Thread'] = $threads;
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private function methods(): array
    {
        $names = self::getContainer()->get(MethodRegistry::class)->names();
        sort($names);

        return $names;
    }

    private function reads(string $name): bool
    {
        foreach (self::READ_SUFFIXES as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enough for each kind of method to reach its account check.
     *
     * @return array<string, mixed>
     */
    private function arguments(string $name): array
    {
        return match (true) {
            'Blob/copy' === $name                 => ['fromAccountId' => (string) $this->things['account'], 'blobIds' => ['sweep']],
            'Contact/autocomplete' === $name      => ['query' => 'al'],
            'ContactKey/lookup' === $name         => ['emails' => ['bob@example.test']],
            'Thread/set' === $name                => ['update' => ['sweep' => []]],
            'DecryptedMail/store' === $name       => ['emails' => []],
            str_ends_with($name, '/get')          => ['ids' => null],
            str_ends_with($name, '/changes')      => ['sinceState' => '0'],
            str_ends_with($name, '/queryChanges') => ['sinceQueryState' => '0'],
            str_ends_with($name, '/set')          => ['destroy' => ['sweep']],
            default                               => [],
        };
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array{0: string, 1: array<string, mixed>} the first answer's name and arguments
     */
    private function call(User $user, string $name, array $arguments): array
    {
        $user = $this->em->find(User::class, $user->id);
        $response = $this->processor->process(new JmapRequest(Capability::SUPPORTED, [
            \App\Jmap\Protocol\Invocation::fromArray([$name, $arguments, 'c0']),
        ]), $user);

        $first = $response->methodResponses[0] ?? ['none', []];

        return [(string) $first[0], (array) $first[1]];
    }

    private function ownAccount(User $user): string
    {
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'Own';
        $account->email          = uniqid('own-', true) . '@example.test';
        $account->username       = $account->email;
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $this->em->persist($account);
        $this->em->flush();

        return (string) $account->id;
    }
}

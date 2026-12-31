<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Entity\Mail\InboxCategory;
use App\Entity\Rule\MailRule;
use App\Entity\User\User;
use App\Infrastructure\Doctrine\Type\EncryptedStringType;
use App\Infrastructure\Encryption\Encryptor;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Repository\Rule\MailRule\MailRuleRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Backup\ConfigBackupExporter;
use App\Service\Backup\ConfigBackupImporter;
use App\Tests\Support\EmptiesDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A reader's own inbox tabs survive a restore, and so do the filters that file
 * into them.
 *
 * The category table is a per-user table the backup did not know about, which is
 * the class of omission ConfigBackupCompletenessTest exists to catch: nothing
 * fails when a table is simply never written, and a person restoring an install
 * gets their tabs silently gone. Worse here than for most tables, because a
 * filter's action names a category by ID — restored without the categories, or
 * with the old ids written through, a filter would file into nothing or into a
 * stranger's tab.
 *
 * So the ids are asserted against the ones the restore actually minted, and a
 * reference the document cannot satisfy is dropped rather than carried.
 */
final class ConfigBackupInboxCategoriesTest extends KernelTestCase
{
    use EmptiesDatabase;

    private const string EMAIL = 'tabs@backup-categories.test';

    private const string OTHER_KEY = 'YW5vdGhlciBpbnN0YWxsYXRpb25zIGtleSwgMzIgYnk=';

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private ConfigBackupExporter $exporter;
    private ConfigBackupImporter $importer;
    private Encryptor $originalEncryptor;

    protected function setUp(): void
    {
        self::bootKernel();

        $container               = static::getContainer();
        $this->entityManager     = $container->get(EntityManagerInterface::class);
        $this->exporter          = $container->get(ConfigBackupExporter::class);
        $this->importer          = $container->get(ConfigBackupImporter::class);
        $this->originalEncryptor = $container->get(Encryptor::class);
        $this->connection        = $this->entityManager->getConnection();

        $this->connection->beginTransaction();

        $this->emptyTheInstall();
    }

    protected function tearDown(): void
    {
        EncryptedStringType::setEncryptor($this->originalEncryptor);

        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testTheCategoriesAndTheFiltersThatFileIntoThemComeBackTogether(): void
    {
        $sourceIds = $this->seedReader();

        $document = $this->exporter->document();

        $this->becomeADifferentInstallation();
        $this->importer->apply($document);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        $categories = static::getContainer()->get(InboxCategoryRepository::class)->findForUserOrdered($user);

        // Order is the order of the strip, and it must survive. The reader's own
        // two, which is what this list is about: the six built-in rows come
        // with every reader and are the strip's, not this section's.
        $own = array_values(array_filter(
            $categories,
            static fn (InboxCategory $c): bool => null === $c->providerKey,
        ));
        self::assertSame(['Shipping', 'Receipts'], array_map(static fn (InboxCategory $c): string => (string) $c->name, $own));

        $shippingId = $own[0]->id;
        self::assertNotContains($shippingId, $sourceIds, 'the fixture is void unless the restored ids differ from the source ones');

        $rules = static::getContainer()->get(MailRuleRepository::class)->findForUserOrdered($user);
        self::assertCount(1, $rules);

        self::assertSame(
            [['type' => 'fileInCategory', 'categoryId' => $shippingId], ['type' => 'markRead']],
            $rules[0]->actions,
            'the filter files into the category as it was restored, not the id it had on the old install',
        );
    }

    /**
     * The order of the strip and the switched-off tabs come back too, with the
     * order's own tabs named by the ids the restore gave them. A key the file
     * carries no category for is dropped.
     */
    public function testTheTabOrderAndTheSwitchedOffTabsComeBackWithTheirNewIds(): void
    {
        $this->seedReader();

        $document = $this->exporter->document();

        $this->becomeADifferentInstallation();
        $this->importer->apply($document);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        [$shipping, $receipts] = array_values(array_filter(
            static::getContainer()->get(InboxCategoryRepository::class)->findForUserOrdered($user),
            static fn (InboxCategory $c): bool => null === $c->providerKey,
        ));

        self::assertSame([$receipts->tabKey(), 'promotions', $shipping->tabKey()], $user->categorySorting->tabOrder);
        self::assertSame(['forums'], $user->categorySorting->disabled);
    }

    /**
     * A reference to a category the file does not carry is dropped, not carried
     * as a number that now names somebody else's row or nothing at all. The
     * action beside it survives, so "everything is dropped" cannot pass.
     */
    public function testAnActionNamingACategoryTheFileLacksIsDropped(): void
    {
        $this->seedReader();

        $document = $this->exporter->document();
        $document['users'][self::EMAIL]['rules'][0]['actions'][0]['categoryId'] = 987654;

        $this->becomeADifferentInstallation();
        $this->importer->apply($document);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $user  = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        $rules = static::getContainer()->get(MailRuleRepository::class)->findForUserOrdered($user);

        self::assertSame([['type' => 'markRead']], $rules[0]->actions);
    }

    /**
     * Every backup written before this existed has no such key, and every one of
     * them has to keep restoring: no error, and the reader gets the tabs every
     * reader starts with. Empty is no longer the right answer — a person with no
     * Primary row has no tab to open on and nothing for the assistant to file
     * into (SeedDefaultTabsOnUserCreated seeds everybody).
     */
    public function testABackupWithoutCategoriesStillRestoresTheUser(): void
    {
        $this->seedReader();

        $document = $this->exporter->document();
        unset($document['users'][self::EMAIL]['inboxCategories']);
        // The filter that named one has nothing to name now.
        $document['users'][self::EMAIL]['rules'][0]['actions'] = [['type' => 'markRead']];

        $this->becomeADifferentInstallation();
        $this->importer->apply($document);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame(
            array_column(\App\Domain\Enum\Mail\DefaultTab::cases(), 'value'),
            array_map(
                static fn (InboxCategory $c): string => (string) $c->tabKey(),
                static::getContainer()->get(InboxCategoryRepository::class)->findForUserOrdered($user),
            ),
        );
    }

    /**
     * A hand-edited file is not trusted. A name longer than the column would
     * abort the whole person's restore on a varchar error, and a category with no
     * name is no tab; the one beside them restores, so "skips everything" cannot
     * pass.
     */
    public function testAnOverlongNameIsCutAndANamelessCategoryIsSkipped(): void
    {
        $this->seedReader();

        $document = $this->exporter->document();
        $document['users'][self::EMAIL]['inboxCategories'] = [
            ['id' => 1, 'name' => str_repeat('x', 60)],
            ['id' => 2, 'name' => '   '],
            ['id' => 3, 'name' => 'Receipts'],
        ];

        $this->becomeADifferentInstallation();
        $this->importer->apply($document);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $user  = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        $names = array_map(
            static fn (InboxCategory $c): string => $c->name,
            array_filter(
                static::getContainer()->get(InboxCategoryRepository::class)->findForUserOrdered($user),
                static fn (InboxCategory $c): bool => null === $c->providerKey,
            ),
        );

        self::assertSame([str_repeat('x', 40), 'Receipts'], array_values($names));
    }

    /**
     * A backup written BEFORE tabs were rows carries none of them, and the
     * restored reader must still end up with Primary.
     *
     * Without it the settings page builds a rename URL with no id and there is
     * nowhere for mail that matches no tab to land. The seeding listener stands
     * down for a restore that brings its own rows, so it has to ask for PRIMARY
     * rather than for any row at all.
     */
    public function testABackupWithNoBuiltInRowsStillGivesTheRestoredReaderPrimary(): void
    {
        $this->seedReader();

        $document = $this->exporter->document();

        // As a file from before the feature looked: the reader's own tabs
        // only, no provider key anywhere.
        $document['users'][self::EMAIL]['inboxCategories'] = [
            ['id' => 1, 'name' => 'Shipping'],
        ];
        $document['users'][self::EMAIL]['rules'][0]['actions'] = [['type' => 'markRead']];

        $this->becomeADifferentInstallation();
        $this->importer->apply($document);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);
        self::assertInstanceOf(User::class, $user);

        $keys = array_map(
            static fn (InboxCategory $c): string => $c->tabKey(),
            static::getContainer()->get(InboxCategoryRepository::class)->findForUserOrdered($user),
        );

        self::assertContains('primary', $keys, 'the restored reader has no Primary row');
        self::assertSame(
            1,
            count(array_filter($keys, static fn (string $key): bool => str_starts_with($key, 'c'))),
            'the reader\'s own tab went missing',
        );
    }

    // ── fixtures ─────────────────────────────────────────────────────────────

    /**
     * One reader with two categories and a filter filing into the first, flushed
     * before the filter so its JSON carries the ids the sequence gave the rows.
     *
     * @return list<int> the ids the categories have on this (the source) install
     */
    private function seedReader(): array
    {
        $user            = new User();
        $user->email     = self::EMAIL;
        $user->nameFirst = 'Tabs';
        $user->nameLast  = 'Backup';
        $user->password  = '$2y$13$0123456789012345678901uJ7yCgMbNoMYVUFsyDhV0EjJb9dRSkq';
        $user->roles     = ['ROLE_USER'];
        $this->entityManager->persist($user);

        $shipping       = new InboxCategory();
        $shipping->usr  = $user;
        $shipping->name = 'Shipping';
        $this->entityManager->persist($shipping);

        $receipts       = new InboxCategory();
        $receipts->usr  = $user;
        $receipts->name = 'Receipts';
        $this->entityManager->persist($receipts);

        $this->entityManager->flush();

        // Receipts before Promotions before Shipping, and a key for a category
        // that is gone; Forums switched off.
        $user->categorySorting->arrange([$receipts->tabKey(), 'promotions', $shipping->tabKey(), 'c999999']);
        $user->categorySorting->switchOff([\App\Domain\Enum\Mail\MessageCategory::Forums]);

        $rule          = new MailRule();
        $rule->usr     = $user;
        $rule->name    = 'Carriers';
        $rule->actions = [
            ['type' => 'fileInCategory', 'categoryId' => $shipping->id],
            ['type' => 'markRead'],
        ];
        $this->entityManager->persist($rule);

        $this->entityManager->flush();
        $this->entityManager->clear();

        return [(int) $shipping->id, (int) $receipts->id];
    }

    private function emptyTheInstall(): void
    {
        $this->truncateEveryTable($this->connection);
        $this->entityManager->clear();
    }

    private function becomeADifferentInstallation(): void
    {
        EncryptedStringType::setEncryptor(new Encryptor(self::OTHER_KEY));

        $this->emptyTheInstall();
    }
}

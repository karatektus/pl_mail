<?php

declare(strict_types=1);

namespace App\Tests\Service\Admin;

use App\Domain\DTO\Admin\AdminSwitch;
use App\Service\Admin\AdminNavigation;
use App\Service\System\InstanceSwitches;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * The Administration table holds together, and its two switches decide what
 * may be opened and what is listed (#595).
 *
 * The distinction pinned here is the one the tree, ⌘K and the dashboard all
 * lean on: Developer tools hides a section and leaves it reachable; Team
 * features, off, makes a section unreachable. A test that only asked "is it in
 * the tree?" would pass with either answer.
 */
final class AdminNavigationTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM instance_features');
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testNoTwoSectionsShareASlugAndTheDefaultIsAnAdminSection(): void
    {
        $slugs = [];

        foreach ($this->navigation()->groups() as $group) {
            foreach ($group->sections as $section) {
                $slugs[] = $section->slug;
            }
        }

        self::assertSame(array_unique($slugs), $slugs);
        self::assertSame(['admin', 'team', 'developer'], array_map(static fn ($group) => $group->key, $this->navigation()->groups()));

        $default = $this->navigation()->section(AdminNavigation::DEFAULT_SECTION) ?? self::fail('no default section');
        self::assertSame('admin', $default->groupKey, 'the page /admin opens on must not hide behind a switch');
    }

    /**
     * English only: CatalogueParityTest holds every other catalogue to the
     * English one, key for key.
     */
    public function testEveryLabelKeywordListAndSwitchTextIsInTheCatalogue(): void
    {
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);

        $catalogue = $translator->getCatalogue('en');
        $keys      = [];

        foreach ($this->navigation()->groups() as $group) {
            $keys[] = $group->labelKey;

            foreach ($group->sections as $section) {
                $keys[] = $section->labelKey;

                if (null !== $section->keywordsKey) {
                    $keys[] = $section->keywordsKey;
                }
            }
        }

        foreach (AdminSwitch::cases() as $switch) {
            array_push($keys, $switch->labelKey(), $switch->keywordsKey(), $switch->offHintKey());
        }

        self::assertSame([], array_values(array_filter($keys, static fn (string $key): bool => false === $catalogue->has($key))));
    }

    public function testANewInstallListsNeitherTheDeveloperToolsNorTeamFeatures(): void
    {
        $switches = self::getContainer()->get(InstanceSwitches::class);

        self::assertFalse($switches->teamFeatures());
        self::assertFalse($switches->developerTools());
    }

    public function testHiddenDeveloperToolsAreStillReachableByAddress(): void
    {
        $navigation  = $this->navigation();
        $performance = $navigation->section('performance') ?? self::fail('no performance section');

        self::assertFalse($navigation->listed($performance));
        self::assertTrue($navigation->reachable($performance));
        self::assertSame('performance', $navigation->opened('performance')->slug);

        self::getContainer()->get(InstanceSwitches::class)->setDeveloperTools(true);

        self::assertTrue($navigation->listed($performance));
    }

    public function testAnUnknownSectionAndTheDemoOnANormalInstallOpenTheDefault(): void
    {
        $navigation = $this->navigation();

        self::assertSame(AdminNavigation::DEFAULT_SECTION, $navigation->opened('nowhere')->slug);
        self::assertSame(AdminNavigation::DEFAULT_SECTION, $navigation->opened('demo')->slug);
    }

    public function testTheSwitchesAreReadAgainAfterTheyChange(): void
    {
        $switches = self::getContainer()->get(InstanceSwitches::class);

        $switches->setTeamFeatures(true);
        self::assertTrue($switches->teamFeatures());

        // Behind the ORM's back, the way another process would change it.
        $this->connection->executeStatement('UPDATE instance_features SET team_features = false');
        self::assertFalse($switches->teamFeatures(), 'a worker must not go on answering with the value it read first');

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM instance_features'));
    }

    private function navigation(): AdminNavigation
    {
        return self::getContainer()->get(AdminNavigation::class);
    }
}

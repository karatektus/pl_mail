<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Entity\Template\MailTemplate;
use App\Entity\User\Group;
use App\Repository\Template\MailTemplate\MailTemplateRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupImporter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Organisation templates in the config backup (#1059): keyed by audience and
 * name, since ids mean nothing on another install; restored after the
 * groups, and left out for a group this install does not have.
 */
final class ConfigBackupOrganisationTemplatesTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('DELETE FROM user_group');
        $this->em->getConnection()->executeStatement('DELETE FROM mail_template WHERE usr_id IS NULL');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testTheExportKeysEachByAudienceAndName(): void
    {
        $support = new Group('Support');
        $this->em->persist($support);
        $this->template('Opening hours', null, true, 'Hours', '<p>9 to 5</p>');
        $this->template('Apology', $support, false, null, '<p>Sorry.</p>');
        $this->template('Apology', $support, false, null, '<p>Sorry again.</p>');
        $this->em->flush();

        $exported = self::getContainer()->get(ConfigBackupDatabase::class)->export();

        self::assertSame([
            'everyone|Opening hours' => ['name' => 'Opening hours', 'subject' => 'Hours', 'body' => '<p>9 to 5</p>'],
            'group:Support|Apology'    => ['name' => 'Apology', 'subject' => '', 'body' => '<p>Sorry.</p>'],
            'group:Support|Apology #2' => ['name' => 'Apology', 'subject' => '', 'body' => '<p>Sorry again.</p>'],
        ], $exported[ConfigBackupDatabase::ORGANISATION_TEMPLATES]);
    }

    public function testARestoreBringsThemBackForGroupsThisInstallHas(): void
    {
        $this->template('Opening hours', null, true, null, '<p>old</p>');
        $this->em->flush();

        self::getContainer()->get(ConfigBackupImporter::class)->apply([
            'database' => [
                ConfigBackupDatabase::GROUPS => [
                    'Support' => ['ssoValue' => null, 'members' => []],
                ],
                ConfigBackupDatabase::ORGANISATION_TEMPLATES => [
                    'everyone|Opening hours' => ['name' => 'Opening hours', 'subject' => 'Hours', 'body' => '<p>9 to 6</p>'],
                    'group:Support|Apology'  => ['name' => 'Apology', 'subject' => '', 'body' => '<p>Sorry.</p><script>x</script>'],
                    'group:Sales|Quote'      => ['name' => 'Quote', 'subject' => '', 'body' => '<p>Quote</p>'],
                    'nobody|Odd'             => ['name' => 'Odd', 'subject' => '', 'body' => ''],
                ],
            ],
        ]);
        $this->em->clear();

        $restored = [];

        foreach (self::getContainer()->get(MailTemplateRepository::class)->findOrganisation() as $template) {
            $restored[(null === $template->group ? 'everyone' : $template->group->name) . '|' . $template->name] = [$template->subject, $template->body];
        }

        ksort($restored);

        self::assertSame([
            'Support|Apology'        => [null, '<p>Sorry.</p>'],
            'everyone|Opening hours' => ['Hours', '<p>9 to 6</p>'],
        ], $restored, 'overwritten by name, sanitised, and the unknown group and audience skipped');
    }

    private function template(string $name, ?Group $group, bool $everyone, ?string $subject, string $body): void
    {
        $template           = new MailTemplate();
        $template->group    = $group;
        $template->everyone = $everyone;
        $template->name     = $name;
        $template->subject  = $subject;
        $template->body     = $body;
        $this->em->persist($template);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Backup;

use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\User\User;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use App\Service\Backup\ConfigBackupDatabase;
use App\Service\Backup\ConfigBackupImporter;
use App\Service\Backup\ConfigBackupUserRestorer;
use App\Service\Backup\ConfigBackupUsers;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Organisation sign-ins travel with a config backup (#1083), secrets and all,
 * and an account tied to one comes back tied to it, by its name.
 */
final class ConfigBackupOrganisationSignInsTest extends KernelTestCase
{
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();
        $this->em->getConnection()->executeStatement('UPDATE account SET organisation_sign_in_id = NULL');
        $this->em->getConnection()->executeStatement('DELETE FROM organisation_sign_in');
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        parent::tearDown();
    }

    public function testTheSignInsAndTheAccountsOnThemRoundTrip(): void
    {
        $signIn              = new OrganisationSignIn(MailProvider::Microsoft, 'Contoso');
        $signIn->tenant      = 'contoso.onmicrosoft.com';
        $signIn->clientId    = 'app-id';
        $signIn->secret      = 's3cret';
        $signIn->collections = true;
        $this->em->persist($signIn);

        $user = $this->user();
        $account                     = new Account();
        $account->usr                = $user;
        $account->email              = 'support-' . uniqid('', true) . '@contoso.com';
        $account->username           = (string) $account->email;
        $account->authType           = 'oauth2';
        $account->oauthProvider      = 'microsoft';
        $account->imapHost           = '';
        $account->organisationSignIn = $signIn;
        $this->em->persist($account);
        $this->em->flush();

        $database = self::getContainer()->get(ConfigBackupDatabase::class)->export();
        self::assertSame(['Contoso' => [
            'provider'    => 'microsoft',
            'tenant'      => 'contoso.onmicrosoft.com',
            'clientId'    => 'app-id',
            'secret'      => 's3cret',
            'collections' => true,
        ]], $database[ConfigBackupDatabase::ORGANISATION_SIGN_INS]);

        $document = self::getContainer()->get(ConfigBackupUsers::class)->exportUser($user);
        $rows     = array_values(array_filter($document['accounts'], static fn (array $row): bool => $row['email'] === $account->email));
        self::assertSame('Contoso', $rows[0]['organisationSignIn']);

        // Onto an install that has neither.
        $email = (string) $user->email;
        $this->em->getConnection()->executeStatement('DELETE FROM account WHERE id = ?', [$account->id]);
        $this->em->getConnection()->executeStatement('DELETE FROM organisation_sign_in');
        $this->em->clear();

        self::getContainer()->get(ConfigBackupImporter::class)->apply(['database' => [
            ConfigBackupDatabase::ORGANISATION_SIGN_INS => $database[ConfigBackupDatabase::ORGANISATION_SIGN_INS] + [
                'Unknown' => ['provider' => 'yahoo', 'secret' => 'x'],
            ],
        ]]);

        $restored = self::getContainer()->get(OrganisationSignInRepository::class)->findAllOrdered();
        self::assertSame(['Contoso'], array_map(static fn (OrganisationSignIn $s): string => $s->name, $restored), 'an unknown provider is skipped');
        self::assertSame(['s3cret', true], [$restored[0]->secret, $restored[0]->collections]);

        $this->em->getConnection()->executeStatement('DELETE FROM "user" WHERE id = ?', [$user->id]);
        $this->em->clear();

        $back = self::getContainer()->get(ConfigBackupUserRestorer::class)->restore($email, $document);
        $this->em->flush();

        $accounts = $this->em->getRepository(Account::class)->findBy(['usr' => $back]);
        self::assertSame('Contoso', $accounts[0]->organisationSignIn?->name);
    }

    private function user(): User
    {
        $user            = new User();
        $user->email     = 'owner-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Owner';
        $user->nameLast  = 'Backup';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';
        $this->em->persist($user);

        return $user;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Support\User;

use App\Domain\Enum\Account\EmailAliasSource;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Entity\System\SystemMailSettings;
use App\Entity\User\User;
use App\Repository\System\SystemMailSettings\SystemMailSettingsRepository;
use App\Service\Mail\MailSenderRegistry;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * People, mailboxes and a system mail sender for the #97 tests. The using test
 * sets $client, $em and $outbox in setUp().
 */
trait SystemMailFixtures
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private SystemMailOutbox $outbox;

    private function useRecordingSender(): void
    {
        $this->outbox = new SystemMailOutbox();

        static::getContainer()->set(MailSenderRegistry::class, new MailSenderRegistry([$this->outbox]));
    }

    private function person(string $tag, bool $admin = false, ?string $locale = null): User
    {
        $user            = new User();
        $user->email     = $tag . '-' . uniqid('', true) . '@example.test';
        $user->nameFirst = ucfirst($tag);
        $user->nameLast  = 'Tester';
        $user->roles     = true === $admin ? ['ROLE_USER', 'ROLE_ADMIN'] : ['ROLE_USER'];
        $user->password  = 'x';
        $user->locale    = $locale;

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function mailbox(User $owner, bool $managed = false, ?string $alias = null): Account
    {
        $account                 = new Account();
        $account->usr            = $owner;
        $account->name           = 'Office';
        $account->email          = uniqid('office-', true) . '@example.test';
        $account->username       = uniqid('office-', true);
        $account->imapHost       = 'imap.example.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;
        $account->managed        = $managed;

        $this->em->persist($account);

        if (null !== $alias) {
            $row = new EmailAlias($account, $alias, EmailAliasSource::Manual);
            $account->aliases->add($row);
            $this->em->persist($row);
        }

        $this->em->flush();

        return $account;
    }

    private function useSender(Account $account, string $address): void
    {
        $settings          = static::getContainer()->get(SystemMailSettingsRepository::class)->currentOrNew();
        $settings->account = $account;
        $settings->address = $address;

        $this->em->persist($settings);
        $this->em->flush();
    }

    private function settings(): ?SystemMailSettings
    {
        return static::getContainer()->get(SystemMailSettingsRepository::class)->current();
    }
}

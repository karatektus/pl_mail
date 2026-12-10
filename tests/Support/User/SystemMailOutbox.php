<?php

declare(strict_types=1);

namespace App\Tests\Support\User;

use App\Domain\Interface\MailSenderInterface;
use App\Entity\Mail\Account;
use Symfony\Component\Mime\Email;

/**
 * Stands in for every account's transport in the #97 tests: keeps what it is
 * given, and says it filed the Sent copy so nothing reaches for IMAP.
 */
final class SystemMailOutbox implements MailSenderInterface
{
    /** @var list<array{email: Email, account: Account}> */
    public array $sent = [];

    public function supports(Account $account): bool
    {
        return true;
    }

    public function send(Email $email, Account $account): bool
    {
        $this->sent[] = ['email' => $email, 'account' => $account];

        return true;
    }

    public function filesSentCopy(): bool
    {
        return true;
    }
}

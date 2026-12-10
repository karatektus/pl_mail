<?php

declare(strict_types=1);

namespace App\Service\System\SystemMail;

use App\Domain\Enum\Account\EmailAliasStatus;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\System\SystemMailSettings\SystemMailSettingsRepository;
use App\Service\Imap\MessageSendService;
use App\Service\Mail\MailSenderRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Sends plMail's own mail — invitations, password resets, the test — from the
 * mailbox and address chosen under Admin → System mail (#97).
 *
 * The way FeedbackMailer sends: through the mailbox's own transport, by
 * MailSenderRegistry, and with a copy filed in its Sent folder where the
 * provider does not file one itself. There is no second transport; MAILER_DSN
 * stays unused.
 *
 * A sender is usable only while it still holds: the mailbox exists, may send,
 * and still has the address. Anything else is no sender, and the links are
 * only copied.
 */
final readonly class SystemMailer
{
    public function __construct(
        private SystemMailSettingsRepository $settings,
        private AccountRepository            $accounts,
        private MailSenderRegistry           $senders,
        private MessageSendService           $sendService,
        private LoggerInterface              $logger,
    ) {
    }

    /** The mailbox and address that send, or null when there is none to use. */
    public function sender(): ?SystemMailSender
    {
        $settings = $this->settings->current();
        $account  = $settings?->account;
        $address  = $settings?->address;

        if (null === $account || null === $address || false === $account->sendEnabled) {
            return null;
        }

        if (false === in_array(strtolower($address), self::addressesOf($account), true)) {
            return null;
        }

        return new SystemMailSender($account, $address);
    }

    public function isConfigured(): bool
    {
        return null !== $this->sender();
    }

    /**
     * What the administrator may pick from: each mailbox with its addresses.
     *
     * @return list<array{account: Account, addresses: list<string>}>
     */
    public function candidates(User $admin): array
    {
        $candidates = [];

        foreach ($this->accounts->findSystemMailCandidates($admin) as $account) {
            $addresses = self::addressesOf($account);

            if ([] !== $addresses) {
                $candidates[] = ['account' => $account, 'addresses' => $addresses];
            }
        }

        return $candidates;
    }

    /**
     * Sends from the chosen sender. The caller sets To, Subject and the body;
     * From is this one's to set.
     *
     * @return bool whether it left; false also when there is no sender
     */
    public function send(Email $email): bool
    {
        $sender = $this->sender();

        if (null === $sender) {
            return false;
        }

        $account = $sender->account;

        try {
            $email->from(new Address($sender->address, $account->senderNameFor($sender->address) ?? ''));

            $transport = $this->senders->resolve($account);

            if (false === $transport->send($email, $account)) {
                return false;
            }
        } catch (Throwable $failure) {
            $this->logger->error('SystemMailer: could not send', [
                'account'   => $account->id,
                'exception' => $failure,
            ]);

            return false;
        }

        // As FeedbackMailer: the mail has left, and a missing copy is worth a
        // warning, not a "not sent" that invites a second one.
        if (false === $transport->filesSentCopy()) {
            try {
                $this->sendService->appendToSentFolder($email, $account);
            } catch (Throwable $failure) {
                $this->logger->warning('SystemMailer: sent, filing the Sent copy failed', [
                    'account'   => $account->id,
                    'exception' => $failure,
                ]);
            }
        }

        return true;
    }

    /**
     * A mailbox's addresses, lower case: its own, then its aliases that are
     * in use. Only real addresses: an IMAP username often is not one.
     *
     * @return list<string>
     */
    public static function addressesOf(Account $account): array
    {
        $addresses = [];

        foreach ([$account->displayAddress, $account->email] as $candidate) {
            $addresses[] = $candidate;
        }

        foreach ($account->aliases as $alias) {
            if (EmailAliasStatus::Inactive !== $alias->status) {
                $addresses[] = $alias->address;
            }
        }

        $valid = array_filter(
            array_map(static fn (?string $address): string => strtolower(trim((string) $address)), $addresses),
            static fn (string $address): bool => false !== filter_var($address, FILTER_VALIDATE_EMAIL),
        );

        return array_values(array_unique($valid));
    }
}

<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\Mail\SendFailure;
use App\Domain\Exception\OutlookSmtpGrantMissing;
use App\Domain\Exception\SendFailureException;
use App\Domain\Exception\SendRefusedException;
use App\Entity\Mail\Account;
use App\Service\OAuth\OutlookSmtpToken;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;

/**
 * Outlook's SMTP submission, signed in with an OAuth token, for a Microsoft
 * account whose owner switched "Send over SMTP" on (#1067).
 *
 * Graph's sendMail is the default and stays so. This exists because Graph
 * stopped delivering for personal outlook.com accounts (#1045): every send was
 * accepted, filed in Sent Items and never arrived, with no bounce, from plMail
 * and from Graph Explorer alike, while webmail and SMTP (Thunderbird) went
 * through. See Account::SETTING_OUTLOOK_SMTP_SEND for why it is a choice.
 *
 * Port 587 with STARTTLS, Microsoft's documented setting for
 * smtp-mail.outlook.com, and XOAUTH2 as the only mechanism — the same reason as
 * GmailSmtpDelivery: Symfony's default order tries PLAIN and LOGIN first and
 * would offer the token as a password.
 *
 * Outlook files an SMTP submission in Sent Items itself (checked with
 * Thunderbird against the same account), so GraphApiSender::filesSentCopy()
 * stays true and its Sent lookup still finds the message.
 */
class OutlookSmtpDelivery
{
    public const string HOST = 'smtp-mail.outlook.com';
    public const int    PORT = 587;

    public function __construct(
        private readonly OutlookSmtpToken $tokens,
        private readonly SmtpMailSender   $smtp,
    ) {}

    /**
     * @throws SendFailureException classified as any SMTP send is — see
     *                              SmtpMailSender::classify()
     */
    public function deliver(Email $email, Account $account): void
    {
        // Before the try, as in GmailSmtpDelivery: a token that cannot be had
        // is not an SMTP answer and must not be read as one.
        try {
            $transport = $this->transport($account);
        } catch (OutlookSmtpGrantMissing $e) {
            throw new SendRefusedException($e->getMessage(), SendFailure::Refused, $e);
        }

        try {
            $transport->send($email);
        } catch (TransportExceptionInterface $e) {
            throw $this->smtp->classify($account, $e);
        }
    }

    /**
     * The transport a send uses. Public so its settings can be checked without
     * a server to connect to.
     */
    public function transport(Account $account): EsmtpTransport
    {
        // false: not TLS from the first byte. Symfony upgrades with STARTTLS
        // when the server offers it, which smtp-mail.outlook.com does on 587.
        $transport = new EsmtpTransport(self::HOST, self::PORT, false);

        // The address the account signed in as; OAuthAccountLinker writes it
        // to username, and XOAUTH2 names the user it signs in.
        $transport->setUsername((string) $account->username);
        $transport->setPassword($this->tokens->accessToken($account));
        $transport->setAuthenticators([new XOAuth2Authenticator()]);

        return $transport;
    }
}

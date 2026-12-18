<?php

declare(strict_types=1);

namespace App\Service\Mail\SendSize;

use App\Entity\Mail\Account;
use App\Infrastructure\JmapClient\JmapClient;
use App\Infrastructure\Messaging\Message\RefreshSendSizeLimitMessage;
use App\Service\Mail\GmailSmtpDelivery;
use App\Service\Mail\GraphApiSender;
use App\Service\Mail\OutlookSmtpDelivery;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * How large a message an account can send: the limit of the way its mail
 * actually leaves, in bytes of MIME as the server counts them (#1205).
 *
 * This replaced one constant, 25 MB per FILE, which stood in for every
 * server's limit and fitted none: servers limit the whole message, counted
 * encoded, and the number differs by account. Each way out answers for itself:
 *
 *   SMTP (password accounts)   the SIZE its server announces (SmtpSizeProbe)
 *   Gmail                      the SIZE smtp.gmail.com announces. Google
 *                              documents no number for the API's own send;
 *                              Gmail's SMTP is the same mail system, and plMail
 *                              already sends through it (GmailSmtpDelivery)
 *   Microsoft, Send over SMTP  the SIZE Outlook's SMTP announces
 *   Microsoft, through Graph   4 MB: what Graph takes as one raw-MIME sendMail
 *                              (GraphApiSender). Fixed, nothing to ask
 *   JMAP                       the server's maxSizeUpload, because the whole
 *                              message goes up as one blob (JmapApiSender)
 *
 * Asked once and kept on the account, then asked again after a week. Never
 * while somebody waits: limitFor() answers from what is kept, and a missing
 * or old answer is fetched by a worker (RefreshSendSizeLimitMessage). Until
 * then the limit is unknown, which is treated as none — the message is sent
 * and the server's refusal, if any, is reported as one.
 */
final readonly class SendSizeLimit
{
    /** How long an answer is trusted before it is asked for again. */
    private const string FRESH_FOR = '-7 days';

    public function __construct(
        private SmtpSizeProbe          $smtp,
        private JmapClient             $jmap,
        private EntityManagerInterface $em,
        private MessageBusInterface    $bus,
        private LoggerInterface        $logger,
    ) {
    }

    /** Bytes, or null when nothing is known. Never a network call. */
    public function limitFor(Account $account): ?int
    {
        if (true === $account->isMicrosoft() && false === $account->sendsOverOutlookSmtp) {
            return GraphApiSender::MAX_MIME_BYTES;
        }

        return $account->sendSizeLimit;
    }

    /**
     * Have a worker ask, when the kept answer is missing or a week old. For
     * the compose window, which shows the limits of every From it offers.
     */
    public function refreshIfStale(Account $account): void
    {
        if (null === $account->id || false === $this->asks($account)) {
            return;
        }

        $checked = $account->sendSizeCheckedAt;

        if (null !== $checked && $checked > new DateTimeImmutable(self::FRESH_FOR)) {
            return;
        }

        $this->bus->dispatch(new RefreshSendSizeLimitMessage((int) $account->id));
    }

    /** Ask now and keep the answer. The worker's half. */
    public function refresh(Account $account): ?int
    {
        $bytes = $this->ask($account);

        $account->sendSizeLimit     = $bytes;
        $account->sendSizeCheckedAt = new DateTimeImmutable();
        $this->em->flush();

        return $bytes;
    }

    /** Whether there is anything to ask: Graph's limit is fixed. */
    private function asks(Account $account): bool
    {
        return false === ($account->isMicrosoft() && false === $account->sendsOverOutlookSmtp);
    }

    private function ask(Account $account): ?int
    {
        if (true === $account->isMicrosoft()) {
            return true === $account->sendsOverOutlookSmtp
                ? $this->smtp->probe(OutlookSmtpDelivery::HOST, OutlookSmtpDelivery::PORT, 'tls')
                : GraphApiSender::MAX_MIME_BYTES;
        }

        if (true === $account->isGmail()) {
            return $this->smtp->probe(GmailSmtpDelivery::HOST, GmailSmtpDelivery::PORT, 'ssl');
        }

        if (true === $account->isJmap()) {
            try {
                return $this->jmap->session($account)->coreLimit('maxSizeUpload');
            } catch (\Throwable $failure) {
                $this->logger->info('SendSizeLimit: the JMAP session could not be read', [
                    'account' => $account->id,
                    'error'   => $failure->getMessage(),
                ]);

                return null;
            }
        }

        if (null === $account->smtpHost || '' === trim($account->smtpHost)) {
            return null;
        }

        return $this->smtp->probe($account->smtpHost, $account->smtpPort ?? 587, $account->smtpEncryption);
    }
}

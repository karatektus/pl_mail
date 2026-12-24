<?php

declare(strict_types=1);

namespace App\Service\Mail\SendSize;

use App\Domain\Helper\MailServerHost;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * The largest message an SMTP server says it accepts: the number on the SIZE
 * line of its EHLO answer (RFC 1870), asked once per account (#1205).
 *
 * Read before signing in, without credentials, and nothing is sent: the
 * transport greets, starts TLS where the server offers it (the second EHLO,
 * after STARTTLS, is the answer that counts), and is closed again. Symfony
 * skips AUTH when it has no username, which is what makes this a look rather
 * than a sign-in.
 *
 * Null when the server names no number — SIZE without one, or SIZE 0, both
 * mean "no fixed limit" — and when it cannot be reached: a limit nobody knows
 * is treated as none, and the server's own refusal at send time says the rest.
 * A server may still hold one person to less than it announces for everyone;
 * that, too, only the refusal can tell.
 */
readonly class SmtpSizeProbe
{
    /** Seconds. A probe nobody waits for, but one that must not hang a worker. */
    private const float TIMEOUT = 10.0;

    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string|null $encryption the account's own word: ssl, tls/starttls, none
     */
    public function probe(string $host, int $port, ?string $encryption): ?int
    {
        if (false === MailServerHost::isValid($host)) {
            return null;
        }

        $tls    = strtolower((string) ($encryption ?? 'tls'));
        $scheme = 'ssl' === $tls ? 'smtps' : 'smtp';

        try {
            $transport = Transport::fromDsn(sprintf('%s://%s:%d', $scheme, MailServerHost::forAuthority($host), $port));

            if (false === $transport instanceof EsmtpTransport) {
                return null;
            }

            $stream = $transport->getStream();

            if ($stream instanceof Transport\Smtp\Stream\SocketStream) {
                $stream->setTimeout(self::TIMEOUT);
            }

            $transport->start();
            $answer = $transport->executeCommand(sprintf("EHLO %s\r\n", $transport->getLocalDomain()), [250]);
            $transport->stop();
        } catch (\Throwable $failure) {
            $this->logger->info('SmtpSizeProbe: the server did not say how large a message may be', [
                'host'  => $host,
                'port'  => $port,
                'error' => $failure->getMessage(),
            ]);

            return null;
        }

        return self::sizeIn($answer);
    }

    /** The SIZE number of an EHLO answer, or null for none. Public for its test. */
    public static function sizeIn(string $ehlo): ?int
    {
        if (1 !== preg_match('/^250[ -]SIZE(?:[ \t]+(\d+))?[ \t]*\r?$/mi', $ehlo, $match)) {
            return null;
        }

        $size = (int) ($match[1] ?? 0);

        return $size > 0 ? $size : null;
    }
}

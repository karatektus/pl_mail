<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail\Mime;

use App\Domain\Helper\ApiMime;
use App\Domain\Helper\UndisclosedRecipients;
use App\Service\Mail\Mime\OutgoingEmail;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * #1235. A mail with only Bcc recipients is written with
 * `To: undisclosed-recipients:;` instead of with no To: at all, on every path
 * it leaves by: an SMTP transport, the HTTP send APIs (ApiMime), and the Sent
 * copy and raw message (toString()). Mail that names somebody in To or Cc is
 * written exactly as a plain Email.
 *
 * Symfony writes no To: for a mail that names nobody in To or Cc, so such a
 * mail left without one and spam filters counted it against the mail.
 */
final class OutgoingEmailTest extends TestCase
{
    public function testABccOnlyMailIsWrittenWithTheEmptyGroupAsItsTo(): void
    {
        $mime = $this->bccOnly()->toString();

        self::assertStringContainsString("\r\nTo: undisclosed-recipients:;\r\n", $mime);
        self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', $mime, 'the blind recipients stay out of the bytes');
        self::assertStringContainsString("\r\n\r\nHello.", $mime, 'the line sits among the headers, before the body');
    }

    public function testToStringAndToIterableWriteTheSameBytes(): void
    {
        $email = $this->bccOnly();

        self::assertSame($email->toString(), implode('', iterator_to_array($email->toIterable(), false)));
    }

    public function testAMailWithAToOrACcIsWrittenAsAPlainEmail(): void
    {
        foreach (['to', 'cc'] as $field) {
            $outgoing = $this->bccOnly()->{$field}('visible@example.test');
            $plain    = $this->fixed(new Email())->bcc('hidden@example.test', 'other@example.test')->{$field}('visible@example.test');

            self::assertFalse(UndisclosedRecipients::applies($outgoing));
            self::assertSame($plain->toString(), $outgoing->toString(), $field);
        }
    }

    public function testAMailWithNobodyInBccIsNotGivenTheGroup(): void
    {
        self::assertFalse(UndisclosedRecipients::applies($this->fixed(new OutgoingEmail())), 'nothing to stand in for');
    }

    /**
     * Through a Symfony transport, the way SmtpMailSender, GmailSmtpDelivery
     * and OutlookSmtpDelivery hand it over — the Email itself, no envelope —
     * so none of them needs to know: the bytes carry the group, the envelope
     * Symfony reads off the Email carries the Bcc recipients.
     */
    public function testAnSmtpTransportSendsTheGroupToTheBccRecipients(): void
    {
        $transport = new class extends AbstractTransport {
            public ?SentMessage $sent = null;

            protected function doSend(SentMessage $message): void
            {
                $this->sent = $message;
            }

            public function __toString(): string
            {
                return 'capture://';
            }
        };

        $transport->send($this->bccOnly());

        self::assertNotNull($transport->sent);

        $mime = $transport->sent->toString();

        self::assertStringContainsString("\r\nTo: undisclosed-recipients:;\r\n", $mime);
        self::assertDoesNotMatchRegularExpression('/^Bcc:/mi', $mime);
        self::assertSame(
            ['hidden@example.test', 'other@example.test'],
            array_map(static fn (Address $address): string => $address->getAddress(), $transport->sent->getEnvelope()->getRecipients()),
        );
    }

    public function testTheSendApisGetBothTheGroupAndTheBccHeader(): void
    {
        $mime = ApiMime::toString($this->bccOnly());

        self::assertStringContainsString("\r\nTo: undisclosed-recipients:;\r\n", $mime);
        self::assertMatchesRegularExpression('/^Bcc: hidden@example\.test, other@example\.test\r$/m', $mime, 'Gmail and Graph read the recipients from it');
    }

    private function bccOnly(): OutgoingEmail
    {
        return $this->fixed(new OutgoingEmail())->bcc('hidden@example.test', 'other@example.test');
    }

    /**
     * A Date and Message-ID of its own, so two mails built a moment apart
     * serialise to the same bytes and can be compared.
     *
     * @template T of Email
     *
     * @param T $email
     *
     * @return T
     */
    private function fixed(Email $email): Email
    {
        $email->from('sender@example.test')->subject('Hi')->text('Hello.')->date(new DateTimeImmutable('2026-12-19 12:00:00'));
        $email->getHeaders()->addIdHeader('Message-ID', 'fixed@example.test');

        return $email;
    }
}

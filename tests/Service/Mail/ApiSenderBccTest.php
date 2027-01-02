<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Domain\Helper\ApiMime;
use App\Entity\Mail\Account;
use App\Service\Gmail\GmailQuotaPacer;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\GmailApiSender;
use App\Repository\Mail\Message\MessageThreadingRepository;
use App\Service\Mail\GmailSmtpDelivery;
use App\Service\Mail\Mime\OutgoingEmail;
use App\Service\OAuth\OAuthTokenManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\Email;

/**
 * Blind recipients have to be in the raw MIME the HTTP send APIs receive.
 *
 * Gmail and Graph read the recipients out of the message they are handed, and
 * Email::toString() strips Bcc (it is written for SMTP, where Bcc travels in
 * the envelope) — so Bcc recipients on Google and Microsoft accounts were
 * silently never sent to.
 */
final class ApiSenderBccTest extends TestCase
{
    public function testGmailRawPayloadCarriesTheBccHeader(): void
    {
        $captured = null;

        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            // The send; the GET after it reads back Gmail's Message-ID (#702).
            if ('POST' !== $method) {
                return new MockResponse('{"id":"x","payload":{"headers":[]}}', ['http_code' => 200]);
            }

            $captured = ['url' => $url, 'headers' => $options['normalized_headers'], 'body' => $options['body']];

            return new MockResponse('{"id":"x"}', ['http_code' => 200]);
        });

        $tokens = $this->createStub(OAuthTokenManager::class);
        $tokens->method('getValidAccessToken')->willReturn('token');

        $sender = new GmailApiSender(new GmailApiClient($http, $tokens, new GmailQuotaPacer(new MockClock())), $this->createStub(GmailSmtpDelivery::class), new NullLogger(), $this->createStub(MessageThreadingRepository::class));

        self::assertTrue($sender->send($this->email(), new Account()));
        self::assertIsArray($captured);

        $mime = $this->uploadedMessage($captured);

        self::assertMatchesRegularExpression('/^Bcc: hidden@example\.test/m', $mime);
        self::assertStringContainsString('To: visible@example.test', $mime);
    }

    /**
     * A mail to Bcc recipients alone goes to Gmail without the empty To:
     * group that every other path writes (#1235): messages.send refuses it
     * with 400 "Invalid To header", and writes the same line itself (#1287).
     */
    public function testGmailGetsABccOnlyMailWithoutTheEmptyGroup(): void
    {
        $captured = null;

        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            if ('POST' !== $method) {
                return new MockResponse('{"id":"x","payload":{"headers":[]}}', ['http_code' => 200]);
            }

            $captured = ['url' => $url, 'headers' => $options['normalized_headers'], 'body' => $options['body']];

            return new MockResponse('{"id":"x"}', ['http_code' => 200]);
        });

        $tokens = $this->createStub(OAuthTokenManager::class);
        $tokens->method('getValidAccessToken')->willReturn('token');

        $sender = new GmailApiSender(new GmailApiClient($http, $tokens, new GmailQuotaPacer(new MockClock())), $this->createStub(GmailSmtpDelivery::class), new NullLogger(), $this->createStub(MessageThreadingRepository::class));

        $email = new OutgoingEmail()
            ->from('me@example.test')
            ->bcc('hidden@example.test')
            ->subject('Hi')
            ->text('Body');

        self::assertTrue($sender->send($email, new Account()));
        self::assertIsArray($captured);

        $mime = $this->uploadedMessage($captured);

        self::assertMatchesRegularExpression('/^Bcc: hidden@example\.test/m', $mime);
        self::assertDoesNotMatchRegularExpression('/^To:/mi', $mime);
        self::assertStringContainsString("\r\nTo: undisclosed-recipients:;\r\n", ApiMime::toString($email), 'Graph and JMAP keep it');
    }

    /**
     * Gmail's upload endpoint (#1205): the message as it is, beside its
     * metadata, not base64'd inside JSON — a third smaller on the wire.
     */
    public function testGmailGetsTheMessageAsAnUploadBesideItsThread(): void
    {
        $captured = null;

        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured): MockResponse {
            $captured = ['url' => $url, 'headers' => $options['normalized_headers'], 'body' => $options['body']];

            return new MockResponse('{"id":"x"}', ['http_code' => 200]);
        });

        $tokens = $this->createStub(OAuthTokenManager::class);
        $tokens->method('getValidAccessToken')->willReturn('token');

        $mime = "From: me@example.test\r\nTo: you@example.test\r\nSubject: Hi\r\n\r\nHello.\r\n";

        new GmailApiClient($http, $tokens, new GmailQuotaPacer(new MockClock()))->sendMime(new Account(), $mime, 'thread-7');

        self::assertIsArray($captured);
        self::assertStringStartsWith('https://gmail.googleapis.com/upload/gmail/v1/users/me/messages/send?', $captured['url']);
        self::assertStringContainsString('uploadType=multipart', $captured['url']);
        self::assertSame($mime, $this->uploadedMessage($captured), 'byte for byte');
        self::assertStringContainsString('{"threadId":"thread-7"}', $captured['body']);
    }

    /**
     * The message/rfc822 part of a multipart/related upload.
     *
     * @param array{url: string, headers: array<string, list<string>>, body: string} $captured
     */
    private function uploadedMessage(array $captured): string
    {
        self::assertMatchesRegularExpression('/boundary=(\S+)/', $captured['headers']['content-type'][0] ?? '');
        preg_match('/boundary=(\S+)/', $captured['headers']['content-type'][0], $match);

        $boundary = $match[1];
        $parts    = explode("--{$boundary}\r\n", $captured['body']);
        $message  = end($parts);

        self::assertStringStartsWith("Content-Type: message/rfc822\r\n\r\n", $message);
        self::assertStringEndsWith("\r\n--{$boundary}--\r\n", $message);

        return substr($message, strlen("Content-Type: message/rfc822\r\n\r\n"), -strlen("\r\n--{$boundary}--\r\n"));
    }

    public function testTheGraphMimeCarriesTheBccHeaderAndSmtpStillDoesNot(): void
    {
        $email = $this->email();

        // GraphApiSender hands exactly this string to sendMime().
        self::assertMatchesRegularExpression('/^Bcc: hidden@example\.test/m', ApiMime::toString($email));

        // The SMTP serialisation is untouched: there Bcc belongs in the envelope.
        self::assertStringNotContainsString('hidden@example.test', $email->toString());
    }

    private function email(): Email
    {
        return new Email()
            ->from('me@example.test')
            ->to('visible@example.test')
            ->bcc('hidden@example.test')
            ->subject('Hi')
            ->text('Body');
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Gmail;

use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Service\Gmail\GmailMessageBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A Gmail account used to lose every message a German sender wrote in latin-1.
 *
 * base64url decoding only undoes the transfer encoding; what falls out is
 * still in the sender's charset, and the builder never read the part's
 * Content-Type to find out which — `$part['headers']` was consulted only when
 * deciding whether an attachment was inline. So an ISO-8859-1 body went into
 * the entity with its 0xFC intact, and Postgres does not store that:
 *
 *   SELECT convert_from('\x477225fc25dfe5'::bytea, 'UTF8');
 *   ERROR: invalid byte sequence for encoding "UTF8": 0xfc
 *
 * The INSERT failed and took the rest of its batch with it, so this never
 * looked like a charset bug from the outside — it looked like mail going
 * missing.
 *
 * The flush at the end of each test is the assertion that matters; the string
 * comparisons only say the bytes are also correct.
 */
final class GmailMessageBuilderCharsetTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Connection $connection;
    private GmailMessageBuilder $builder;
    private Account $account;

    protected function setUp(): void
    {
        self::bootKernel();

        $container        = self::getContainer();
        $this->em         = $container->get(EntityManagerInterface::class);
        $this->connection = $container->get(Connection::class);
        $this->builder    = $container->get(GmailMessageBuilder::class);

        $this->connection->beginTransaction();
        $this->account = $this->seedAccount();
    }

    protected function tearDown(): void
    {
        if (true === $this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testALatin1BodySurvivesToValidUtf8(): void
    {
        $message = $this->build($this->payload(
            charset: 'ISO-8859-1',
            text: "Gr\xfc\xdfe von J\xf6rg",
            html: "<p>Gr\xfc\xdfe von J\xf6rg</p>",
        ));

        self::assertSame('Grüße von Jörg', $message->bodyText);
        self::assertSame('<p>Grüße von Jörg</p>', $message->bodyHtml);
    }

    /**
     * The reason the fallback is windows-1252 and never iso-8859-1. 0x93 and
     * 0x94 are the curly quotes a Windows client emits under a latin-1 label;
     * read as the C1 control characters latin-1 actually defines there they
     * become invisible, and the sentence loses its punctuation silently.
     */
    public function testCp1252PunctuationUnderALatin1LabelIsReadAsPunctuation(): void
    {
        $message = $this->build($this->payload(
            charset: 'iso-8859-1',
            text: "Das \x93Sonderangebot\x94 \x96 nur heute",
            html: "<p>Das \x93Sonderangebot\x94</p>",
        ));

        self::assertSame('Das “Sonderangebot” – nur heute', $message->bodyText);
        self::assertStringContainsString('“Sonderangebot”', (string) $message->bodyHtml);
    }

    /** The overwhelmingly common case has to be byte-for-byte untouched. */
    public function testAUtf8BodyIsUnchanged(): void
    {
        $message = $this->build($this->payload(
            charset: 'UTF-8',
            text: 'Grüße 🎉',
            html: '<p>Grüße 🎉</p>',
        ));

        self::assertSame('Grüße 🎉', $message->bodyText);
        self::assertSame('<p>Grüße 🎉</p>', $message->bodyHtml);
    }

    /**
     * #1234: Gmail converts these bodies to UTF-8 itself and leaves the label.
     * Converted once more, the text was question marks and half-width katakana.
     */
    #[DataProvider('multiByteLabels')]
    public function testABodyGmailAlreadyConvertedIsNotConvertedAgain(string $charset): void
    {
        $message = $this->build($this->payload(
            charset: $charset,
            text: 'ソニー銀行からのお知らせ',
            html: '<p>ソニー銀行からのお知らせ</p>',
        ));

        self::assertSame('ソニー銀行からのお知らせ', $message->bodyText);
        self::assertSame('<p>ソニー銀行からのお知らせ</p>', $message->bodyHtml);
    }

    /** And bytes that really are in the declared charset still are converted. */
    #[DataProvider('multiByteLabels')]
    public function testABodyStillInItsDeclaredCharsetIsConverted(string $charset): void
    {
        $encode  = static fn (string $text): string => (string) mb_convert_encoding($text, $charset, 'UTF-8');
        $message = $this->build($this->payload(
            charset: $charset,
            text: $encode('お知らせ'),
            html: $encode('<p>お知らせ</p>'),
        ));

        self::assertSame('お知らせ', $message->bodyText);
        self::assertSame('<p>お知らせ</p>', $message->bodyHtml);
    }

    /** @return iterable<string, array{string}> */
    public static function multiByteLabels(): iterable
    {
        yield 'ISO-2022-JP' => ['ISO-2022-JP'];
        yield 'Shift_JIS' => ['Shift_JIS'];
        yield 'EUC-JP' => ['EUC-JP'];
    }

    /**
     * No charset parameter at all is normal for text/plain, and the part is
     * usually genuine UTF-8 — but when it is not, it still must not be able to
     * fail the INSERT.
     */
    public function testAnUndeclaredEightBitBodyIsStillStorable(): void
    {
        $message = $this->build($this->payload(
            charset: null,
            text: "Gr\xfc\xdfe",
            html: '<p>ok</p>',
        ));

        self::assertSame('Grüße', $message->bodyText);
    }

    /** A charset name mbstring cannot use is not a reason to lose a message. */
    public function testABogusCharsetDoesNotThrow(): void
    {
        $message = $this->build($this->payload(
            charset: 'x-mac-nonsense-9000',
            text: "Gr\xfc\xdfe",
            html: '<p>ok</p>',
        ));

        self::assertTrue(mb_check_encoding((string) $message->bodyText, 'UTF-8'));
    }

    /**
     * The subject went through MimeHeaderHelper and the filename did not, so a
     * raw 8-bit attachment name was the same rejected INSERT by another route.
     */
    public function testARaw8BitAttachmentFilenameIsNormalised(): void
    {
        $payload = $this->payload(charset: 'UTF-8', text: 'x', html: '<p>x</p>');
        $payload['payload']['parts'][] = [
            'mimeType' => 'application/pdf',
            'filename' => "\xdcbersicht.pdf",
            'body'     => ['attachmentId' => 'att-1', 'size' => 1024],
        ];

        $message = $this->build($payload);

        self::assertSame('Übersicht.pdf', $this->attachmentPart($message)?->filename);
    }

    /** And an encoded word in a filename is decoded rather than displayed. */
    public function testAnEncodedWordFilenameIsDecoded(): void
    {
        $payload = $this->payload(charset: 'UTF-8', text: 'x', html: '<p>x</p>');
        $payload['payload']['parts'][] = [
            'mimeType' => 'application/pdf',
            'filename' => '=?ISO-8859-1?Q?Geb=FChren.pdf?=',
            'body'     => ['attachmentId' => 'att-2', 'size' => 1024],
        ];

        $message = $this->build($payload);

        self::assertSame('Gebühren.pdf', $this->attachmentPart($message)?->filename);
    }

    /**
     * #674: Gmail handed over a filename written as RFC 2231 continuations as
     * the whole unjoined header, over 255 characters, and the INSERT was
     * refused — with the 49 other messages of its batch, every hour. Joined,
     * it is the name the sender wrote, and the column takes it at any length.
     */
    public function testAFilenameInRfc2231ContinuationsIsJoinedAndStoredWhole(): void
    {
        $pieces = [
            'Regulamin Promocji „Pakiet CANAL+ za 45 zl',
            ' swiadczony przez CANAL+ Polska S.A. w zestawie',
            ' z pakietem Player swiadczonym przez TVN spolka',
            ' akcyjna sp. j. (dawniej: TVN Digital S.A.)',
            ' i jeszcze troche tekstu, zeby przekroczyc limit',
            ' dwustu piecdziesieciu pieciu znakow.pdf',
        ];

        $raw = $pieces[0];

        foreach (array_slice($pieces, 1) as $i => $piece) {
            $raw .= "\";\n    filename*" . ($i + 1) . '="' . $piece;
        }

        $payload = $this->payload(charset: 'UTF-8', text: 'x', html: '<p>x</p>');
        $payload['payload']['parts'][] = [
            'mimeType' => 'application/pdf',
            'filename' => $raw,
            'body'     => ['attachmentId' => 'att-674', 'size' => 1024],
        ];

        $message  = $this->build($payload);
        $filename = (string) $this->attachmentPart($message)?->filename;

        self::assertSame(implode('', $pieces), $filename);
        self::assertGreaterThan(255, mb_strlen($filename), 'longer than the column used to be');
    }

    // ── Fixtures ──────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $payload
     */
    private function build(array $payload): Message
    {
        $message = $this->builder->build($payload, $this->account);

        $this->em->persist($message);

        // The point of the whole test: before the fix this threw
        // "invalid byte sequence for encoding UTF8".
        $this->em->flush();

        return $message;
    }

    private function attachmentPart(Message $message): ?MessagePart
    {
        $parts = $this->em->getRepository(MessagePart::class)->findBy(['message' => $message]);

        return $parts[0] ?? null;
    }

    /**
     * One multipart/alternative with a text and an HTML part, both carrying
     * the same declared charset — which is how real mail arrives.
     *
     * @return array<string,mixed>
     */
    private function payload(?string $charset, string $text, string $html): array
    {
        $contentType = static fn (string $type): array => [
            ['name' => 'Content-Type', 'value' => null === $charset ? $type : $type . '; charset=' . $charset],
        ];

        return [
            'id'       => 'gmail-charset-' . uniqid('', true),
            'threadId' => 'thread-charset',
            'labelIds' => ['INBOX'],
            'payload'  => [
                'mimeType' => 'multipart/mixed',
                'headers'  => [
                    ['name' => 'Subject', 'value' => 'Angebot'],
                    ['name' => 'From', 'value' => 'Jörg <joerg@example.test>'],
                    ['name' => 'To', 'value' => 'me@example.test'],
                    ['name' => 'Message-ID', 'value' => '<charset-' . uniqid('', true) . '@example.test>'],
                ],
                'parts' => [[
                    'mimeType' => 'multipart/alternative',
                    'parts'    => [
                        [
                            'mimeType' => 'text/plain',
                            'headers'  => $contentType('text/plain'),
                            'body'     => ['data' => self::encode($text)],
                        ],
                        [
                            'mimeType' => 'text/html',
                            'headers'  => $contentType('text/html'),
                            'body'     => ['data' => self::encode($html)],
                        ],
                    ],
                ]],
            ],
        ];
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function seedAccount(): Account
    {
        $user = new User();
        $user->email = 'gmail-charset-' . uniqid('', true) . '@example.test';
        $user->nameFirst = 'Gmail';
        $user->nameLast = 'Charset';
        $user->roles = ['ROLE_USER'];
        $user->password = 'x';
        $this->em->persist($user);

        $account = new Account();
        $account->usr = $user;
        $account->email = 'Gmail Charset Fixture';
        $account->username = 'gmail-charset-fixture@example.test';
        $account->imapHost = 'localhost';
        $account->imapPort = 993;
        $account->imapEncryption = 'ssl';
        $account->smtpHost = 'localhost';
        $account->smtpPort = 587;
        $account->smtpEncryption = 'starttls';
        $account->password = 'x';
        $account->authType = 'password';
        $account->mailEnabled = true;
        $this->em->persist($account);

        $this->em->flush();

        return $account;
    }
}

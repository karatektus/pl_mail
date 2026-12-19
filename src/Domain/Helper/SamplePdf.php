<?php

declare(strict_types=1);

namespace App\Domain\Helper;

/**
 * A small, valid PDF, built rather than committed.
 *
 * plMail ships two mailboxes of invented mail — the demo's, and the E2E
 * fixtures — and both wanted a PDF in them: the demo so a visitor has something
 * to open, the fixtures so the reader can be tested. A generated document beats
 * a binary blob in git for the reason a fixture usually should be code: it can
 * say what is unusual about it, and a blob cannot.
 *
 * Deliberately hand-written rather than produced by a library. The server has
 * no PDF library and is not gaining one to make sample data — see
 * AttachmentThumbnailer, which declines to render PDFs for the same reason.
 * What is needed here is a few hundred bytes of well-formed syntax, and that is
 * cheaper to write than to depend on.
 *
 * The cross-reference offsets are COMPUTED. A heredoc with hand-counted byte
 * offsets is correct exactly until somebody edits a string inside it, and the
 * failure then is a document that opens in some readers and not others.
 */
final readonly class SamplePdf
{
    /**
     * The 32 bytes the standard security handler pads every password with.
     * Fixed by the PDF specification (ISO 32000-1, 7.6.3.3, algorithm 2).
     */
    private const string PASSWORD_PADDING = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08"
        ."\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

    /** Every permission granted; only opening the document is locked. */
    private const int PERMISSIONS = -4;

    /**
     * Printing (bit 3) and copying (bit 5) withheld, everything else granted:
     * -4 with 4 and 16 taken out. What restricted() carries, and the two
     * restrictions plMail is asked to ignore (#1195).
     */
    private const int NO_PRINT_NO_COPY = -24;

    /**
     * A document of plain lines, one page.
     *
     * @param list<string> $lines ASCII only — see escape()
     */
    public static function document(string $title, array $lines): string
    {
        $content = self::text($title, $lines);

        return self::assemble([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                .'/Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
            $content,
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ]);
    }

    /**
     * Two pages, the second of which is awkward on purpose.
     *
     * Page two carries `/Rotate 90` AND a MediaBox whose origin is not (0,0) —
     * the two things that make a stamped signature land in the wrong place, and
     * the two a PDF picked off the internet almost never has. A fixture that
     * exercises only the easy case passes while the feature is broken for the
     * documents people are actually asked to sign.
     */
    public static function awkward(): string
    {
        return self::assemble([
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                .'/Resources << /Font << /F1 7 0 R >> >> /Contents 4 0 R >>',
            self::text('plMail test page one', []),
            '<< /Type /Page /Parent 2 0 R /MediaBox [20 30 615 872] /Rotate 90 '
                .'/Resources << /Font << /F1 7 0 R >> >> /Contents 6 0 R >>',
            self::text('Rotated page two', []),
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ]);
    }

    /**
     * One page that opens only with `$password`.
     *
     * The standard security handler at revision 3: RC4 with a 128-bit key,
     * which is what most bank and payroll systems still write and what every
     * reader opens. The owner password is a fixed one of its own, so that the
     * user password is the only thing a test can type to get in.
     *
     * Everything that would vary between runs is fixed — the file identifier
     * included, which feeds the key — so the same password always yields the
     * same bytes and a failing spec can be reproduced from the seed alone.
     */
    public static function locked(string $password): string
    {
        return self::encrypted($password, self::PERMISSIONS, 'plMail locked page', 'Opened with the password.');
    }

    /**
     * One page that opens without a password and forbids printing and copying.
     *
     * The other kind of protected PDF (#1195): an empty user password, so
     * every reader opens it without asking, and permissions that a reader is
     * meant to enforce. pdf.js reports it as encrypted all the same, which is
     * what the reader's "Download unlocked" button is shown for.
     */
    public static function restricted(): string
    {
        return self::encrypted('', self::NO_PRINT_NO_COPY, 'plMail restricted page', 'Printing is forbidden.');
    }

    /**
     * The standard security handler, revision 3, over one page of text.
     *
     * @param string $password    the user password; empty opens without asking
     * @param int    $permissions the /P value, as the signed 32-bit integer
     */
    private static function encrypted(string $password, int $permissions, string $heading, string $line): string
    {
        $id    = md5('plMail sample document', true);
        $owner = self::rounds(self::md5Chain(self::pad('plMail sample owner')), self::pad($password));
        $key   = self::md5Chain(self::pad($password).$owner.pack('V', $permissions).$id);
        $user  = self::rounds($key, md5(self::PASSWORD_PADDING.$id, true)).str_repeat("\0", 16);

        // The content stream is object 4, and its bytes are encrypted with a
        // key derived from that number — so it is built for its slot rather
        // than passed through text(), and stays in the slot it was built for.
        $body = self::textBody($heading, [$line]);

        return self::assemble(
            [
                '<< /Type /Catalog /Pages 2 0 R >>',
                '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] '
                    .'/Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
                self::stream(self::rc4(self::objectKey($key, 4), $body)),
                '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
                sprintf(
                    '<< /Filter /Standard /V 2 /R 3 /Length 128 /P %d /O <%s> /U <%s> >>',
                    $permissions,
                    bin2hex($owner),
                    bin2hex($user),
                ),
            ],
            sprintf(' /Encrypt 6 0 R /ID [<%1$s> <%1$s>]', bin2hex($id)),
        );
    }

    /**
     * A content stream: a heading, then the lines under it.
     *
     * @param list<string> $lines
     */
    private static function text(string $heading, array $lines): string
    {
        return self::stream(self::textBody($heading, $lines));
    }

    /**
     * The drawing operators of text(), without the stream around them.
     *
     * @param list<string> $lines
     */
    private static function textBody(string $heading, array $lines): string
    {
        $body = sprintf("BT /F1 18 Tf 72 760 Td (%s) Tj ET\n", self::escape($heading));
        $y    = 720;

        foreach ($lines as $line) {
            $body .= sprintf("BT /F1 11 Tf 72 %d Td (%s) Tj ET\n", $y, self::escape($line));
            $y -= 18;
        }

        return $body;
    }

    private static function stream(string $bytes): string
    {
        return '<< /Length '.strlen($bytes)." >>\nstream\n".$bytes."\nendstream";
    }

    /** A password cut or padded to the 32 bytes the handler works on. */
    private static function pad(string $password): string
    {
        return substr($password.self::PASSWORD_PADDING, 0, 32);
    }

    /** MD5, then MD5 of that fifty more times — revision 3's key stretching. */
    private static function md5Chain(string $input): string
    {
        $hash = md5($input, true);

        for ($round = 0; $round < 50; ++$round) {
            $hash = md5($hash, true);
        }

        return $hash;
    }

    /**
     * RC4 with the key, then nineteen more times with the key XORed by the
     * round number — how revision 3 computes both /O and /U.
     */
    private static function rounds(string $key, string $data): string
    {
        $data = self::rc4($key, $data);

        for ($round = 1; $round <= 19; ++$round) {
            $data = self::rc4($key ^ str_repeat(chr($round), strlen($key)), $data);
        }

        return $data;
    }

    /** The key one object's strings and streams are encrypted with (algorithm 1). */
    private static function objectKey(string $key, int $number): string
    {
        return substr(md5($key.substr(pack('V', $number), 0, 3)."\0\0", true), 0, 16);
    }

    /**
     * RC4, written out.
     *
     * Not openssl_encrypt('rc4'): OpenSSL 3 moved RC4 to its legacy provider,
     * which PHP images do not load, so the cipher is simply missing there. It
     * is twenty lines, and this only ever encrypts a sample document.
     */
    private static function rc4(string $key, string $data): string
    {
        $state  = range(0, 255);
        $length = strlen($key);
        $j      = 0;

        for ($i = 0; $i < 256; ++$i) {
            $j = ($j + $state[$i] + ord($key[$i % $length])) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
        }

        $out = '';
        $i   = 0;
        $j   = 0;

        for ($k = 0, $n = strlen($data); $k < $n; ++$k) {
            $i = ($i + 1) % 256;
            $j = ($j + $state[$i]) % 256;
            [$state[$i], $state[$j]] = [$state[$j], $state[$i]];
            $out .= chr(ord($data[$k]) ^ $state[($state[$i] + $state[$j]) % 256]);
        }

        return $out;
    }

    /**
     * PDF string literals escape their own delimiters.
     *
     * Non-ASCII is dropped rather than encoded: doing it properly means a font
     * with the right encoding, and this builder exists to avoid needing one.
     * Callers pass ASCII; a stray umlaut disappearing is better than a document
     * that will not parse.
     */
    private static function escape(string $text): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]/', '', $text) ?? '';

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
    }

    /**
     * Objects in, a file out, with a correct cross-reference table.
     *
     * @param list<string> $objects 1-indexed in the document, 0-indexed here
     * @param string       $trailer more trailer entries, each with a leading space
     */
    private static function assemble(array $objects, string $trailer = ''): string
    {
        $out     = "%PDF-1.4\n";
        $offsets = [];

        foreach ($objects as $index => $body) {
            $offsets[] = strlen($out);
            $out .= ($index + 1)." 0 obj\n".$body."\nendobj\n";
        }

        $startxref = strlen($out);
        $count     = count($objects) + 1;

        $out .= "xref\n0 ".$count."\n0000000000 65535 f \n";

        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out."trailer\n<< /Size ".$count." /Root 1 0 R".$trailer." >>\nstartxref\n".$startxref."\n%%EOF\n";
    }
}

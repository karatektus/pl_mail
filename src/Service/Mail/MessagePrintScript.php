<?php

declare(strict_types=1);

namespace App\Service\Mail;

/**
 * The print page's one script, and the CSP hash that authorises it.
 *
 * The page is a stranger's sanitised HTML put straight into a document of
 * ours, with no frame around it. So its own <meta> policy names this script by
 * hash, which allows one exact text and nothing else. The application's header
 * applies on top and allows it by the request's nonce, as it does every inline
 * script of a page: header and page are one response here, so the nonce that
 * could not work for the message frame works. Naming the hash in the header
 * too would allow this script on every page, for nothing.
 *
 * Apart from MessageFrameScript, whose hash the header has to name, and
 * neither page allows the other's script. It was a one-line constant until the
 * print page had to draw pictures in their declared size as the frame does
 * (#1374). That rule is a file both scripts are built from, so this is read
 * from disk the same way, and the hash is derived from what was read.
 */
final class MessagePrintScript
{
    /** In this order: the print script calls the shared rule. */
    private const array FILES = [
        '/templates/mail/_declared_picture_size.js',
        '/templates/mail/_print_script.js',
    ];

    private ?string $source = null;
    private ?string $hash   = null;

    public function __construct(private readonly string $projectDir)
    {
    }

    /** Embedded verbatim: a space more between the tags is another hash. */
    public function source(): string
    {
        return $this->source ??= implode("\n", array_map(
            fn (string $file): string => rtrim((string) file_get_contents($this->projectDir . $file), "\n"),
            self::FILES,
        ));
    }

    /** The `sha256-…` source expression naming it: Base64 of the raw digest. */
    public function hash(): string
    {
        return $this->hash ??= 'sha256-' . base64_encode(hash('sha256', $this->source(), true));
    }
}

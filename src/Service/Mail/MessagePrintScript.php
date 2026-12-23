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
 * neither page allows the other's script. The text is a constant rather than a
 * file because it is one line; the hash is derived from it either way.
 */
final class MessagePrintScript
{
    /** Embedded verbatim: a space more between the tags is another hash. */
    public const string SOURCE = "window.addEventListener('load', () => window.print());";

    /** The `sha256-…` source expression naming it: Base64 of the raw digest. */
    public static function hash(): string
    {
        return 'sha256-' . base64_encode(hash('sha256', self::SOURCE, true));
    }
}

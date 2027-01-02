<?php

declare(strict_types=1);

namespace App\Service\Mail\Document;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Mints and reads the grant an app's attachment viewer opens with (#1404).
 *
 * The apps sign in with a JMAP credential, and a WebView that loads a page
 * can send that credential on the first request and on no other: not on the
 * page's stylesheet, not on a picture inside the document, not on a sheet tab.
 * So the page is reached the way a message's inline pictures are
 * (InlineAttachmentSigner): by an HMAC in the URL, under a firewall with no
 * session at all, and every request behind it checks the grant itself.
 *
 * WHAT IT GRANTS
 * --------------
 * Reading ONE attachment, as ONE user, until it expires: the user id, the
 * part id and the expiry are signed together. The user is in it, where the
 * inline pictures' signature has none, so that every request can ask again
 * whether that person may still read the mailbox. Access taken away — a
 * shared mailbox unshared, an account removed — ends a grant on its next
 * request, not when it runs out.
 *
 * WHY IT IS NOT USED ONCE
 * -----------------------
 * The page asks for its pictures and its other sheets with the same grant,
 * so a grant spent on the first request would break the page it opened. A
 * short life instead: long enough to read a workbook sheet by sheet, and the
 * app asks for a new one each time the viewer opens.
 *
 * The payload is prefixed, as InlineAttachmentSigner's is, so no other
 * signature minted with the same secret can be replayed as this one.
 */
final readonly class AppPreviewGrant
{
    /** Thirty minutes: one sitting with one document. */
    public const int LIFETIME = 1800;

    private const int SIGNATURE_LENGTH = 32;

    public function __construct(
        private ClockInterface $clock,
        #[Autowire('%kernel.secret%')]
        private string         $secret,
    ) {}

    public function mint(int $userId, int $partId): string
    {
        $expires = $this->clock->now()->getTimestamp() + self::LIFETIME;

        return sprintf('%d.%d.%d.%s', $userId, $partId, $expires, $this->sign($userId, $partId, $expires));
    }

    /**
     * The user and the part a grant names, or null for one that is malformed,
     * forged or expired — which the routes answer alike, with a 404.
     *
     * @return array{user: int, part: int}|null
     */
    public function read(string $grant): ?array
    {
        if (1 !== preg_match('/^([1-9][0-9]*)\.([1-9][0-9]*)\.([1-9][0-9]*)\.([0-9a-f]+)$/', $grant, $match)) {
            return null;
        }

        [, $userId, $partId, $expires, $signature] = $match;

        if ((int) $expires <= $this->clock->now()->getTimestamp()) {
            return null;
        }

        if (false === hash_equals($this->sign((int) $userId, (int) $partId, (int) $expires), $signature)) {
            return null;
        }

        return ['user' => (int) $userId, 'part' => (int) $partId];
    }

    /** When a grant this class minted runs out, as a Unix time. */
    public function expiresOf(string $grant): int
    {
        return (int) (explode('.', $grant)[2] ?? 0);
    }

    private function sign(int $userId, int $partId, int $expires): string
    {
        return substr(
            hash_hmac('sha256', sprintf('app-preview:%d:%d:%d', $userId, $partId, $expires), $this->secret),
            0,
            self::SIGNATURE_LENGTH,
        );
    }
}

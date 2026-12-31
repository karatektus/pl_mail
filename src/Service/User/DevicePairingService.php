<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Domain\Enum\User\ApiTokenScope;
use App\Entity\User\ApiToken;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Pairing a phone by scanning a code.
 *
 * The alternative — showing the app password itself and having the user type
 * it — is 71 characters of base16 copied off one screen onto another, usually
 * a phone keyboard. It is the worst moment in onboarding and the one most
 * likely to be got wrong.
 *
 * **The QR never contains the app password.** It carries a short-lived,
 * single-use pairing code, which the app exchanges for a freshly minted one.
 * That matters because a QR on a laptop screen is a thing people photograph,
 * screen-share and walk away from: a code that is dead two minutes later, and
 * dead immediately once used, cannot hand anybody a permanent key to a
 * mailbox. Embedding the password would.
 *
 * Codes live in the cache rather than a table. A two-minute single-use secret
 * has no business surviving a restart — losing them on deploy costs the user
 * one rescan, and a table would need a migration, an index and a sweeper to
 * hold data whose whole lifetime is shorter than a deploy.
 */
final readonly class DevicePairingService
{
    /**
     * Long enough to walk to the sofa and find the app; short enough that a
     * code left on a screen at the end of the day is already useless.
     */
    private const int TTL_SECONDS = 120;

    /**
     * 32 bytes of CSPRNG. Guessing one inside its two-minute window is not a
     * thing that happens, which is why this endpoint needs no lockout of its
     * own — there is nothing to brute-force.
     */
    private const int CODE_BYTES = 32;

    private const string PREFIX = 'device_pairing_';

    /**
     * The associated data the browser seals the keys for a new device under
     * (assets/crypto/pairing.js), and the app opens them with. See
     * issue()'s $keys.
     */
    public const string TRANSFER_PURPOSE = 'plmail/pairing-transfer';

    /** A few user keys sealed as JSON; nothing legitimate comes near it. */
    public const int MAX_KEYS_BYTES = 16384;

    /**
     * A challenge as the browser sign-in takes it (#950): base64url of a
     * SHA-256, unpadded, which is always 43 characters.
     */
    private const string CHALLENGE_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public function __construct(
        private CacheItemPoolInterface $cache,
        private EntityManagerInterface $entityManager,
        private UserRepository $userRepository,
    ) {
    }

    /**
     * Mints a pairing code for a signed-in user.
     *
     * $keys, when the browser that asked has the person's keyring open: their
     * user keys, sealed by the browser under a transfer key that goes into
     * the QR code's fragment and nowhere else (issue #28, phase 6 — the way
     * Signal hands keys to a linked device). Kept beside the code for as long
     * as the code lives, handed to the app with its app password, and
     * readable by nothing that has not seen the QR code.
     *
     * $challenge, from the browser sign-in (#950): base64url(SHA-256) of a
     * secret the app made before it opened the browser, as in OAuth's PKCE.
     * That sign-in hands the code back through a `plmail://` link, and any
     * app can register that scheme; with a challenge, a code caught on the
     * way is worth nothing to whoever caught it, since redeem() then wants
     * the secret too. A QR code has none: it travels through a camera, not
     * through the system's link handling.
     *
     * @return array{code:string,expiresAt:\DateTimeImmutable}
     */
    public function issue(User $user, ?string $keys = null, ?string $challenge = null): array
    {
        if (null !== $challenge && false === self::isChallenge($challenge)) {
            throw new \InvalidArgumentException('Not a pairing challenge.');
        }

        $code = rtrim(strtr(base64_encode(random_bytes(self::CODE_BYTES)), '+/', '-_'), '=');

        if (null !== $keys && (strlen($keys) > self::MAX_KEYS_BYTES || 1 !== preg_match('/^v1\.[A-Za-z0-9+\/=]+\.[A-Za-z0-9+\/=]+$/', $keys))) {
            $keys = null;
        }

        $item = $this->cache->getItem(self::PREFIX.hash('sha256', $code));
        $item->set(null === $keys && null === $challenge
            ? (int) $user->id
            : ['user' => (int) $user->id, 'keys' => $keys, 'challenge' => $challenge]);
        $item->expiresAfter(self::TTL_SECONDS);

        $this->cache->save($item);

        return [
            'code' => $code,
            'expiresAt' => new \DateTimeImmutable(sprintf('+%d seconds', self::TTL_SECONDS)),
        ];
    }

    /**
     * Exchanges a pairing code for a real app password.
     *
     * Burns the code first, so a redeem that races itself — two taps, a retried
     * request — mints one credential rather than two. Returns null for a code
     * that is unknown, expired or already used; the caller must not
     * distinguish those, because doing so would confirm which codes had once
     * been real.
     *
     * `keys` is there only when the browser sealed the keyring for the new
     * device; see issue().
     *
     * $verifier is the secret behind a code issued with a challenge. A code
     * with one is refused without it, after being burned all the same: if
     * someone else is holding it, the app it was meant for never got it.
     * A verifier sent for a code without a challenge is ignored.
     *
     * @return array{secret:string,username:string,keys?:string}|null
     */
    public function redeem(string $code, string $deviceName, ?string $verifier = null): ?array
    {
        $key = self::PREFIX.hash('sha256', $code);
        $item = $this->cache->getItem($key);

        if (false === $item->isHit()) {
            return null;
        }

        $stored = $item->get();
        $userId = is_array($stored) ? $stored['user'] : $stored;
        $keys   = is_array($stored) ? $stored['keys'] : null;
        $challenge = is_array($stored) ? ($stored['challenge'] ?? null) : null;
        $this->cache->deleteItem($key);

        if (null !== $challenge && false === self::verifies($verifier, $challenge)) {
            return null;
        }

        $user = $this->userRepository->find($userId);

        if (null === $user) {
            return null;
        }

        ['token' => $token, 'secret' => $secret] = ApiToken::create($user, $deviceName, ApiTokenScope::all());

        $this->entityManager->persist($token);
        $this->entityManager->flush();

        return ['secret' => $secret, 'username' => (string) $user->email] + (null === $keys ? [] : ['keys' => $keys]);
    }

    public static function isChallenge(string $challenge): bool
    {
        return 1 === preg_match(self::CHALLENGE_PATTERN, $challenge);
    }

    private static function verifies(?string $verifier, string $challenge): bool
    {
        if (null === $verifier || '' === $verifier) {
            return false;
        }

        $hash = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $hash);
    }

    /**
     * What goes into the QR.
     *
     * A URL rather than bare JSON so the same string works as a deep link when
     * the code is on the same device the app is on — tapping it is the whole
     * flow, with no camera involved.
     */
    public function pairingUri(string $baseUrl, string $code): string
    {
        return sprintf(
            'plmail://pair?host=%s&code=%s',
            rawurlencode(rtrim($baseUrl, '/')),
            rawurlencode($code),
        );
    }
}

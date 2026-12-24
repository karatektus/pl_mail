<?php

declare(strict_types=1);

namespace App\Service\Calendar\Push;

use App\Infrastructure\Http\PublicHostName;
use App\Service\Setup\PublicUrlSetting;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The address a calendar provider calls back to, and whether there is one.
 *
 * Built from the configured public base URL rather than from the incoming
 * request, for the reason GraphSubscriptionManager states at length: reverse
 * proxies are the normal deployment, so a URL derived from a request carries an
 * internal hostname, or http:// after TLS termination, and the provider rejects
 * the registration with a validation error that is genuinely unpleasant to
 * diagnose. There is no request at all in the process that actually registers
 * these — a scheduled console command — which settles it.
 *
 * Resolved per call, never injected as a string. The workers are long-running
 * and the public address is typically saved from the setup screen after they
 * booted; a value snapshotted at container build would leave push permanently
 * unconfigured on the very install that just fixed it.
 *
 * One rule for everything Google and Microsoft call back to: calendar push asks
 * it here, and so does GraphSubscriptionManager for mail. JMAP push keeps its
 * own, because the server calling back there is the user's own and may well sit
 * on the same private network as plMail.
 */
final readonly class PushCallbackUrl
{
    /**
     * How long an address a provider could not resolve is left alone. A day,
     * so that fixing the DNS record is enough; changing the setting is noticed
     * at once, because the memory is keyed by the address.
     */
    private const int UNRESOLVABLE_SECONDS = 86400;

    public function __construct(
        private UrlGeneratorInterface  $urlGenerator,
        private PublicUrlSetting       $publicUrl,
        private CacheItemPoolInterface $noticeCache,
    ) {}

    /**
     * Whether a callback could arrive here at all.
     *
     * Both providers refuse a notification URL that is not HTTPS and neither
     * will ever reach an address on a private network, so answering this
     * locally turns a confusing remote rejection — repeated once per calendar,
     * every hour (#1262) — into one log line that names the setting.
     */
    public function isPubliclyRoutable(): bool
    {
        $base = trim((string) $this->publicUrl->current());

        if ('' === $base) {
            return false;
        }

        if (false === str_starts_with($base, 'https://')) {
            return false;
        }

        $host = parse_url($base, PHP_URL_HOST);

        if (false === is_string($host)) {
            return false;
        }

        if (false === PublicHostName::isPossible($host)) {
            return false;
        }

        return false === $this->noticeCache->getItem($this->unresolvableKey())->isHit();
    }

    /**
     * Take a provider's refusal of the address, and remember it when it says
     * the name does not resolve.
     *
     * For the names whose spelling does not give them away: a Tailscale name
     * without Funnel, a domain that only exists on the company's own DNS.
     * Without this every hourly run asked again, for every calendar.
     */
    public function noteRefusal(string $answer): void
    {
        if (false === stripos($answer, 'Failed to resolve domain')) {
            return;
        }

        $item = $this->noticeCache->getItem($this->unresolvableKey());

        $item->set(true);
        $item->expiresAfter(self::UNRESOLVABLE_SECONDS);

        $this->noticeCache->save($item);
    }

    /** The absolute URL of one webhook route, against the configured base. */
    public function of(string $route): string
    {
        return rtrim((string) $this->publicUrl->current(), '/') . $this->urlGenerator->generate($route);
    }

    /** What the log line and the admin panel show when there is nothing usable. */
    public function base(): string
    {
        return (string) $this->publicUrl->current();
    }

    /** Hashed, because a URL holds characters a cache key may not. */
    private function unresolvableKey(): string
    {
        return 'push_callback_unresolvable_' . hash('sha256', trim($this->base()));
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Whether a host, going by its spelling alone, could be reached from the
 * internet.
 *
 * The question a push callback asks: Google and Microsoft call the address
 * from outside, so what this network resolves it to says nothing. That is the
 * difference from {@see PrivateNetwork}, which resolves the name because it
 * asks where a request of OURS would end up. An install behind a reverse proxy
 * often resolves its own public name to a private address (split DNS), and
 * must not lose push over it.
 *
 * Only what can never be public is refused here. `.ts.net` is deliberately not
 * in the list: a Tailscale name is private until Funnel publishes it, and the
 * spelling is the same either way. What a provider then cannot resolve is
 * remembered by PushCallbackUrl::noteRefusal().
 */
final class PublicHostName
{
    /**
     * Endings that are reserved for, or only ever used on, private networks.
     *
     * @var list<string>
     */
    private const array PRIVATE_ENDINGS = ['.localhost', '.internal', '.local', '.lan', '.home.arpa'];

    /** Carrier-grade NAT, which Tailscale hands its addresses out of; IpUtils does not list it. */
    private const string SHARED_ADDRESS_SPACE = '100.64.0.0/10';

    public static function isPossible(string $host): bool
    {
        $bare = strtolower(rtrim(trim($host, '[]'), '.'));

        if (false !== filter_var($bare, FILTER_VALIDATE_IP)) {
            return false === IpUtils::isPrivateIp($bare)
                && false === IpUtils::checkIp($bare, self::SHARED_ADDRESS_SPACE);
        }

        // A name without a dot is a container or a machine on this network;
        // `localhost` is one of them.
        if (false === str_contains($bare, '.')) {
            return false;
        }

        foreach (self::PRIVATE_ENDINGS as $ending) {
            if (true === str_ends_with($bare, $ending)) {
                return false;
            }
        }

        return true;
    }
}

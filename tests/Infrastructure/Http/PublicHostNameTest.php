<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Http;

use App\Infrastructure\Http\PublicHostName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which hosts a provider could never call back, by their spelling alone (#1262).
 */
final class PublicHostNameTest extends TestCase
{
    #[DataProvider('privateHosts')]
    public function testAHostThatOnlyExistsOnAPrivateNetworkIsRefused(string $host): void
    {
        self::assertFalse(PublicHostName::isPossible($host));
    }

    #[DataProvider('publicHosts')]
    public function testAHostThatMayBePublicIsNot(string $host): void
    {
        self::assertTrue(PublicHostName::isPossible($host));
    }

    /** @return iterable<string, array{string}> */
    public static function privateHosts(): iterable
    {
        yield 'loopback name' => ['localhost'];
        yield 'loopback subdomain' => ['mail.localhost'];
        yield 'loopback address' => ['127.0.0.1'];
        yield 'loopback address, IPv6' => ['[::1]'];
        yield 'private address' => ['10.0.0.5'];
        yield 'home router range' => ['192.168.1.20'];
        yield 'link-local address' => ['169.254.10.1'];
        yield 'Tailscale address' => ['100.101.102.103'];
        yield 'unique local IPv6' => ['[fd7a:115c:a1e0::1]'];
        yield 'container name' => ['mail'];
        yield 'internal' => ['mail.internal'];
        yield 'mDNS' => ['mail.local'];
        yield 'router name' => ['mail.lan'];
        yield 'home.arpa' => ['mail.home.arpa'];
        yield 'capitals and a trailing dot' => ['Mail.LOCAL.'];
        yield 'nothing' => [''];
    }

    /** @return iterable<string, array{string}> */
    public static function publicHosts(): iterable
    {
        yield 'a domain' => ['mail.example.com'];
        yield 'a private ending that is not the ending' => ['mail.local.example.com'];
        yield 'an ending without its dot' => ['mylan.example'];
        yield 'a public address' => ['93.184.216.34'];
        yield 'an address just outside the shared range' => ['100.128.0.1'];
        yield 'a public IPv6 address' => ['[2606:4700::1111]'];
        yield 'a Tailscale name, which Funnel can publish' => ['mail.example.ts.net'];
    }
}

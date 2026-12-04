<?php

declare(strict_types=1);

namespace App\Tests\Service\Mail;

use App\Service\Mail\ImageProxySigner;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The proxy URL hands back the exact remote URL it signed, through the real
 * router. Image CDNs put an encoded URL inside their own path, and the router
 * used to turn its `%2F` into `/`: the proxy then saw a different URL, the
 * signature failed and every such image was a blank placeholder.
 */
final class ImageProxySignerTest extends KernelTestCase
{
    public function testARemoteUrlWithAnEncodedSlashComesBackUnchanged(): void
    {
        $signer = static::getContainer()->get(ImageProxySigner::class);
        $remote = 'https://cdn.example/fetch/$w_36/https%3A%2F%2Fimages.example%2Fphoto.png%3Fv%3D2';

        parse_str((string) parse_url($signer->proxyUrl($remote), PHP_URL_QUERY), $query);

        self::assertSame($remote, $query['u'] ?? null);
        self::assertTrue($signer->isValid($remote, (string) ($query['s'] ?? '')));
    }
}

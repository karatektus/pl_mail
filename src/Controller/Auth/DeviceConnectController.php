<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Controller\ChecksCsrf;
use App\Entity\User\User;
use App\Service\Setup\PublicUrlSetting;
use App\Service\User\DevicePairingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\UX\Turbo\TurboBundle;

/**
 * Signing a device in through the browser (#950).
 *
 * The app opens a browser tab at `/device/connect?name=…&challenge=…`. The
 * page is behind the ordinary login, so the person signs in however they sign
 * in on the web — password, two-factor, single sign-on, an SSO gateway in
 * front of the whole site — and is then asked whether to connect that device.
 * Confirming mints a pairing code, exactly as Settings → App passwords does
 * for a QR code, and sends the browser to the `plmail://pair` link the app
 * already opens. The app redeems the code at `/device/pair` and ends up with
 * an ordinary app password: no new kind of credential, and nothing from the
 * identity provider ever reaches the app.
 *
 * The challenge is what makes handing a code to a custom scheme safe; see
 * DevicePairingService::issue(). It is required: every caller of this page is
 * an app that made one.
 *
 * Confirming is a POST with a CSRF token, so a link alone can never mint a
 * code: the person has to press the button on this server's page.
 */
final class DeviceConnectController extends AbstractController
{
    use ChecksCsrf;

    /** As long as the app-password name a device may send to /device/pair. */
    private const int NAME_LENGTH = 100;

    public function __construct(
        private readonly DevicePairingService $pairing,
        private readonly PublicUrlSetting $publicUrl,
    ) {
    }

    #[Route('/device/connect', name: 'app_device_connect', methods: ['GET'])]
    public function ask(Request $request, #[CurrentUser] User $user): Response
    {
        $challenge = $request->query->getString('challenge');

        if (false === DevicePairingService::isChallenge($challenge)) {
            return $this->render('device_connect/invalid.html.twig', [], new Response(status: Response::HTTP_BAD_REQUEST));
        }

        return $this->render('device_connect/ask.html.twig', [
            'name' => self::name($request->query->getString('name')),
            'challenge' => $challenge,
            'email' => $user->email,
        ]);
    }

    #[Route('/device/connect', name: 'app_device_connect_confirm', methods: ['POST'])]
    public function confirm(Request $request, #[CurrentUser] User $user): Response
    {
        $this->assertCsrf($request, 'device-connect');

        $challenge = $request->request->getString('challenge');

        if (false === DevicePairingService::isChallenge($challenge)) {
            return $this->render('device_connect/invalid.html.twig', [], new Response(status: Response::HTTP_BAD_REQUEST));
        }

        // The keyring for the new device, sealed in this browser when it has
        // it open, as the settings page does (settings--device-keys).
        $keys = $request->request->getString('keys');
        $keys = '' !== $keys ? $keys : null;

        ['code' => $code] = $this->pairing->issue($user, $keys, $challenge);

        $uri = $this->pairing->pairingUri(
            $this->publicUrl->forDevices($request->getSchemeAndHttpHost()),
            $code,
        );

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            // With keys, the transfer key only this browser holds goes into
            // the link's fragment, so the page finishes the link itself
            // (device--handoff). Without, it just follows it.
            return $this->render('device_connect/_handoff.stream.html.twig', [
                'uri' => $uri,
                'withKeys' => null !== $keys,
            ]);
        }

        // Without JavaScript: straight on to the app. No keys can have been
        // sealed without it.
        return new RedirectResponse($uri, Response::HTTP_SEE_OTHER);
    }

    private static function name(string $name): ?string
    {
        $name = trim($name);

        return '' === $name ? null : mb_substr($name, 0, self::NAME_LENGTH);
    }
}

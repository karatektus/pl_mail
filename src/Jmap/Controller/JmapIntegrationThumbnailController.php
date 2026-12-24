<?php

declare(strict_types=1);

namespace App\Jmap\Controller;

use App\Domain\Enum\Integration\Capability;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Helper\InlineDisposition;
use App\Entity\User\User;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Integration\IntegrationFilePicker;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * A file's preview in a connection, for a client's "Attach from…" picker
 * (#943, pl_mail_android#182). The session's `thumbnailUrl` names it.
 *
 * The web picker's FilePickerController::thumbnail(), behind the JMAP
 * credential instead of the browser session: the service keeps its previews
 * behind the connection's own credential, which never leaves the server.
 *
 * Two differences from the web's, both because the client is an app rather
 * than an <img>:
 *
 * - **No preview is a 404**, not the web's placeholder SVG. The web answers a
 *   placeholder because every 404 was a red line in the browser console; an
 *   app draws its own icon for the file, which says more than a grey square.
 * - Only an image type the web would show inline is passed on (InlineDisposition),
 *   for the same reason as there: the type comes from the service, and a file
 *   someone dropped in a shared folder chooses it.
 */
#[AsController]
#[RequiresFeature(PolicyKey::Integrations)]
final class JmapIntegrationThumbnailController
{
    public function __construct(
        private readonly IntegrationRepository $integrations,
        private readonly IntegrationFilePicker $picker,
    ) {
    }

    #[Route('/jmap/integrations/{integrationId}/thumbnail', name: 'jmap_integration_thumbnail', methods: ['GET'])]
    public function thumbnail(string $integrationId, Request $request, #[CurrentUser] User $user): Response
    {
        $fileId = (string) $request->query->get('file', '');

        $integration = 1 === preg_match('/^[1-9][0-9]*$/', $integrationId)
            ? $this->integrations->findOneForUser($user, (int) $integrationId)
            : null;

        if (null === $integration
            || false === $integration->isActive
            || false === $integration->supports(Capability::Thumbnail)
            || '' === $fileId
        ) {
            throw new NotFoundHttpException();
        }

        $preview = $this->picker->preview($integration, $fileId);

        if (null === $preview || false === InlineDisposition::allows($preview->mime)) {
            throw new NotFoundHttpException();
        }

        $response = new Response($preview->contents, Response::HTTP_OK, [
            'Content-Type'            => $preview->mime,
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => InlineDisposition::SANDBOX_CSP,
        ]);
        // The bytes belong to one user. An hour, as on the web: a photo's
        // preview does not change, and a picker scrolled back and forth
        // should not ask the service again for every tile.
        $response->setPrivate();
        $response->setMaxAge(3600);

        return $response;
    }
}

<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Helper\CustomCss;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Custom CSS (#1304): saving it, and serving it.
 *
 * Served as a stylesheet rather than written into the page: a file has no
 * `</style>` to end early, it falls under `style-src 'self'`, and the browser
 * keeps it until it changes.
 */
#[Route('/settings/custom-css', name: 'app_custom_css_')]
#[IsGranted('ROLE_USER')]
final class CustomCssController extends AbstractController
{
    use ChecksCsrf;

    #[Route('/save', name: 'save', methods: ['POST'])]
    public function save(Request $request, EntityManagerInterface $entityManager, TranslatorInterface $translator): JsonResponse
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        $given   = $request->toArray()['css'] ?? '';
        $css     = CustomCss::normalise(true === is_string($given) ? $given : '');
        $problem = CustomCss::problem($css);

        if (null !== $problem) {
            return $this->json(['ok' => false, 'error' => $translator->trans($problem)], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->appearance->customCss = $css;
        $entityManager->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * The reader's own, whatever version the address names: a page still open
     * from before a save should get the CSS there is rather than none. Only
     * the address that names the current one is kept.
     */
    #[Route('/{version}.css', name: 'show', requirements: ['version' => '[0-9a-f]{12}'], methods: ['GET'])]
    public function show(string $version): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $response = new Response((string) $user->appearance->customCss, Response::HTTP_OK, [
            'Content-Type'           => 'text/css; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => $version === $user->appearance->customCssVersion()
                ? 'private, max-age=31536000, immutable'
                : 'private, no-store',
        ]);

        // Without it Symfony makes any answer that read the session uncacheable.
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}

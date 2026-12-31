<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\ChecksCsrf;
use App\Domain\Helper\CustomCss;
use App\Entity\User\User;
use App\Repository\System\DefaultLook\DefaultLookRepository;
use App\Service\Appearance\DefaultLooks;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin → Default look: what new accounts start with (#1304).
 *
 * The administrator does not configure a look here. They have one, made in
 * their own Settings with a live preview; the button copies it. Only the CSS
 * can be edited in place, because correcting one line of it after an update
 * should not mean wearing it first.
 */
#[Route('/admin/default-look', name: 'app_admin_default_look_')]
#[IsGranted('ROLE_ADMIN')]
final class DefaultLookController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly DefaultLookRepository  $looks,
        private readonly DefaultLooks           $defaults,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'settings', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        $saved = null;
        $error = null;
        $typed = null;

        if (true === $request->isMethod('POST')) {
            $this->assertCsrf($request, 'admin-default-look');

            /** @var User $user */
            $user  = $this->getUser();
            $saved = $request->request->getString('action');

            match ($saved) {
                'mine'   => $this->defaults->takeFrom($user),
                'forget' => $this->defaults->forget(),
                'css'    => [$error, $typed] = $this->saveCss($request->request->getString('css')),
                default  => throw $this->createNotFoundException(),
            };
        }

        $look = $this->looks->current();

        return $this->render('admin/default_look/_frame.html.twig', [
            'look'  => $look,
            'css'   => $typed ?? $look?->customCss,
            'saved' => null === $error ? $saved : null,
            'error' => $error,
        ], new Response(status: null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** @return array{?string, ?string} what was wrong with it, and then the text to show again */
    private function saveCss(string $typed): array
    {
        $css     = CustomCss::normalise($typed);
        $problem = CustomCss::problem($css);

        if (null !== $problem) {
            return [$problem, $typed];
        }

        $look            = $this->looks->currentOrNew();
        $look->customCss = $css;

        $this->entityManager->persist($look);
        $this->entityManager->flush();

        return [null, null];
    }
}

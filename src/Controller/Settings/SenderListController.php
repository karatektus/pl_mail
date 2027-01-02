<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Remembers whether a sender list on the settings page was left open, as
 * AdminPanelController does for the admin panels.
 */
#[IsGranted('ROLE_USER')]
final class SenderListController extends AbstractController
{
    use ChecksCsrf;

    #[Route('/settings/sender-list', name: 'app_settings_sender_list_toggle', methods: ['POST'])]
    public function toggle(Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->assertCsrf($request, 'settings-sender-list');

        $payload   = $request->toArray();
        $list      = SenderExceptionPurpose::tryFrom((string) ($payload['key'] ?? ''));
        $collapsed = $payload['collapsed'] ?? null;

        if (null === $list || false === is_bool($collapsed)) {
            return $this->json(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        /** @var User $user */
        $user = $this->getUser();

        $user->setSenderListExpanded($list, false === $collapsed);
        $em->flush();

        return $this->json(['ok' => true]);
    }
}

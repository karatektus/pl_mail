<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings → Reading & writing → Reading → Reactions (#1151): whether this
 * person sends reactions. Off by default, and off hides every way to send one
 * (User::SETTING_SEND_REACTIONS). The apps write the same switch through the
 * settings catalogue (UserBackend's `sendReactions`).
 */
#[IsGranted('ROLE_USER')]
final class ReactionSettingsController extends AbstractController
{
    use ChecksCsrf;

    #[Route('/settings/reactions', name: 'app_settings_reactions_update', methods: ['POST'])]
    public function update(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-reactions');

        // Read only when posted, like every control on the settings pages.
        if (true === $request->request->has('sendReactions')) {
            $user->sendReactions = '1' === (string) $request->request->get('sendReactions');
        }

        $em->flush();

        return $this->redirectToRoute('app_settings_page', ['page' => 'reading']);
    }
}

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
 * Settings → Reading & writing → Reading: which way round an open
 * conversation is drawn (#976) — oldest first or newest first.
 *
 * mail/_thread_content.html.twig is what reads the setting, and the compose
 * streams that put a sent reply into the conversation; this controller only
 * records it.
 */
#[IsGranted('ROLE_USER')]
final class ConversationOrderSettingsController extends AbstractController
{
    use ChecksCsrf;

    #[Route('/settings/conversation-order', name: 'app_settings_conversation_order_update', methods: ['POST'])]
    public function update(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-conversation-order');

        // Read only when posted, like every control on the settings pages: a
        // form that did not mention the choice must not move it.
        $user->conversationNewestFirst = match ($request->request->getString('order')) {
            'newest' => true,
            'oldest' => false,
            default  => $user->conversationNewestFirst,
        };

        $em->flush();

        return $this->redirect(
            $this->generateUrl('app_settings_page', ['page' => 'reading']) . '#card-conversation-order',
            Response::HTTP_SEE_OTHER,
        );
    }
}

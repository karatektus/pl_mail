<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\DTO\Mail\StartMailbox;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings → Inbox → Inboxes → Open on: where plMail opens (#1403).
 *
 * Records the choice and nothing else. Only its spelling is checked here
 * (StartMailbox::parse); whether the place still exists is asked each time
 * plMail opens, by StartMailboxResolver, because an inbox or a label can go
 * away after it was chosen. A value that is not a place at all is refused,
 * as Preferences/set refuses it for the apps.
 */
#[IsGranted('ROLE_USER')]
final class StartMailboxController extends AbstractController
{
    use ChecksCsrf;

    #[Route('/settings/start-mailbox', name: 'app_settings_start_mailbox_update', methods: ['POST'])]
    public function update(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-start-mailbox');

        $place = StartMailbox::parse((string) $request->request->get('startMailbox', ''));

        if (null === $place) {
            throw $this->createAccessDeniedException('Not a place plMail can open on.');
        }

        $user->startMailbox = $place;
        $em->flush();

        return $this->redirect($this->generateUrl('app_settings_page', ['page' => 'inboxes']) . '#card-start-mailbox');
    }
}

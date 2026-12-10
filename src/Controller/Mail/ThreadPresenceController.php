<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Mail\PresenceState;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\ConversationPresence;
use App\Service\Mail\MailboxAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The beat of an open shared-mailbox conversation (#1052): `reading`,
 * `replying`, or `left` when the browser moves on. Answers 204 either way;
 * a mailbox no longer shared records nothing.
 */
final class ThreadPresenceController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly ConversationPresence $presence,
        private readonly MailboxAccess        $access,
    ) {
    }

    #[Route('/mail/thread/{id}/presence', name: 'app_thread_presence', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function beat(Request $request, MessageThread $thread): Response
    {
        $this->assertCsrf($request, 'ajax');

        $account = $thread->account ?? throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $account);

        $user = $this->getUser();

        if (!$user instanceof User || false === $this->access->isSharedFor($user, $account)) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        $body  = json_decode($request->getContent(), true);
        $state = is_array($body) && is_string($body['state'] ?? null) ? $body['state'] : (string) $request->request->get('state');

        if ('left' === $state) {
            $this->presence->leave($user, $thread);
        } else {
            $this->presence->beat($user, $thread, PresenceState::tryFrom($state) ?? PresenceState::Reading);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}

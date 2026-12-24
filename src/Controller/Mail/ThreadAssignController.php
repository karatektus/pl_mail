<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\MailboxActivityLog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Giving a shared mailbox's conversation to somebody (#1051, step 2 of #980).
 *
 * Anybody who may send from the mailbox chooses, from the owner and the
 * members who may send from it, or nobody. Only on a mailbox that is shared:
 * on somebody's own there is nobody else to give it to. Logged in the
 * mailbox's activity.
 *
 * Answered with Turbo Streams that redraw the toolbar's menu, the warning in
 * the conversation and the conversation's row in the list.
 */
final class ThreadAssignController extends AbstractController
{
    public function __construct(
        private readonly MailboxAccess          $access,
        private readonly UserRepository         $users,
        private readonly MailboxActivityLog     $activity,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/mail/thread/{id}/assign', name: 'app_thread_assign', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function assign(Request $request, MessageThread $thread): Response
    {
        $account = $thread->account ?? throw $this->createNotFoundException();

        if (false === $this->isCsrfTokenValid('thread-assign-' . $thread->id, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->denyAccessUnlessGranted(MailboxVoter::SEND, $account);

        if (false === $this->access->isSharedFor($this->getUser(), $account)) {
            throw $this->createNotFoundException('Only a shared mailbox\'s conversations are assigned.');
        }

        $id       = trim((string) $request->request->get('assignee'));
        $assignee = null;

        if ('' !== $id) {
            $assignee = ctype_digit($id) ? $this->users->find((int) $id) : null;

            if (!$assignee instanceof User || null !== $assignee->deletedAt || false === $this->access->mayBeAssigned($assignee, $account)) {
                return new Response('Only somebody who may send from the mailbox can be given it.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $previous = $thread->assignee;

        if ($previous?->id !== $assignee?->id) {
            $thread->assignee = $assignee;
            $this->activity->assignment($thread, $assignee, $previous);
            $this->em->flush();
        }

        if (false === in_array('text/vnd.turbo-stream.html', $request->getAcceptableContentTypes(), true)) {
            return $this->redirectToRoute('app_mail_thread', ['id' => $thread->id]);
        }

        return $this->render('mail/_thread_assignee.stream.html.twig', ['thread' => $thread], new Response(headers: ['Content-Type' => 'text/vnd.turbo-stream.html']));
    }
}

<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Domain\Exception\ReactionRefused;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\Reaction\ReactionSender;
use App\Service\Mail\UndoSendWindow;
use App\Twig\ReactionExtension;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Reacting to a message from the conversation view (#1151).
 *
 * Answers with the message's chips redrawn, the new one among them: the
 * reaction is a row of the conversation the moment ReactionSender returns,
 * and the send follows on the queue after the hold. And with a toast whose
 * Undo takes it back while it is held (#1155) — see ReactionUndoController.
 */
#[Route('/message/{id}/react', name: 'app_message_react', requirements: ['id' => '\d+'], methods: ['POST'])]
#[IsGranted('IS_AUTHENTICATED')]
class ReactionController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    public function __construct(
        private readonly ReactionSender    $reactions,
        private readonly ReactionExtension $drawn,
        private readonly UndoSendWindow    $undoSend,
    ) {}

    public function __invoke(Request $request, Message $message): Response
    {
        $this->assertCsrf($request, 'ajax');

        $this->denyAccessUnlessGranted(MailboxVoter::READ, $message->account);
        $this->denyAccessUnlessGranted(MailboxVoter::SEND, $message->account);

        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $body  = json_decode($request->getContent(), true);
        $emoji = is_array($body) && is_string($body['emoji'] ?? null) ? $body['emoji'] : '';

        try {
            $reaction = $this->reactions->react($user, $message, $emoji);
        } catch (InvalidArgumentException) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        } catch (ReactionRefused) {
            // The button is only drawn where this would not happen; a stale
            // page — the setting switched off in another tab, a twentieth
            // reaction from a second window — is what reaches here.
            return new Response('', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // The conversation changed under the memo the page's own render
        // would otherwise reuse.
        $this->drawn->forget();

        // The Undo lasts the person's cancel window (#1228). With undo send
        // Off there is none to offer, and the toast is a plain one of the
        // usual length rather than an Undo that could only ever fail.
        $cancelWindow = $this->undoSend->cancelMs($user);

        return $this->renderTurboStream('mail/reaction/_reactions.stream.html.twig', [
            'message' => $message,
            'toast'   => [
                'message' => 'reactions.sent',
                'type'    => 'success',
                'extra'   => 0 === $cancelWindow ? [] : [
                    'undo_url'   => $this->generateUrl('app_message_unreact', ['id' => $reaction->id]),
                    'hide_after' => $cancelWindow,
                    // The send queue does not wait for a hovering pointer.
                    'pausable'   => false,
                ],
            ],
        ]);
    }
}

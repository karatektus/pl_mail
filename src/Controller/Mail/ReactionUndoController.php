<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\Reaction\ReactionSender;
use App\Twig\ReactionExtension;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The Undo in the toast after a reaction (#1155): takes it back while the send
 * queue still holds it.
 *
 * `{id}` is the reaction's own message, which the toast was given by
 * ReactionController. Answers with the chips of the message it was drawn on
 * redrawn and a toast saying which it was: taken back, or too late — a
 * reaction that has left is a mail in everybody's inbox, and the chip stays.
 */
#[Route('/message/{id}/unreact', name: 'app_message_unreact', requirements: ['id' => '\d+'], methods: ['POST'])]
#[IsGranted('IS_AUTHENTICATED')]
class ReactionUndoController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    public function __construct(
        private readonly ReactionSender    $reactions,
        private readonly ReactionExtension $drawn,
    ) {}

    public function __invoke(Request $request, Message $reaction): Response
    {
        $this->assertCsrf($request, 'ajax');

        $this->denyAccessUnlessGranted(MailboxVoter::SEND, $reaction->account);

        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        // Read before the undo, which erases the row it is found from.
        $target = $this->reactions->targetOf($reaction);

        try {
            $undone = $this->reactions->undo($user, $reaction);
        } catch (InvalidArgumentException) {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        $this->drawn->forget();

        $toast = true === $undone
            ? ['message' => 'reactions.undone', 'type' => 'success']
            : ['message' => 'reactions.too_late', 'type' => 'warning'];

        return $this->renderTurboStream('mail/reaction/_reactions.stream.html.twig', [
            'message' => $target,
            'toast'   => $toast,
        ]);
    }
}

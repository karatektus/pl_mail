<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Entity\Mail\Message;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\MessageDisplayChoice\MessageDisplayChoiceRepository;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use App\Security\Voter\MailboxVoter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Show as sent" above a message on a dark reading pane, and the menu beside
 * it: "Always show … as sent" and its way back (SenderExceptionPurpose::AsSent).
 * The address and the domain come off the message, never off the request, so a
 * button can only ever name the sender being read. Each of the menu's answers
 * with the body redrawn, which the frame then starts as sent or not; it also
 * forgets what was chosen for this one message, so the button that was pressed
 * last is the one that shows.
 *
 * Everything here is the reader's own, so Read is enough: a member of a shared
 * mailbox chooses for themselves and changes nothing for the others.
 */
#[IsGranted('ROLE_USER')]
final class ShownAsSentController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    public function __construct(
        private readonly SenderExceptionRepository $exceptions,
        private readonly MessageDisplayChoiceRepository $choices,
    ) {}

    /**
     * "Show as sent" or "Show dark" on one message, kept for that message and
     * this reader, whatever the sender's list says. The frame has already
     * turned by the time this lands, so the answer is empty.
     */
    #[Route('/mail/as-sent/message/{id}', name: 'app_mail_as_sent_message', methods: ['POST'])]
    public function message(Request $request, Message $message): Response
    {
        $user = $this->reader($message);
        $this->assertCsrf($request, 'ajax');

        $this->choices->keepAsSent($user, $message, '1' === (string) $request->request->get('on'));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/mail/as-sent/remember/{id}', name: 'app_mail_as_sent_remember', methods: ['POST'])]
    public function remember(Request $request, Message $message): Response
    {
        $user = $this->reader($message);
        $this->assertCsrf($request, 'as-sent-remember' . $message->id);

        $this->exceptions->trust($user, SenderExceptionPurpose::AsSent, $message->fromAddress);
        $this->choices->keepAsSent($user, $message, null);

        return $this->redrawn($message);
    }

    #[Route('/mail/as-sent/remember-domain/{id}', name: 'app_mail_as_sent_remember_domain', methods: ['POST'])]
    public function rememberDomain(Request $request, Message $message): Response
    {
        $user = $this->reader($message);
        $this->assertCsrf($request, 'as-sent-remember-domain' . $message->id);

        $this->exceptions->trustDomain($user, SenderExceptionPurpose::AsSent, $message->fromAddress);
        $this->choices->keepAsSent($user, $message, null);

        return $this->redrawn($message);
    }

    #[Route('/mail/as-sent/forget/{id}', name: 'app_mail_as_sent_forget', methods: ['POST'])]
    public function forget(Request $request, Message $message): Response
    {
        $user = $this->reader($message);
        $this->assertCsrf($request, 'as-sent-forget' . $message->id);

        $this->exceptions->distrust($user, SenderExceptionPurpose::AsSent, $message->fromAddress);
        $this->choices->keepAsSent($user, $message, null);

        return $this->redrawn($message);
    }

    private function redrawn(Message $message): Response
    {
        return $this->renderTurboStream('mail/_message_body.stream.html.twig', [
            'message' => $message,
        ]);
    }

    private function reader(Message $message): User
    {
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $message);

        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}

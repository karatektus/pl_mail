<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Entity\Mail\Message;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use App\Security\Voter\OwnershipVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Always show images from this sender."
 *
 * The other half of the bar — plain "Show images" — never reaches the server.
 * It cannot: the blocked body already carries every proxy URL it would need, so
 * unblocking one message is a message posted into the reading frame and nothing
 * more. Only the DURABLE choice is a request, because only the durable choice
 * is a change to anything.
 *
 * Which is also why these two carry a CSRF token and the other half needs
 * none: trusting a sender is a durable, per-user decision about whose images
 * load without asking, and a cross-site POST that made it silently would turn
 * every later message from that sender into a tracking pixel the reader had
 * never agreed to. Per-message ids, so a token minted for one message cannot
 * answer another's bar.
 */
#[IsGranted('ROLE_USER')]
final class RemoteImageController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    public function __construct(
        private readonly SenderExceptionRepository $trustedSenders,
        private readonly EntityManagerInterface    $em,
    ) {}

    /**
     * "Show images" on one message, kept for that message. The images are
     * already in the frame by the time this lands (the button posts into it
     * first), so there is nothing to draw: the answer is empty.
     */
    #[Route('/mail/images/keep/{id}', name: 'app_mail_images_keep', methods: ['POST'])]
    public function keep(Request $request, Message $message): Response
    {
        $this->assertOwned($message);
        $this->assertCsrf($request, 'ajax');

        $message->imagesShown = true;
        $this->em->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** "Hide them again" under a message whose images were kept for it. */
    #[Route('/mail/images/unkeep/{id}', name: 'app_mail_images_unkeep', methods: ['POST'])]
    public function unkeep(Request $request, Message $message): Response
    {
        $this->assertOwned($message);
        $this->assertCsrf($request, 'images-unkeep' . $message->id);

        $message->imagesShown = false;
        $this->em->flush();

        return $this->renderTurboStream('mail/_message_body.stream.html.twig', [
            'message' => $message,
        ]);
    }

    #[Route('/mail/images/trust/{id}', name: 'app_mail_images_trust', methods: ['POST'])]
    public function trust(Request $request, Message $message): Response
    {
        $user = $this->assertOwned($message);
        $this->assertCsrf($request, 'images-trust' . $message->id);

        $this->trustedSenders->trust($user, SenderExceptionPurpose::Images, $message->fromAddress);

        return $this->renderTurboStream('mail/_message_body.stream.html.twig', [
            'message' => $message,
        ]);
    }

    /**
     * The sender's whole domain (#807), for senders whose address changes with
     * every mail. The domain comes off the message, never off the request, so
     * this can only ever trust the domain the reader is looking at.
     */
    #[Route('/mail/images/trust-domain/{id}', name: 'app_mail_images_trust_domain', methods: ['POST'])]
    public function trustDomain(Request $request, Message $message): Response
    {
        $user = $this->assertOwned($message);
        $this->assertCsrf($request, 'images-trust-domain' . $message->id);

        $this->trustedSenders->trustDomain($user, SenderExceptionPurpose::Images, $message->fromAddress);

        return $this->renderTurboStream('mail/_message_body.stream.html.twig', [
            'message' => $message,
        ]);
    }

    #[Route('/mail/images/distrust/{id}', name: 'app_mail_images_distrust', methods: ['POST'])]
    public function distrust(Request $request, Message $message): Response
    {
        $user = $this->assertOwned($message);
        $this->assertCsrf($request, 'images-distrust' . $message->id);

        $this->trustedSenders->distrust($user, SenderExceptionPurpose::Images, $message->fromAddress);

        return $this->renderTurboStream('mail/_message_body.stream.html.twig', [
            'message' => $message,
        ]);
    }

    /**
     * Authorises, and hands back the user the caller needs anyway.
     *
     * The comparison is the voter's now; what is left is the narrowing. The
     * voter has already refused anything but a User on an owned subject, so by
     * the time getUser() is read here it cannot be null — the instanceof is for
     * the type checker and for the day somebody calls this without the line
     * above it.
     */
    private function assertOwned(Message $message): User
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $message);

        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}

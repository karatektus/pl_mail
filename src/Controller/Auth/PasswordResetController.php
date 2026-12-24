<?php

declare(strict_types=1);

namespace App\Controller\Auth;

use App\Domain\Enum\User\UserTokenPurpose;
use App\Form\User\PasswordForgotType;
use App\Form\User\RequiredPasswordType;
use App\Infrastructure\Messaging\Message\SendPasswordResetMessage;
use App\Repository\User\User\UserRepository;
use App\Service\Oidc\OidcSettings;
use App\Service\System\SystemMail\SystemMailer;
use App\Service\User\PasswordChanger;
use App\Service\User\SignInLinks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Forgot password?" and the page a one-time link opens (#97).
 *
 * ── Asking ───────────────────────────────────────────────────────────────────
 * Only while there is a system mail sender and passwords sign in at all;
 * otherwise the page does not exist and the sign-in page does not link to it. Whatever address is typed,
 * the answer is the same page, and the mail is sent from a worker so the time
 * it takes says nothing either. Throttled per address and per IP; over a limit
 * the answer is still the same, and nothing is sent.
 *
 * ── Choosing ─────────────────────────────────────────────────────────────────
 * The link's page is the required-password form: the new password is
 * stretched in the browser. It is set without the old one, so the person's
 * keys are locked, as `app:user:password` locks them, and two-step
 * verification still asks at the next sign-in. Every link the person has ends,
 * and so does every device that kept them signed in.
 */
final class PasswordResetController extends AbstractController
{
    public function __construct(
        private readonly SystemMailer                $mailer,
        private readonly SignInLinks                 $links,
        private readonly PasswordChanger             $passwords,
        private readonly UserRepository              $users,
        private readonly OidcSettings                $oidc,
        private readonly MessageBusInterface         $bus,
        #[Target('password_reset_address')]
        private readonly RateLimiterFactoryInterface $passwordResetAddressLimiter,
        #[Target('password_reset_ip')]
        private readonly RateLimiterFactoryInterface $passwordResetIpLimiter,
        private readonly TranslatorInterface         $translator,
    ) {
    }

    #[Route('/password/forgot', name: 'app_password_forgot', methods: ['GET', 'POST'])]
    public function forgot(Request $request): Response
    {
        if (false === $this->mailer->isConfigured() || false === $this->oidc->current()->allowsPasswordLogin()) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(PasswordForgotType::class, null, [
            'action' => $this->generateUrl('app_password_forgot'),
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            $email = mb_strtolower(trim((string) $form->get('email')->getData()));

            $byIp      = $this->passwordResetIpLimiter->create(hash('sha256', (string) $request->getClientIp()))->consume();
            $byAddress = $this->passwordResetAddressLimiter->create(hash('sha256', $email))->consume();

            if (true === $byIp->isAccepted() && true === $byAddress->isAccepted()) {
                $found = $this->users->findUndeletedByEmailIgnoringCase($email);

                if (1 === count($found) && null === $found[0]->deactivatedAt) {
                    $this->bus->dispatch(new SendPasswordResetMessage((int) $found[0]->id));
                }
            }

            return $this->render('security/password_forgot_sent.html.twig', ['email' => $email]);
        }

        return $this->render('security/password_forgot.html.twig', ['form' => $form]);
    }

    #[Route('/password/set/{token}', name: 'app_password_set', methods: ['GET', 'POST'], requirements: ['token' => '[A-Za-z0-9_-]{1,128}'])]
    public function set(Request $request, string $token): Response
    {
        $link = $this->links->find($token);

        if (null === $link) {
            return $this->render('security/password_link_invalid.html.twig', [
                'canAsk' => $this->mailer->isConfigured(),
            ], new Response(null, Response::HTTP_GONE));
        }

        $user = $link->usr;

        $form = $this->createForm(RequiredPasswordType::class, null, [
            'action' => $this->generateUrl('app_password_set', ['token' => $token]),
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            // Null: keys wrapped under a password nobody here knows are locked,
            // as RequiredPasswordController explains.
            $this->passwords->applyFromForm($user, $form->get('new'), null);
            $this->links->finish($user);

            $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, (string) $user->email);
            $this->addFlash('success', $this->translator->trans('password_reset.set.done'));

            return $this->redirectToRoute('app_login');
        }

        return $this->render('security/password_set.html.twig', [
            'form'       => $form,
            'invitation' => UserTokenPurpose::Invitation === $link->purpose,
            'email'      => $user->email,
        ]);
    }
}

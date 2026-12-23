<?php

declare(strict_types=1);

namespace App\Controller\Demo;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Entity\Demo\DemoVisit;
use App\Entity\User\User;
use App\Repository\Demo\DemoVisit\DemoVisitRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Security\LoginFormAuthenticator;
use App\Service\Demo\DemoInbox;
use App\Service\Demo\DemoMode;
use App\Service\Demo\DemoProvisioner;
use App\Service\Demo\DemoScenarios;
use App\Service\Demo\DemoVisitorFingerprint;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The two things a demo visitor can do that a normal user cannot: be handed an
 * account, and make mail arrive.
 *
 * Both 404 when demo mode is off, rather than redirecting or forbidding. A
 * redirect confirms the endpoint exists and is merely closed — the same
 * reasoning as InstallGuard, and it matters more here: /demo mints a logged-in
 * user without asking anyone for credentials, so on a normal install it must be
 * as if the route had never been routed.
 */
final class DemoController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    public function __construct(
        private readonly DemoMode                    $demoMode,
        private readonly DemoProvisioner             $provisioner,
        private readonly DemoInbox                   $inbox,
        private readonly DemoScenarios               $scenarios,
        private readonly DemoVisitorFingerprint      $fingerprint,
        private readonly AccountRepository           $accounts,
        private readonly EntityManagerInterface      $entityManager,
        #[Target('demo_provision')]
        private readonly RateLimiterFactoryInterface $demoProvisionLimiter,
        #[Autowire('%app.demo_impressum_name%')]
        private readonly string                      $impressumName,
        #[Autowire('%app.demo_impressum_address%')]
        private readonly string                      $impressumAddress,
        #[Autowire('%app.demo_impressum_email%')]
        private readonly string                      $impressumEmail,
        #[Autowire('%app.demo_privacy_host%')]
        private readonly string                      $privacyHost,
    ) {
    }

    /**
     * Start a demo: provision a visitor and drop them in their inbox.
     *
     * A GET that creates rows, which is normally the wrong shape. It is the
     * right one here because this is the link people arrive on — from the
     * README, from a chat message, from a talk — and a landing page whose only
     * content is a button that says "really?" is a worse first impression than
     * the inbox itself. Nothing it creates belongs to anyone, nothing it
     * destroys existed, and the rate limiter bounds the volume.
     *
     * Somebody who already has a session keeps it. Otherwise every reload
     * would abandon the mailbox they had been reading and hand them a fresh
     * one, which on a demo reads as the app losing their mail.
     */
    #[Route('/demo', name: 'app_demo_start', methods: ['GET'])]
    public function start(Request $request, Security $security): Response
    {
        $this->assertDemoMode();

        if (null !== $security->getUser()) {
            return $this->redirectToRoute('app_default_index');
        }

        $limiter = $this->demoProvisionLimiter->create($request->getClientIp() ?? 'unknown');

        // Consumed before the work, not after: a limiter checked once the rows
        // are written is a limiter that only reports the flood it allowed.
        if (false === $limiter->consume()->isAccepted()) {
            throw new TooManyRequestsHttpException(message: 'Too many demo sessions from this address.');
        }

        $user = $this->provisioner->provision();

        // Counted for Admin → Demo visitors, which cannot count the users: the
        // reaper takes them. The address goes no further than this line — what
        // is stored is DemoVisitorFingerprint's hash of the network it is in.
        $this->entityManager->persist(new DemoVisit($this->fingerprint->of($request->getClientIp())));
        $this->entityManager->flush();

        $security->login($user, LoginFormAuthenticator::class);

        return $this->redirectToRoute('app_default_index');
    }

    /**
     * Deliver the next scripted message, as though it had just been synced.
     *
     * The button behind this is the answer to the thing a demo cannot
     * otherwise show: plMail's whole argument is what happens when mail
     * arrives, and a demo instance is by definition one no mail arrives at.
     * A visitor pressing this sees the sidebar count move, the thread appear
     * without a reload and their own filters run against it.
     */
    #[Route('/demo/receive', name: 'app_demo_receive', methods: ['POST'])]
    public function receive(Request $request): Response
    {
        $this->assertDemoMode();

        $this->assertCsrf($request, 'demo_receive');

        $user = $this->getUser();

        if (false === $user instanceof User) {
            // The firewall guarantees somebody is signed in; it does not
            // guarantee which class of user, and everything below reads
            // settings off ours.
            throw $this->createAccessDeniedException();
        }

        $account = $this->accounts->findOneBy(['usr' => $user]);

        if (null === $account) {
            // A demo user without their account is a reaped or half-provisioned
            // one. Sending them back to the start hands them a working mailbox,
            // which is the only useful thing to do with them.
            return $this->redirectToRoute('app_demo_start');
        }

        [$scenario, $nextCursor] = $this->scenarios->next($user);

        $this->inbox->deliver($account, $scenario);

        // Advanced only now the delivery has happened — see DemoScenarios::next.
        $user->setSetting(DemoScenarios::SETTING_CURSOR, $nextCursor);

        $this->entityManager->flush();

        // A sentence, not a key: the flash bag holds translated text here —
        // see the toast region in _layout/app.html.twig.
        // No flash, and no redirect. The mail is already on screen: DemoInbox
        // publishes over Mercure, and the list picks it up the way it picks up
        // a real IMAP sync. A toast announcing what the visitor is already
        // looking at, plus a navigation that repaints the list underneath it,
        // was the app doing the delivery twice and calling attention to it
        // both times.
        //
        // The stream touches only the demo bar, whose "Next up" label is the
        // one thing on the page the delivery changed and Mercure knows nothing
        // about.
        return $this->renderTurboStream('demo/_bar.stream.html.twig');
    }

    /**
     * The legal notice a publicly hosted demo needs.
     *
     * Demo-mode only, like everything else here — a self-hosted plMail serving
     * one household is not a Telemedium and has nobody to name.
     *
     * PUBLIC_ACCESS by necessity rather than convenience: an Impressum behind a
     * login is not an Impressum. § 5 TMG wants it "leicht erkennbar, unmittelbar
     * erreichbar und ständig verfügbar", and a visitor who has not signed in is
     * exactly who it is for.
     *
     * The operator's details come from the environment and are deliberately
     * blank in the shipped .env. The template says so in as many words when
     * they are unset — a legal notice naming nobody is worse than useless, and
     * inventing a plausible-looking one would be worse still.
     */
    #[Route('/impressum', name: 'app_demo_impressum', methods: ['GET'])]
    public function impressum(): Response
    {
        $this->assertDemoMode();

        return $this->render('demo/impressum.html.twig', [
            'operatorName'    => $this->impressumName,
            'operatorAddress' => $this->impressumAddress,
            'operatorEmail'   => $this->impressumEmail,
        ]);
    }

    /**
     * The privacy notice, on its own page and its own link.
     *
     * A section inside the Impressum is not one. The GDPR wants this
     * "leicht zugänglich" in its own right, and — the part that is easy to get
     * wrong — it is required even when almost nothing is processed. A server
     * that answers a request writes the caller's IP address into a log, and an
     * IP address is personal data; "we collect nothing" is a statement that
     * still has to be made, not a reason to omit the page.
     *
     * Public for the same reason the Impressum is: the reader has no account
     * here and is deciding whether to get one.
     *
     * The operator and the host come from the environment, blank by default and
     * saying so, because neither can be guessed.
     */
    #[Route('/datenschutz', name: 'app_demo_privacy', methods: ['GET'])]
    public function privacy(): Response
    {
        $this->assertDemoMode();

        return $this->render('demo/privacy.html.twig', [
            'operatorName'    => $this->impressumName,
            'operatorAddress' => $this->impressumAddress,
            'operatorEmail'   => $this->impressumEmail,
            'host'            => $this->privacyHost,
            'ttl'             => $this->demoMode->ttlDescription(),
            // Read off the constant the reaper acts on, like the TTL above.
            'statsRetentionDays' => DemoVisitRepository::HASH_RETENTION_DAYS,
        ]);
    }

    private function assertDemoMode(): void
    {
        if (false === $this->demoMode->isEnabled()) {
            throw new NotFoundHttpException();
        }
    }
}

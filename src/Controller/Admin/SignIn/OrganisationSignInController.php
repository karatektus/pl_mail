<?php

declare(strict_types=1);

namespace App\Controller\Admin\SignIn;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Account\MailProvider;
use App\Entity\Mail\OrganisationSignIn;
use App\Form\Admin\OrganisationSignInTestType;
use App\Form\Admin\OrganisationSignInType;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use App\Service\OAuth\OrganisationSignInRefused;
use App\Service\OAuth\OrganisationTokens;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admin → Team → Organisation sign-ins (#1083): the Microsoft 365 app
 * registrations and Google Workspace service accounts plMail reaches an
 * organisation's mailboxes with, so the people who use them need no account
 * there.
 *
 * Shaped like Groups beside it: a frame with the list, a modal for each form,
 * every change answered with the whole list. Every route answers 404 while
 * team features are off.
 */
#[Route('/admin/sign-ins', name: 'app_admin_sign_in_')]
#[IsGranted('ROLE_ADMIN')]
final class OrganisationSignInController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly OrganisationSignInRepository $signIns,
        private readonly InstanceSwitches             $switches,
        private readonly EntityManagerInterface       $entityManager,
        private readonly OrganisationTokens           $tokens,
        private readonly TranslatorInterface          $translator,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->assertTeamFeatures();

        return $this->render('admin/sign_in/_frame.html.twig', $this->listContext());
    }

    #[Route('/create/{provider}', name: 'form_create', requirements: ['provider' => 'microsoft|google'], methods: ['GET', 'POST'])]
    public function create(Request $request, string $provider): Response
    {
        $this->assertTeamFeatures();

        return $this->form($request, new OrganisationSignIn(MailProvider::from($provider), ''), true);
    }

    #[Route('/{id}/edit', name: 'form_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, OrganisationSignIn $signIn): Response
    {
        $this->assertTeamFeatures();

        return $this->form($request, $signIn, false);
    }

    /**
     * Refused while an account takes its tokens from the sign-in: the
     * account would be left with no way to sign in at all.
     */
    #[Route('/{id}/delete', name: 'delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, OrganisationSignIn $signIn): Response
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'admin-sign-in-delete-' . $signIn->id);

        $inUse = $this->signIns->accountCounts()[(int) $signIn->id] ?? 0;

        if ($inUse > 0) {
            return $this->listResponse($this->translator->trans('admin.sign_ins.in_use', ['%name%' => $signIn->name, '%count%' => $inUse]));
        }

        $this->entityManager->remove($signIn);
        $this->entityManager->flush();

        return $this->listResponse();
    }

    /**
     * Asks the provider for a token, as a mailbox would: for Google, as the
     * address given, since delegation is checked per user.
     */
    #[Route('/{id}/test', name: 'test', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function test(Request $request, OrganisationSignIn $signIn): Response
    {
        $this->assertTeamFeatures();

        $form = $this->createForm(OrganisationSignInTestType::class, null, [
            'action' => $this->generateUrl('app_admin_sign_in_test', ['id' => $signIn->id]),
        ]);
        $form->handleRequest($request);

        $result = null;

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            try {
                $this->tokens->token($signIn, (string) $form->get('address')->getData());
                $result = ['ok' => true, 'message' => $this->translator->trans('admin.sign_ins.test.ok')];
            } catch (OrganisationSignInRefused $e) {
                $result = ['ok' => false, 'message' => $this->translator->trans('admin.sign_ins.test.refused', ['%error%' => $e->error, '%message%' => $e->getMessage()])];
            } catch (\RuntimeException | ExceptionInterface $e) {
                $result = ['ok' => false, 'message' => $this->translator->trans('admin.sign_ins.test.unreachable', ['%message%' => $e->getMessage()])];
            }
        }

        return $this->render('admin/sign_in/_test.html.twig', [
            'signIn' => $signIn,
            'form'   => $form,
            'result' => $result,
        ]);
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function form(Request $request, OrganisationSignIn $signIn, bool $isNew): Response
    {
        $form = $this->createForm(OrganisationSignInType::class, [
            'name'        => $signIn->name,
            'tenant'      => $signIn->tenant,
            'clientId'    => $signIn->clientId,
            'collections' => $signIn->collections,
        ], [
            'provider' => $signIn->provider,
            'is_new'   => $isNew,
            'action'   => true === $isNew
                ? $this->generateUrl('app_admin_sign_in_form_create', ['provider' => $signIn->provider->value])
                : $this->generateUrl('app_admin_sign_in_form_edit', ['id' => $signIn->id]),
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid() && true === $this->apply($form, $signIn)) {
            $this->entityManager->persist($signIn);
            $this->entityManager->flush();

            return $this->listResponse();
        }

        return $this->render('admin/sign_in/_form.html.twig', [
            'signIn' => $signIn,
            'isNew'  => $isNew,
            'form'   => $form,
        ]);
    }

    /**
     * Writes the form onto the sign-in, or adds the errors the constraints
     * cannot know: a name taken, a Google key that is not one.
     */
    private function apply(FormInterface $form, OrganisationSignIn $signIn): bool
    {
        /** @var array{name: string, tenant?: string|null, clientId?: string|null, secret?: string|null, collections?: bool} $data */
        $data = $form->getData();
        $name = trim($data['name']);

        $existing = $this->signIns->findOneByName($name);

        if (null !== $existing && $existing !== $signIn) {
            $form->get('name')->addError(new FormError($this->translator->trans('admin.sign_ins.error.name_taken')));

            return false;
        }

        $secret = trim((string) ($data['secret'] ?? ''));

        if (MailProvider::Google === $signIn->provider && '' !== $secret) {
            $key = OrganisationSignIn::parseGoogleKey($secret);

            if (null === $key) {
                $form->get('secret')->addError(new FormError($this->translator->trans('admin.sign_ins.error.key')));

                return false;
            }

            $signIn->clientId = $key['clientEmail'];
        }

        if (MailProvider::Microsoft === $signIn->provider && 1 !== preg_match('/^[A-Za-z0-9.-]+$/', trim((string) ($data['tenant'] ?? '')))) {
            $form->get('tenant')->addError(new FormError($this->translator->trans('admin.sign_ins.error.tenant')));

            return false;
        }

        if (MailProvider::Microsoft === $signIn->provider) {
            $signIn->tenant   = trim((string) ($data['tenant'] ?? ''));
            $signIn->clientId = trim((string) ($data['clientId'] ?? ''));
        }

        $signIn->name        = $name;
        $signIn->collections = MailProvider::Google === $signIn->provider && true === ($data['collections'] ?? false);

        if ('' !== $secret) {
            $signIn->secret = $secret;
        }

        return true;
    }

    private function assertTeamFeatures(): void
    {
        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    /** @return array<string, mixed> */
    private function listContext(?string $error = null): array
    {
        return [
            'signIns' => $this->signIns->findAllOrdered(),
            'counts'  => $this->signIns->accountCounts(),
            'error'   => $error,
        ];
    }

    private function listResponse(?string $error = null): Response
    {
        return $this->render('admin/sign_in/_saved.stream.html.twig', $this->listContext($error), new Response(null, Response::HTTP_OK, ['Content-Type' => 'text/vnd.turbo-stream.html']));
    }
}

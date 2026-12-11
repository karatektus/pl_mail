<?php

declare(strict_types=1);

namespace App\Controller\Admin\Mailbox;

use App\Controller\Admin\EditsManagedMailbox;
use App\Controller\ChecksCsrf;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Form\AccountType;
use App\Form\Admin\OrganisationMailboxType;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use App\Service\Mail\AccountCreator;
use App\Service\Mail\AccountRemoval;
use App\Service\Mail\MailboxHolders;
use App\Service\Mail\OrganisationMailboxes;
use App\Service\Mail\SharedMailboxReach;
use App\Service\OAuth\OrganisationSignInRefused;
use App\Service\Health\AccountHealthInspector;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Organisation mailboxes (#1092), from Admin → Team → Mailboxes: mailboxes
 * nobody owns. Set up here, with a password or an organisation sign-in;
 * changed and removed here; or made from a mailbox an administrator set up
 * for a person, who then keeps it through an access row like everybody else.
 *
 * Who reaches one is edited in the access editor (MailboxAccessController),
 * by administrators and by the people with Manage on it.
 */
#[Route('/admin/mailboxes', name: 'app_admin_mailbox_organisation_')]
#[IsGranted('ROLE_ADMIN')]
final class OrganisationMailboxController extends AbstractController
{
    use ChecksCsrf;
    use EditsManagedMailbox;

    public function __construct(
        private readonly EntityManagerInterface       $entityManager,
        private readonly AccountCreator               $accountCreator,
        private readonly AccountRemoval               $accountRemoval,
        private readonly AccountRepository            $accounts,
        private readonly AccountAccessRepository      $access,
        private readonly MailboxHolders               $holders,
        private readonly OrganisationMailboxes        $organisationMailboxes,
        private readonly OrganisationSignInRepository $signIns,
        private readonly SharedMailboxReach           $reach,
        private readonly AccountHealthInspector       $health,
        private readonly InstanceSwitches             $switches,
        private readonly TranslatorInterface          $translator,
    ) {
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $this->assertTeamFeatures();

        $account = $this->accountCreator->blank();

        $form = $this->createForm(AccountType::class, $account, [
            'action'         => $this->generateUrl('app_admin_mailbox_organisation_new'),
            'for_other_user' => true,
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            $this->holders->create($account);

            return $this->listResponse();
        }

        return $this->render('admin/mailbox/_organisation_form.html.twig', [
            'account' => null,
            'form'    => $form,
            'signIns' => [] !== $this->signIns->findAllOrdered(),
        ]);
    }

    /**
     * Through an organisation sign-in (#1084): the provider is asked for a
     * token as the address before anything is stored, as on a person's page.
     */
    #[Route('/new/sign-in', name: 'new_sign_in', methods: ['GET', 'POST'])]
    public function newFromSignIn(Request $request): Response
    {
        $this->assertTeamFeatures();

        $signIns = $this->signIns->findAllOrdered();

        if ([] === $signIns) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(OrganisationMailboxType::class, null, [
            'action'   => $this->generateUrl('app_admin_mailbox_organisation_new_sign_in'),
            'sign_ins' => $signIns,
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            /** @var OrganisationSignIn $signIn */
            $signIn  = $form->get('signIn')->getData();
            $address = (string) $form->get('address')->getData();

            // The holder is written first: linking looks the mailbox up by
            // its owner, which needs an id.
            $holder = $this->holders->holder($address);
            $this->entityManager->flush();

            try {
                $account             = $this->organisationMailboxes->add($holder, $signIn, $address);
                $account->ownsLabels = true;
                $this->entityManager->flush();

                return $this->listResponse();
            } catch (OrganisationSignInRefused $e) {
                $form->get('address')->addError(new FormError($this->translator->trans('admin.users.mailboxes.organisation.refused', ['%error%' => $e->error, '%message%' => $e->getMessage()])));
            } catch (\RuntimeException | ExceptionInterface $e) {
                $form->addError(new FormError($this->translator->trans('admin.users.mailboxes.organisation.unreachable', ['%message%' => $e->getMessage()])));
            }

            // Nothing was linked: the holder goes again.
            $this->entityManager->remove($holder);
            $this->entityManager->flush();
        }

        return $this->render('admin/mailbox/_organisation_sign_in_form.html.twig', [
            'form' => $form,
        ], new Response(null, true === $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/{id}/edit', name: 'edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, Account $account): Response
    {
        $this->assertOrganisation($account);

        [$form, $saved] = $this->editManagedMailbox(
            $request,
            $account,
            $this->generateUrl('app_admin_mailbox_organisation_edit', ['id' => $account->id]),
            $this->entityManager,
            $this->translator,
        );

        if (true === $saved) {
            return $this->listResponse();
        }

        return $this->render('admin/mailbox/_organisation_form.html.twig', [
            'account' => $account,
            'form'    => $form,
            'signIns' => false,
        ]);
    }

    /** Queued, as any mailbox's removal is (AccountRemoval); everybody loses it at once. */
    #[Route('/{id}/remove', name: 'remove', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function remove(Request $request, Account $account): Response
    {
        $this->assertOrganisation($account);
        $this->assertCsrf($request, 'admin-organisation-mailbox-' . $account->id);

        $before = $this->reach->snapshot();

        foreach ($this->access->findForAccount($account) as $row) {
            $this->entityManager->remove($row);
        }

        $this->entityManager->flush();
        $this->reach->announceLost($before);

        \assert(null !== $account->usr);
        $this->accountRemoval->start($account, $account->usr);

        return $this->listResponse();
    }

    /**
     * A mailbox an administrator set up for a person becomes the
     * organisation's: nobody owns it any more, and the person keeps it with
     * every right, Manage included.
     */
    #[Route('/{id}/convert', name: 'convert', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function convert(Request $request, Account $account): Response
    {
        $this->assertTeamFeatures();
        $this->assertCsrf($request, 'admin-organisation-mailbox-' . $account->id);

        if (true !== $account->managed || true === $account->isOrganisation || null === $account->usr || true === $account->usr->isDeleted()) {
            throw $this->createNotFoundException('Only a mailbox set up for a person can become the organisation\'s.');
        }

        $this->holders->convert($account);

        return $this->listResponse();
    }

    private function assertTeamFeatures(): void
    {
        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    private function assertOrganisation(Account $account): void
    {
        $this->assertTeamFeatures();

        if (false === $account->isOrganisation) {
            throw $this->createNotFoundException('Not an organisation mailbox.');
        }
    }

    /** The list again, and the modal closes, as the group list answers. */
    private function listResponse(): Response
    {
        $mailboxes = $this->accounts->findManagedOrdered();

        return $this->render('admin/mailbox/_saved.stream.html.twig', [
            'mailboxes' => $mailboxes,
            'counts'    => $this->access->countByAccount($mailboxes),
            'issues'    => $this->health->inspectMailboxes($mailboxes),
        ], new Response(null, Response::HTTP_OK, ['Content-Type' => 'text/vnd.turbo-stream.html']));
    }
}

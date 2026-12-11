<?php

declare(strict_types=1);

namespace App\Controller\Admin\User;

use App\Controller\ChecksCsrf;
use App\Domain\Helper\StoredSecretTarget;
use App\Entity\Mail\Account;
use App\Entity\Mail\OrganisationSignIn;
use App\Entity\User\User;
use App\Form\AccountType;
use App\Form\Admin\OrganisationMailboxType;
use App\Repository\Mail\OrganisationSignIn\OrganisationSignInRepository;
use App\Service\Mail\AccountCreator;
use App\Service\Mail\AccountRemoval;
use App\Service\Mail\OrganisationMailboxes;
use App\Service\OAuth\OrganisationSignInRefused;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Mailboxes an administrator sets up for somebody (#988), from that person's
 * page in Admin → Users.
 *
 * The person owns the mailbox as they own any other, and it is marked
 * managed: it is there without any setup on their side, they cannot remove
 * it, and its server settings are theirs to change only where the policy
 * "Users may change the server settings of a managed mailbox" allows it.
 *
 * Only managed mailboxes are reached here. The ones a person added
 * themselves stay theirs alone, for the reason DefaultController gives: an
 * admin session is not a second way into every mailbox on the install. The
 * stored password is never shown, here or anywhere; a blank field keeps it.
 *
 * Every page answers inside the user modal's frame and goes back to the
 * person's page when done, so the list there is where the result shows.
 *
 * Part of the team features: switched off, these routes are not there, and a
 * managed mailbox is an ordinary one (ManagedMailboxes::isLocked()).
 */
#[Route('/admin/users/{id}/mailboxes', name: 'app_admin_user_mailbox_')]
#[IsGranted('ROLE_ADMIN')]
final class MailboxController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccountCreator         $accountCreator,
        private readonly AccountRemoval         $accountRemoval,
        private readonly InstanceSwitches       $switches,
        private readonly TranslatorInterface    $translator,
        private readonly OrganisationSignInRepository $signIns,
        private readonly OrganisationMailboxes  $organisationMailboxes,
    ) {
    }

    /**
     * A mailbox through an organisation sign-in (#1084): the provider is
     * asked for a token as the address before anything is stored, so a
     * delegation that does not cover it is said here, not by a sync later.
     */
    #[Route('/new/organisation', name: 'new_organisation', methods: ['GET', 'POST'])]
    public function newFromOrganisation(Request $request, User $user): Response
    {
        $this->assertAvailable($user);

        $signIns = array_values(array_filter($this->signIns->findAllOrdered(), OrganisationMailboxes::supports(...)));

        if ([] === $signIns) {
            throw $this->createNotFoundException();
        }

        $form = $this->createForm(OrganisationMailboxType::class, null, [
            'action'   => $this->generateUrl('app_admin_user_mailbox_new_organisation', ['id' => $user->id]),
            'sign_ins' => $signIns,
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            /** @var OrganisationSignIn $signIn */
            $signIn  = $form->get('signIn')->getData();
            $address = (string) $form->get('address')->getData();

            try {
                $this->organisationMailboxes->add($user, $signIn, $address);

                return $this->backToUser($user);
            } catch (OrganisationSignInRefused $e) {
                $form->get('address')->addError(new FormError($this->translator->trans('admin.users.mailboxes.organisation.refused', ['%error%' => $e->error, '%message%' => $e->getMessage()])));
            } catch (\RuntimeException | ExceptionInterface $e) {
                $form->addError(new FormError($this->translator->trans('admin.users.mailboxes.organisation.unreachable', ['%message%' => $e->getMessage()])));
            }
        }

        return $this->render('admin/user/_organisation_mailbox_form.html.twig', [
            'user' => $user,
            'form' => $form,
        ], new Response(null, true === $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request, User $user): Response
    {
        $this->assertAvailable($user);

        $account = $this->accountCreator->blank();

        $form = $this->createForm(AccountType::class, $account, [
            'action'         => $this->generateUrl('app_admin_user_mailbox_new', ['id' => $user->id]),
            'for_other_user' => true,
        ]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            $this->accountCreator->createManaged($account, $user);

            return $this->backToUser($user);
        }

        return $this->render('admin/user/_mailbox_form.html.twig', [
            'user'    => $user,
            'account' => null,
            'form'    => $form,
        ]);
    }

    #[Route('/{account}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        User $user,
        #[MapEntity(id: 'account')] Account $account,
    ): Response {
        $this->assertAvailable($user);
        $this->assertManagedOf($account, $user);

        $existingPassword = $account->password;
        $existingTarget   = StoredSecretTarget::of($account);

        $form = $this->createForm(AccountType::class, $account, [
            'action'           => $this->generateUrl('app_admin_user_mailbox_edit', ['id' => $user->id, 'account' => $account->id]),
            'require_password' => false,
            'address_locked'   => true,
            'for_other_user'   => true,
        ]);
        $form->handleRequest($request);

        // A blank password keeps the stored one only for the servers it was
        // typed for, as on the owner's own form (AccountController::edit()).
        if (true === $form->isSubmitted() && $existingTarget !== StoredSecretTarget::of($account)) {
            foreach (['password', 'smtpPassword'] as $field) {
                $typed = $form->get($field)->getData();

                if ('smtpPassword' === $field && true !== $form->get('separateSmtpPassword')->getData()) {
                    continue;
                }

                if (null === $typed || '' === $typed) {
                    $form->get($field)->addError(new FormError($this->translator->trans('account.test.result.password_for_new_server')));
                }
            }
        }

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            $submitted = $form->get('password')->getData();

            if (null === $submitted || '' === $submitted) {
                $account->password = $existingPassword;
            }

            $this->entityManager->flush();

            return $this->backToUser($user);
        }

        return $this->render('admin/user/_mailbox_form.html.twig', [
            'user'    => $user,
            'account' => $account,
            'form'    => $form,
        ]);
    }

    /** Queued, as the owner's own removal is (AccountRemoval). */
    #[Route('/{account}/remove', name: 'remove', methods: ['POST'])]
    public function remove(
        Request $request,
        User $user,
        #[MapEntity(id: 'account')] Account $account,
    ): Response {
        $this->assertAvailable($user);
        $this->assertManagedOf($account, $user);
        $this->assertCsrf($request, 'admin-mailbox-remove' . $account->id);

        $this->accountRemoval->start($account, $user);

        return $this->backToUser($user);
    }

    private function assertAvailable(User $user): void
    {
        if (false === $this->switches->teamFeatures() || true === $user->isDeleted()) {
            throw $this->createNotFoundException();
        }
    }

    /** A mailbox the person added themselves is not reachable from here. */
    private function assertManagedOf(Account $account, User $user): void
    {
        if (true !== $account->managed || $account->usr?->id !== $user->id) {
            throw $this->createNotFoundException();
        }
    }

    /**
     * The person's page again, in the same modal frame: 303, so the frame
     * follows it with a GET after a POST.
     */
    private function backToUser(User $user): Response
    {
        return $this->redirectToRoute('app_admin_user_default_form_edit', ['id' => $user->id], Response::HTTP_SEE_OTHER);
    }
}

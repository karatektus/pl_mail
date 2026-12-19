<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\User;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Label\MailboxLabels;
use App\Service\Mail\MailboxActivityLog;
use App\Service\Mail\SharedMailboxReach;
use App\Service\Policy\PolicyResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Sharing your own mailbox (#1094): Settings → Accounts → ⋯ → Share.
 *
 * Only its owner shares it, only with people, and the rows are the owner's:
 * they change or take away any of them, and nobody they share it with, Manage
 * or not, ever edits this list. A mailbox an administrator set up is shared
 * by an administrator instead (MailboxAccessController), never from here.
 *
 * Not paused with team features, unlike an administrator's shares: a family
 * on one plMail has no use for groups and policies but may well share a
 * mailbox. The policy "May share own mailboxes" decides who may start one.
 *
 * The editor is the administrators' modal, without groups, Always visible or
 * the key, which the owner hands over themselves (MailboxKeys::requestsFor()).
 */
#[Route('/account', name: 'app_account_share_')]
#[IsGranted('ROLE_USER')]
final class AccountShareController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly AccountAccessRepository $access,
        private readonly UserRepository          $users,
        private readonly EntityManagerInterface  $entityManager,
        private readonly MailboxLabels           $mailboxLabels,
        private readonly MailboxActivityLog      $activity,
        private readonly SharedMailboxReach      $reach,
        private readonly PolicyResolver          $policies,
    ) {
    }

    /**
     * The editor, for the modal that asks for it.
     *
     * Opened as a page instead — a link from an app (#1105), a bookmark, a
     * middle-click — it would be the modal's fragment, unstyled and with no
     * way back. That request is sent to the accounts list with `share`, which
     * opens this same URL into its modal, the way a compose URL reached as a
     * page is sent to the mailbox's dock (ComposeController). The modal's own
     * fetch carries the Turbo-Frame header and gets the fragment.
     *
     * After the ownership check, so the redirect says nothing about a mailbox
     * that is not the person's to share.
     */
    #[Route('/{id}/share', name: 'access', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function access(Request $request, Account $account): Response
    {
        $this->assertOwnShareable($account);

        if (false === $request->headers->has('Turbo-Frame')) {
            return $this->redirectToRoute('app_settings_page', ['page' => 'accounts', 'share' => $account->id]);
        }

        return $this->editor($account);
    }

    /** Somebody new, with Read and no sending to start from, as an administrator's share starts. */
    #[Route('/{id}/share/add', name: 'access_add', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function add(Request $request, Account $account): Response
    {
        $owner = $this->assertOwnShareable($account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $account->id);

        if (false === $this->policies->allows($owner, PolicyKey::ShareOwnMailboxes)) {
            return $this->editor($account, 'settings.accounts.share.not_allowed');
        }

        $member = (string) $request->request->get('member', '');

        if (1 !== preg_match('/^user:(\d+)$/', $member, $m)) {
            throw new BadRequestHttpException('Pick a person.');
        }

        $user = $this->users->find((int) $m[1]);

        if (false === $user instanceof User || null !== $user->deletedAt || true === $user->mailboxHolder) {
            throw new BadRequestHttpException('No such person.');
        }

        if ($user === $owner) {
            return $this->editor($account, 'admin.mailboxes.access.owner_already');
        }

        $row     = $this->access->findOneForUser($account, $user) ?? AccountAccess::forUser($account, $user);
        $existed = null !== $row->id;

        $this->apply($request, $row);
        $this->entityManager->persist($row);
        $this->record($existed ? MailboxActivityAction::AccessChanged : MailboxActivityAction::AccessGiven, $row);
        $this->entityManager->flush();

        // Shared now, so its labels and rules become its own (#1014).
        $this->mailboxLabels->adopt($account);

        return $this->editor($account);
    }

    #[Route('/share/{id}', name: 'access_update', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function update(Request $request, AccountAccess $row): Response
    {
        $this->assertOwnShareable($row->account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $row->account->id);

        $this->apply($request, $row);
        $this->record(MailboxActivityAction::AccessChanged, $row);
        $this->entityManager->flush();

        return $this->editor($row->account);
    }

    /** Always possible, whatever the policy says now: a share is the owner's to end. */
    #[Route('/share/{id}/remove', name: 'access_remove', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function remove(Request $request, AccountAccess $row): Response
    {
        $account = $row->account;

        $this->assertOwnShareable($account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $account->id);

        $before = $this->reach->snapshot();

        $this->record(MailboxActivityAction::AccessRemoved, $row);
        $this->entityManager->remove($row);
        $this->entityManager->flush();

        $this->reach->announceLost($before);

        return $this->editor($account);
    }

    /**
     * The signed-in person's own mailbox, and one they added themselves: a
     * managed one is an administrator's to share. Anybody else is told it
     * does not exist.
     */
    private function assertOwnShareable(Account $account): User
    {
        $user = $this->getUser();

        if (false === $user instanceof User || $account->usr !== $user || true === $account->managed) {
            throw $this->createNotFoundException();
        }

        return $user;
    }

    private function editor(Account $account, ?string $notice = null): Response
    {
        $owner = $account->usr;
        \assert($owner instanceof User);

        $rows  = array_values(array_filter($this->access->findForAccount($account), static fn (AccountAccess $row): bool => null !== $row->usr));
        $taken = array_map(static fn (AccountAccess $row): ?int => $row->usr?->id, $rows);

        return $this->render('admin/mailbox/_access_modal.html.twig', [
            'account'    => $account,
            'rows'       => $rows,
            'people'     => array_values(array_filter(
                $this->users->findActiveOrderedByName(),
                static fn (User $user): bool => $user !== $owner && false === in_array($user->id, $taken, true),
            )),
            'groups'     => [],
            'mailRights' => MailRight::cases(),
            'sendRights' => SendRight::cases(),
            'notice'     => $notice,
            'routes'     => 'app_account_share_',
            'admin'      => false,
            'personal'   => true,
            'mayAdd'     => $this->policies->allows($owner, PolicyKey::ShareOwnMailboxes),
        ]);
    }

    /** The rights a form posted; Always visible is an administrator's, never set here. */
    private function apply(Request $request, AccountAccess $row): void
    {
        $mail = MailRight::tryFrom((string) $request->request->get('mail', MailRight::Read->value));
        $send = SendRight::tryFrom((string) $request->request->get('send', SendRight::None->value));

        if (null === $mail || null === $send) {
            throw new BadRequestHttpException('Not one of the offered rights.');
        }

        $row->mailRight     = $mail;
        $row->sendRight     = $send;
        $row->manage        = $request->request->getBoolean('manage');
        $row->alwaysVisible = false;
    }

    private function record(MailboxActivityAction $action, AccountAccess $row): void
    {
        $this->activity->access(
            $action,
            $row->account,
            null !== $row->usr ? $row->usr->getName() : '',
            MailboxActivityAction::AccessRemoved === $action
                ? null
                : sprintf('%s|%s|%d', $row->mailRight->value, $row->sendRight->value, $row->manage ? 1 : 0),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Controller\Admin\Mailbox;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Crypto\MailboxKeyStatus;
use App\Domain\Enum\Mail\MailboxActivityAction;
use App\Domain\Enum\Mail\MailRight;
use App\Domain\Enum\Mail\SendRight;
use App\Entity\Mail\Account;
use App\Entity\Mail\AccountAccess;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\AccountAccess\AccountAccessRepository;
use App\Repository\User\Group\GroupRepository;
use App\Repository\User\User\UserRepository;
use App\Domain\Exception\ContactKeyRefused;
use App\Service\Crypto\KeyPublishing;
use App\Service\Crypto\MailboxKeys;
use App\Service\Crypto\WkdDirectory;
use App\Service\Label\MailboxLabels;
use App\Service\Mail\MailboxActivityLog;
use App\Service\Mail\SharedMailboxReach;
use App\Service\System\InstanceSwitches;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin → Team → Mailboxes (#597): every mailbox an administrator set up, and
 * who besides its owner may reach it.
 *
 * Only managed mailboxes (#988) are listed and shareable: a mailbox a person
 * added themselves is theirs, and nobody else's to hand out. The access editor
 * is a modal that answers every change with itself, so an administrator can
 * add several people in a row; the list behind it is reloaded when it closes.
 */
#[Route('/admin/mailboxes', name: 'app_admin_mailbox_')]
#[IsGranted('ROLE_ADMIN')]
final class MailboxAccessController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly AccountRepository       $accounts,
        private readonly AccountAccessRepository $access,
        private readonly UserRepository          $users,
        private readonly GroupRepository         $groups,
        private readonly InstanceSwitches        $switches,
        private readonly EntityManagerInterface  $entityManager,
        private readonly SharedMailboxReach      $reach,
        private readonly MailboxActivityLog      $activity,
        private readonly MailboxLabels           $mailboxLabels,
        private readonly MailboxKeys             $mailboxKeys,
        private readonly KeyPublishing           $publishing,
        private readonly WkdDirectory            $wkd,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->assertTeamFeatures();

        $mailboxes = $this->accounts->findManagedOrdered();

        return $this->render('admin/mailbox/_mailboxes_frame.html.twig', [
            'mailboxes' => $mailboxes,
            'counts'    => $this->access->countByAccount($mailboxes),
        ]);
    }

    #[Route('/{id}/access', name: 'access', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function access(Account $account): Response
    {
        $this->assertShareable($account);

        return $this->editor($account);
    }

    /** Give one person or one group access, with Read and no sending to start from. */
    #[Route('/{id}/access/add', name: 'access_add', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function add(Request $request, Account $account): Response
    {
        $this->assertShareable($account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $account->id);

        $member = (string) $request->request->get('member', '');
        $row    = null;

        if (1 === preg_match('/^user:(\d+)$/', $member, $m)) {
            $user = $this->users->find((int) $m[1]);

            if (false === $user instanceof User || null !== $user->deletedAt) {
                throw new BadRequestHttpException('No such person.');
            }

            // The owner has everything already; a row for them would say less.
            if ($user === $account->usr) {
                return $this->editor($account, 'admin.mailboxes.access.owner_already');
            }

            $row = $this->access->findOneForUser($account, $user) ?? AccountAccess::forUser($account, $user);
        } elseif (1 === preg_match('/^group:(\d+)$/', $member, $m)) {
            $group = $this->groups->find((int) $m[1]);

            if (false === $group instanceof Group) {
                throw new BadRequestHttpException('No such group.');
            }

            $row = $this->access->findOneForGroup($account, $group) ?? AccountAccess::forGroup($account, $group);
        } else {
            throw new BadRequestHttpException('Pick a person or a group.');
        }

        $existed = null !== $row->id;

        $this->apply($request, $row);
        $this->entityManager->persist($row);
        $this->record($existed ? MailboxActivityAction::AccessChanged : MailboxActivityAction::AccessGiven, $row);
        $this->entityManager->flush();

        // Shared now, so its labels become its own (#1014). Once.
        $this->mailboxLabels->adopt($account);

        // A grant hands the mailbox's key over in the same action (#1032):
        // the page answers with what is waiting, and the admin's browser
        // wraps it before the modal is done.
        return $this->editor($account, handOver: true);
    }

    #[Route('/access/{id}', name: 'access_update', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function update(Request $request, AccountAccess $row): Response
    {
        $this->assertShareable($row->account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $row->account->id);

        $this->apply($request, $row);
        $this->record(MailboxActivityAction::AccessChanged, $row);
        $this->entityManager->flush();

        return $this->editor($row->account, handOver: true);
    }

    #[Route('/access/{id}/remove', name: 'access_remove', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function remove(Request $request, AccountAccess $row): Response
    {
        $account = $row->account;

        $this->assertShareable($account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $account->id);

        $before = $this->reach->snapshot();

        $this->record(MailboxActivityAction::AccessRemoved, $row);
        $this->entityManager->remove($row);
        $this->entityManager->flush();

        $this->reach->announceLost($before);

        return $this->editor($account);
    }

    /**
     * The mailbox's addresses in the Web Key Directory (#1035): all of them
     * as they are now, or none. Only with a key to serve.
     */
    #[Route('/{id}/key/wkd', name: 'key_wkd', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function wkd(Request $request, Account $account): Response
    {
        $this->assertShareable($account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $account->id);

        $publish = '1' === $request->request->get('publish');

        if (true === $publish && null === $this->wkd->mailboxKey($account)) {
            return $this->editor($account, 'encryption.publish.not_active');
        }

        $this->wkd->setMailboxPublished($account, $publish);

        return $this->editor($account, true === $publish ? 'admin.mailboxes.key.publish.wkd_on' : 'admin.mailboxes.key.publish.wkd_off');
    }

    /**
     * The mailbox's key to a key server, or asked again what it holds there
     * (`refresh`). The server mails its confirmation links to the mailbox.
     */
    #[Route('/{id}/key/publish', name: 'key_publish', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function publish(Request $request, Account $account): Response
    {
        $this->assertShareable($account);
        $this->assertCsrf($request, 'admin-mailbox-access-' . $account->id);

        $admin = $this->getUser();
        \assert($admin instanceof User);

        $host    = (string) $request->request->get('host', '');
        $refresh = '1' === $request->request->get('refresh');

        try {
            true === $refresh
                ? $this->publishing->refreshMailbox($admin, $account, $host)
                : $this->publishing->publishMailbox($admin, $account, $host, $request->getLocale());
        } catch (ContactKeyRefused $refused) {
            return $this->editor($account, $refused->translationKey);
        }

        return $this->editor($account, true === $refresh ? 'admin.mailboxes.key.publish.refreshed' : 'admin.mailboxes.key.publish.sent');
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function editor(Account $account, ?string $notice = null, bool $handOver = false): Response
    {
        $admin = $this->getUser();
        \assert($admin instanceof User);

        $rows = $this->access->findForAccount($account);

        $taken = [];

        foreach ($rows as $row) {
            $taken[] = null !== $row->usr ? 'user:' . $row->usr->id : 'group:' . $row->grp?->id;
        }

        return $this->render('admin/mailbox/_access_modal.html.twig', [
            'account'    => $account,
            'rows'       => $rows,
            'people'     => array_values(array_filter(
                $this->users->findActiveOrderedByName(),
                static fn (User $user): bool => $user !== $account->usr && false === in_array('user:' . $user->id, $taken, true),
            )),
            'groups'     => array_values(array_filter(
                $this->groups->findAllOrdered(),
                static fn (Group $group): bool => false === in_array('group:' . $group->id, $taken, true),
            )),
            'mailRights' => MailRight::cases(),
            'sendRights' => SendRight::cases(),
            'notice'     => $notice,
            'key'        => $this->mailboxKeys->overview($account),
            'pending'    => $this->mailboxKeys->pendingFor($admin, $account),
            'adminHolds' => [] !== array_filter(
                $this->mailboxKeys->copiesFor($admin),
                static fn ($copy): bool => $copy->mailboxKey->account === $account && MailboxKeyStatus::Active === $copy->mailboxKey->status,
            ),
            'handOver'   => $handOver,
            'publishing' => $this->publishing->mailboxView($account),
            'wkd'        => $this->wkd->mailboxEntries($account),
        ]);
    }

    /**
     * The change in the mailbox's activity log (#1010). The rights go in as
     * `mail|send|manage`, which the log translates when it is shown.
     */
    private function record(MailboxActivityAction $action, AccountAccess $row): void
    {
        $this->activity->access(
            $action,
            $row->account,
            null !== $row->usr ? $row->usr->getName() : (string) $row->grp?->name,
            MailboxActivityAction::AccessRemoved === $action
                ? null
                : sprintf('%s|%s|%d', $row->mailRight->value, $row->sendRight->value, $row->manage ? 1 : 0),
        );
    }

    /** The rights a form posted, refused rather than guessed when they are not ones offered. */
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
        $row->alwaysVisible = $request->request->getBoolean('always_visible');
    }

    private function assertTeamFeatures(): void
    {
        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    /** Only a managed mailbox of a person still here can be shared. */
    private function assertShareable(Account $account): void
    {
        $this->assertTeamFeatures();

        if (false === $account->managed || null === $account->usr || null !== $account->usr->deletedAt) {
            throw $this->createNotFoundException('Only a managed mailbox can be shared.');
        }
    }
}

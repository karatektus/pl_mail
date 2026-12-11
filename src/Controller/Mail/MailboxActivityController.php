<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Entity\Mail\Account;
use App\Repository\Mail\MailboxActivity\MailboxActivityRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\System\InstanceSwitches;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A shared mailbox's activity log (#1010, step 4 of #597), in a modal: who
 * sent, deleted, moved, archived or labelled what, and who was given or lost
 * access. Newest first, a page at a time.
 *
 * For administrators, from Admin → Mailboxes, and for members who manage the
 * mailbox, from Settings → Accounts → Shared with you.
 */
final class MailboxActivityController extends AbstractController
{
    public const int PAGE_SIZE = 50;

    public function __construct(
        private readonly MailboxActivityRepository $activity,
        private readonly InstanceSwitches          $switches,
    ) {
    }

    #[Route('/mailbox/{id}/activity', name: 'app_mailbox_activity', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function index(Request $request, Account $account): Response
    {
        // A person's own shares (#1094) are not paused with team features.
        if (true === $account->managed && false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }

        $admin = $this->isGranted('ROLE_ADMIN') && $account->managed;

        if (false === $admin && false === $this->isGranted(MailboxVoter::MANAGE, $account)) {
            throw $this->createAccessDeniedException('Only administrators and those who manage the mailbox see its activity.');
        }

        $before  = $request->query->getInt('before') ?: null;
        $entries = $this->activity->findPage($account, $before, self::PAGE_SIZE + 1);
        $more    = count($entries) > self::PAGE_SIZE;

        return $this->render('mail/_mailbox_activity_modal.html.twig', [
            'account' => $account,
            'entries' => array_slice($entries, 0, self::PAGE_SIZE),
            'more'    => $more,
            'paged'   => null !== $before,
        ]);
    }
}

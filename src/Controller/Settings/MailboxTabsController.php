<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Entity\Mail\Account;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\InboxTabs;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * An organisation mailbox's inbox tabs (#1096), in a modal its Manage members
 * open from Settings → Accounts → Shared with you.
 *
 * The mailbox has no owner, so its tab settings are its holder's, and everybody
 * who opens the mailbox sees the tabs they make. The cards are the reader's
 * own Categories cards; their forms post to the same endpoints with
 * `?mailbox=`, which come back here (MailboxTabSettings).
 */
#[IsGranted('ROLE_USER')]
final class MailboxTabsController extends AbstractController
{
    public function __construct(private readonly InboxTabs $tabs)
    {
    }

    #[Route('/mailbox/{id}/tabs', name: 'app_mailbox_tabs', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function edit(Account $account): Response
    {
        $holder = $account->usr;

        if (null === $holder || false === $account->isOrganisation || false === $this->isGranted(MailboxVoter::MANAGE, $account)) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('settings/accounts/_mailbox_tabs_modal.html.twig', [
            'account' => $account,
            'sorting' => $holder->categorySorting,
            'tabs'    => $this->tabs->managedFor($holder),
        ]);
    }
}

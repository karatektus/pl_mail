<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Entity\Mail\Account;
use App\Security\Voter\OwnershipVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Send over SMTP" switched off, for one Microsoft account (#1067).
 *
 * Only off. Switching it on asks Microsoft for SMTP.Send first, which is a
 * round trip through the consent screen (OAuthController, `smtp` flag), and
 * the callback turns it on once the grant is there. Turned on here instead,
 * an account without the grant would fail its next send, long after the
 * switch was pressed.
 *
 * The categories switch's shape: a button in its own frame that answers with
 * itself.
 */
#[IsGranted('ROLE_USER')]
final class AccountSmtpSendController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('/settings/accounts/{id}/smtp-send/off', name: 'settings_account_smtp_send_off', methods: ['POST'])]
    public function off(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        if (false === $account->isMicrosoft()) {
            throw $this->createNotFoundException('Only a Microsoft account has a choice of send path.');
        }

        $this->assertCsrf($request, 'account_smtp_send_' . $account->id);

        $account->sendsOverOutlookSmtp = false;

        $this->em->flush();

        return $this->render('settings/accounts/_smtp_send_control.html.twig', ['account' => $account]);
    }
}

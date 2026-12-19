<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Form\Admin\SystemMailType;
use App\Repository\System\SystemMailSettings\SystemMailSettingsRepository;
use App\Service\System\SystemMail\SystemMailer;
use App\Service\System\SystemMail\SystemMailWriter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Admin → System mail (#97): the mailbox and address invitations and password
 * resets go out from, and a test sent to the administrator.
 *
 * Not behind the Team features switch: an install of independent users needs
 * invitations and resets as much as a team does.
 */
#[Route('/admin/system-mail', name: 'app_admin_system_mail_')]
#[IsGranted('ROLE_ADMIN')]
final class SystemMailController extends AbstractController
{
    public function __construct(
        private readonly SystemMailer                 $mailer,
        private readonly SystemMailWriter             $writer,
        private readonly SystemMailSettingsRepository $settings,
        private readonly EntityManagerInterface       $em,
    ) {
    }

    #[Route('', name: 'settings', methods: ['GET', 'POST'])]
    public function settings(Request $request, #[CurrentUser] User $admin): Response
    {
        $candidates = $this->mailer->candidates($admin);
        $form       = $this->form($candidates);
        $form->handleRequest($request);

        $saved = false;

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            $value    = (string) $form->get('sender')->getData();
            $settings = $this->settings->currentOrNew();

            $settings->account = null;
            $settings->address = null;

            // The choice list is what makes a value valid, so a value found
            // there names a mailbox this administrator may pick.
            foreach ($candidates as $candidate) {
                foreach ($candidate['addresses'] as $address) {
                    if ($value === self::value($candidate['account'], $address)) {
                        $settings->account = $candidate['account'];
                        $settings->address = $address;
                    }
                }
            }

            $this->em->persist($settings);
            $this->em->flush();

            $saved = true;
        }

        return $this->view($form, $candidates, ['saved' => $saved]);
    }

    /** Sends a test to the administrator's own address, from the saved sender. */
    #[Route('/test', name: 'test', methods: ['POST'])]
    public function test(Request $request, #[CurrentUser] User $admin): Response
    {
        if (false === $this->isCsrfTokenValid('admin_system_mail_test', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $candidates = $this->mailer->candidates($admin);

        return $this->view($this->form($candidates), $candidates, [
            'tested'   => $this->mailer->send($this->writer->test($admin)),
            'testedTo' => $admin->email,
        ]);
    }

    /**
     * @param list<array{account: Account, addresses: list<string>}> $candidates
     *
     * @return FormInterface<mixed>
     */
    private function form(array $candidates): FormInterface
    {
        $current = $this->settings->current();
        $chosen  = null !== $current?->account && null !== $current->address
            ? self::value($current->account, $current->address)
            : null;

        return $this->createForm(SystemMailType::class, ['sender' => $chosen], [
            'senders' => self::choices($candidates),
            // Explicit for the reason PublicAddressController gives.
            'action'  => $this->generateUrl('app_admin_system_mail_settings'),
        ]);
    }

    /**
     * @param FormInterface<mixed>                                   $form
     * @param list<array{account: Account, addresses: list<string>}> $candidates
     * @param array<string, mixed>                                   $extra
     */
    private function view(FormInterface $form, array $candidates, array $extra): Response
    {
        return $this->render('admin/system_mail/_frame.html.twig', $extra + [
            'form'       => $form,
            'saved'      => false,
            'sender'     => $this->mailer->sender(),
            'candidates' => $candidates,
            'tested'     => null,
            'testedTo'   => null,
        ]);
    }

    private static function value(Account $account, string $address): string
    {
        return sprintf('%d:%s', (int) $account->id, strtolower($address));
    }

    /**
     * @param list<array{account: Account, addresses: list<string>}> $candidates
     *
     * @return array<string, array<string, string>>
     */
    private static function choices(array $candidates): array
    {
        $choices = [];

        foreach ($candidates as $candidate) {
            $account = $candidate['account'];
            $group   = sprintf('%s (%s)', (string) $account->label, (string) $account->usr->email);

            foreach ($candidate['addresses'] as $address) {
                $choices[$group][$address] = self::value($account, $address);
            }
        }

        return $choices;
    }
}

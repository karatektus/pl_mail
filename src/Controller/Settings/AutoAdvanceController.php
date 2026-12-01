<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Mail\AutoAdvance;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Reading & writing → Reading: what the reading pane shows after the
 * open conversation has left the list (#856).
 *
 * Only records the choice. The pane reads it from the mailbox layout and acts
 * on it in the browser (mail--mail-pane#leaveAfter), because the row to open
 * next is the one the reader can see beside the one that left, and only the
 * browser knows which rows those are.
 */
#[IsGranted('ROLE_USER')]
final class AutoAdvanceController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/settings/auto-advance', name: 'app_settings_auto_advance_update', methods: ['POST'])]
    public function update(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-auto-advance');

        // The key is typed, so a refusal is said rather than thrown, and it
        // refuses the whole post: the form carries the choice beside it, and
        // half of it landing would leave a choice the key was chosen for.
        if (true === $request->request->has('autoAdvanceKey')) {
            $key = AutoAdvance::keyFromInput((string) $request->request->get('autoAdvanceKey'));

            if (null === $key) {
                $this->addFlash('error', $this->translator->trans('settings.auto_advance.key_refused'));

                return $this->redirectToRoute('app_settings_page', ['page' => 'reading']);
            }

            $user->autoAdvanceKey = $key;
        }

        // Read only when posted, like every control on the settings pages: a
        // form that did not mention the choice must not move it. A value the
        // enum has no case for is refused rather than stored as the default.
        if (true === $request->request->has('autoAdvance')) {
            $user->autoAdvance = AutoAdvance::tryFrom((string) $request->request->get('autoAdvance'))
                ?? throw $this->createNotFoundException('Unknown auto-advance choice.');
        }

        $em->flush();

        return $this->redirectToRoute('app_settings_page', ['page' => 'reading']);
    }
}

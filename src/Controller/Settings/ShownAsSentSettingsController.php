<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\SenderException\SenderExceptionRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The "Shown as sent" card under Settings → Reading & writing → Reading: the
 * list the message's "Always show … as sent" buttons build, to read, add to
 * and prune, as the images card does for its allowlist.
 */
#[IsGranted('ROLE_USER')]
final class ShownAsSentSettingsController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly SenderExceptionRepository $exceptions,
        private readonly TranslatorInterface       $translator,
    ) {}

    #[Route('/settings/as-sent', name: 'app_settings_as_sent_add', methods: ['POST'])]
    public function add(Request $request): Response
    {
        $user = $this->user();

        $this->assertCsrf($request, 'settings-as-sent');

        $parts    = preg_split('/[\s,;]+/', (string) $request->request->get('entries', '')) ?: [];
        $rejected = [];

        foreach (array_filter($parts, static fn (string $part): bool => '' !== $part) as $part) {
            if (false === $this->exceptions->add($user, SenderExceptionPurpose::AsSent, $part)) {
                $rejected[] = $part;
            }
        }

        if ([] !== $rejected) {
            $this->addFlash('error', $this->translator->trans('settings.as_sent.rejected', [
                '%count%'   => count($rejected),
                '%entries%' => implode(', ', $rejected),
            ]));
        }

        return $this->backToCard();
    }

    #[Route('/settings/as-sent/{id}/remove', name: 'app_settings_as_sent_remove', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function remove(Request $request, int $id): Response
    {
        $user = $this->user();

        $this->assertCsrf($request, 'settings-as-sent-remove' . $id);

        $this->exceptions->removeEntry($user, SenderExceptionPurpose::AsSent, $id);

        return $this->backToCard();
    }

    #[Route('/settings/as-sent/clear', name: 'app_settings_as_sent_clear', methods: ['POST'])]
    public function clear(Request $request): Response
    {
        $user = $this->user();

        $this->assertCsrf($request, 'settings-as-sent-clear');

        $this->exceptions->deleteForUser($user, SenderExceptionPurpose::AsSent);

        return $this->backToCard();
    }

    private function user(): User
    {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function backToCard(): Response
    {
        return $this->redirectToRoute('app_settings_page', ['page' => 'reading', '_fragment' => 'card-as-sent']);
    }
}

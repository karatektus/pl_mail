<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\DTO\User\Keymap;
use App\Domain\Enum\User\ShortcutAction;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The keyboard shortcuts: whether somebody has them, which key does what
 * (#1146), and the list of them.
 *
 * Routes that are one subject. The list is served rather than built in the
 * browser so it is translated where everything else is, and it is served to
 * anybody signed in — including somebody who has the shortcuts switched off,
 * who is exactly the person deciding whether to switch them on.
 *
 * What the keys DO is not here and not on the server at all: each one presses
 * a control the page already has. See assets/controllers/ui/shortcuts_controller.js.
 * Which key is which action is, because a key two actions want has to be
 * refused somewhere every client goes through: see Keymap.
 */
#[IsGranted('ROLE_USER')]
final class KeyboardShortcutsController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/settings/shortcuts', name: 'app_settings_shortcuts_update', methods: ['POST'])]
    public function update(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-shortcuts');

        // Read only when posted, like every control on this page: a form that
        // did not mention the switch must not move it.
        if (true === $request->request->has('enabled')) {
            $user->keyboardShortcuts = '1' === (string) $request->request->get('enabled');
        }

        $em->flush();

        return $this->redirectToRoute('app_settings_page', ['page' => 'layout']);
    }

    /**
     * One action's key: the one typed, none (blank), or its default back
     * (`reset`). A key that is refused is said, in a sentence naming the
     * action that has it, and nothing is stored.
     */
    #[Route('/settings/shortcuts/key', name: 'app_settings_shortcuts_key', methods: ['POST'])]
    public function key(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-shortcuts-keys');

        $action = ShortcutAction::tryFrom((string) $request->request->get('action'))
            ?? throw $this->createNotFoundException('Unknown shortcut action.');
        $keymap = $user->keymap;

        if (true === $request->request->has('reset')) {
            $changed = $keymap->reset($action);
            $refusal = null === $changed ? $keymap->refusal($action, $action->defaultBinding()) : null;
        } else {
            $typed   = (string) $request->request->get('binding');
            $changed = $keymap->with($action, $typed);
            $refusal = null === $changed ? $keymap->refusal($action, $typed) : null;
        }

        if (null === $changed) {
            [$reason, $other] = $refusal ?? [Keymap::REFUSED_INVALID, null];

            $this->addFlash('error', $this->translator->trans(sprintf('settings.shortcuts.keys.refused.%s', $reason), [
                '%action%' => $this->translator->trans($action->labelKey(), $action->labelParameters()),
                '%other%'  => null === $other ? '' : $this->translator->trans($other->labelKey(), $other->labelParameters()),
            ]));

            return $this->redirectToRoute('app_settings_page', ['page' => 'layout', 'keys' => 1, '_fragment' => 'card-shortcuts']);
        }

        $user->keymap = $changed;
        $em->flush();

        return $this->redirectToRoute('app_settings_page', ['page' => 'layout', 'keys' => 1, '_fragment' => 'card-shortcuts']);
    }

    /** Every key back to its default. */
    #[Route('/settings/shortcuts/keys/reset', name: 'app_settings_shortcuts_keys_reset', methods: ['POST'])]
    public function resetKeys(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-shortcuts-keys');

        $user->keymap = Keymap::defaults();
        $em->flush();

        return $this->redirectToRoute('app_settings_page', ['page' => 'layout', 'keys' => 1, '_fragment' => 'card-shortcuts']);
    }

    #[Route('/shortcuts', name: 'app_shortcuts_help', methods: ['GET'])]
    public function help(): Response
    {
        return $this->render('shortcuts/help.html.twig');
    }
}

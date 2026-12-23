<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Entity\User\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Settings → Reading & writing → Reading: when opening a message marks it read
 * (#901) — at once, after it has been open for some seconds, or never.
 *
 * Two fields, because the choice and the number are two controls: `markRead`
 * is `open`, `delay` or `never`, and `seconds` goes with `delay`. Choosing
 * "after a delay" with no number yet — the field only appears once that mode
 * is on — gets DEFAULT_SECONDS rather than a refusal, so the first click does
 * something visible and the number can be changed from there.
 *
 * The number is clamped rather than refused: under one second is held at one
 * (at once has a choice of its own), and anything over
 * User::MARK_READ_MAX_SECONDS is held at that. Refusing would put a validation
 * error on a card that otherwise saves the moment it changes.
 *
 * The card's other choice is `archiveMarksRead`, whether archiving marks mail
 * read as well (User::SETTING_ARCHIVE_MARKS_READ), in a form of its own.
 *
 * mail/_thread_content.html.twig is what reads the first, as the delay it
 * hands mail--thread-read; this controller only records it.
 */
#[IsGranted('ROLE_USER')]
final class MarkReadSettingsController extends AbstractController
{
    use ChecksCsrf;

    /**
     * Long enough to glance at a message and close it, short enough that a
     * message actually being read is marked before it is finished.
     */
    public const int DEFAULT_SECONDS = 5;

    #[Route('/settings/mark-read', name: 'app_settings_mark_read_update', methods: ['POST'])]
    public function update(Request $request, EntityManagerInterface $em): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $this->assertCsrf($request, 'settings-mark-read');

        $form = $request->request;

        // Read only when posted, like every control on the settings pages: a
        // form that did not mention the choice must not move it.
        $mode = $form->getString('markRead');

        $user->markReadAfter = match ($mode) {
            'open'  => 0,
            'never' => null,
            'delay' => true === $form->has('seconds')
                ? max(1, $form->getInt('seconds'))
                : (0 < (int) $user->markReadAfter ? $user->markReadAfter : self::DEFAULT_SECONDS),
            default => $user->markReadAfter,
        };

        if (true === $form->has('archiveMarksRead')) {
            $user->archiveMarksRead = '1' === $form->getString('archiveMarksRead');
        }

        $em->flush();

        return $this->redirect(
            $this->generateUrl('app_settings_page', ['page' => 'reading']) . '#card-mark-read',
            Response::HTTP_SEE_OTHER,
        );
    }
}

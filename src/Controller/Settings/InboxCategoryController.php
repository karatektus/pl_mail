<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Exception\InvalidInboxCategoryException;
use App\Entity\Mail\Account;
use App\Entity\Mail\InboxCategory;
use App\Entity\User\User;
use App\Security\Voter\OwnershipVoter;
use App\Service\Mail\InboxCategoryManager;
use App\Service\Mail\InboxTabSettings;
use App\Service\Mail\InboxTabs;
use App\Service\Mail\MailboxTabSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The inbox tabs — Settings → Categories: the reader's own, which built-in ones
 * are switched on, and the order of all of them.
 *
 * Plain form posts that redirect back to the page, like the sorting card beside
 * it: three small writes on a short list do not need a frame of their own, and
 * a refused name comes back as a toast saying why rather than as a half-redrawn
 * card. Every write is the reader's own — the id in the URL is checked against
 * the owner before anything is changed.
 *
 * What fills a tab is not here. A category is only a name; mail goes into it
 * through a filter's "File in category" action (Settings → Filters).
 */
#[Route('/settings/categories', name: 'app_settings_categories_')]
#[IsGranted('ROLE_USER')]
final class InboxCategoryController extends AbstractController
{
    use ChecksCsrf;

    private const string CSRF = 'settings-categories';

    public function __construct(
        private readonly InboxCategoryManager $manager,
        private readonly TranslatorInterface $translator,
        private readonly InboxTabs $tabs,
        private readonly MailboxTabSettings $tabSettings,
        private readonly InboxTabSettings $tabSettingsService,
    ) {
    }

    /**
     * Switch one built-in tab on or off.
     *
     * Off is not a matter of display: nothing sorts into the category any more
     * and its mail moves to Primary (CategorySorting::$disabled), so the change
     * queues the same re-sort the other sorting choices do. On queues it too,
     * and the mail comes back, because every message's category is recomputed
     * from what is stored.
     *
     * A conversation somebody dragged into the category is released first:
     * the re-sort skips pinned conversations, and one pinned to a tab that is
     * not there would stay in no tab for ever — the case InboxCategoryManager
     * handles for a deleted category of the reader's own.
     */
    #[Route('/switch', name: 'switch', methods: ['POST'])]
    public function switch(Request $request): Response
    {
        $this->assertCsrf($request, self::CSRF);

        [$user, $mailbox] = $this->owner($request);
        $category         = MessageCategory::tryFrom((string) $request->request->get('key', ''));

        // Primary is refused rather than ignored silently: the page never
        // offers it, so a request for it is not one the page made.
        if (null === $category || MessageCategory::Primary === $category) {
            return $this->back($mailbox);
        }

        $this->tabSettingsService->switch($user, $category, '1' === (string) $request->request->get('on', ''));

        return $this->back($mailbox);
    }

    /**
     * The order of the tabs after Primary, as the whole list of keys.
     *
     * Kept to the keys the reader has — a built-in name or one of their own
     * categories — so a request cannot plant a key that names somebody else's.
     * A tab the list leaves out keeps its place after the ones it names
     * (InboxTabs::managedFor()), which makes a partial or duplicated request
     * harmless rather than destructive.
     */
    #[Route('/order', name: 'order', methods: ['POST'])]
    public function order(Request $request): JsonResponse
    {
        $this->assertCsrf($request, self::CSRF);

        $keys = $request->toArray()['keys'] ?? null;

        if (false === is_array($keys)) {
            return $this->json(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        [$user] = $this->owner($request);
        $this->tabSettingsService->arrange($user, $keys);

        return $this->json(['ok' => true]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->assertCsrf($request, self::CSRF);

        [$user, $mailbox] = $this->owner($request);

        try {
            $category = $this->manager->create(
                $user,
                (string) $request->request->get('name', ''),
                // Null when the box is absent or empty: "no description" is a
                // real answer, not a validation failure.
                null === ($description = $request->request->get('description')) || false === is_string($description)
                    ? null
                    : $description,
            );
        } catch (InvalidInboxCategoryException $e) {
            $this->addFlash('error', $this->translator->trans($e->translationKey));

            return $this->back($mailbox);
        }

        $this->addFlash('success', $this->translator->trans('settings.categories.created', ['%name%' => $category->name]));

        return $this->back($mailbox);
    }

    /**
     * "Add to my tabs" on a shared mailbox's tab in a unified inbox (#1096):
     * a tab of the reader's own by the same name, which their filters can
     * file their own mail into. The shared mailbox's mail stays in it, since
     * tabs of one name are one tab there, and the reader lands on it.
     */
    #[Route('/adopt/{key}', name: 'adopt', methods: ['POST'])]
    public function adopt(Request $request, string $key): Response
    {
        $this->assertCsrf($request, self::CSRF);

        /** @var User $user */
        $user = $this->getUser();
        $tab  = $this->tabs->resolve($user, $key);

        if (null === $tab || false === $tab->shared) {
            throw $this->createNotFoundException();
        }

        try {
            $category = $this->manager->create($user, (string) $tab->name);
        } catch (InvalidInboxCategoryException $e) {
            $this->addFlash('error', $this->translator->trans($e->translationKey));

            return $this->redirectToRoute('app_mail_inbox');
        }

        $this->addFlash('success', $this->translator->trans('settings.categories.created', ['%name%' => $category->name]));

        $inbox = $request->request->getInt('inbox');

        return $this->redirectToRoute('app_mail_inbox', array_filter([
            'tab'   => $category->tabKey(),
            'inbox' => $inbox > 0 ? $inbox : null,
        ]));
    }

    #[Route('/{id}/rename', name: 'rename', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function rename(Request $request, InboxCategory $category): Response
    {
        $mailbox = $this->assertOwns($request, $category);
        $this->assertCsrf($request, self::CSRF);

        try {
            $this->manager->rename(
                $category,
                (string) $request->request->get('name', ''),
                // Null when the box is absent or empty: "no description" is a
                // real answer, not a validation failure.
                null === ($description = $request->request->get('description')) || false === is_string($description)
                    ? null
                    : $description,
            );
        } catch (InvalidInboxCategoryException $e) {
            $this->addFlash('error', $this->translator->trans($e->translationKey));

            return $this->back($mailbox);
        }

        $this->addFlash('success', $this->translator->trans('settings.categories.renamed', ['%name%' => $category->name]));

        return $this->back($mailbox);
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, InboxCategory $category): Response
    {
        $mailbox = $this->assertOwns($request, $category);
        $this->assertCsrf($request, self::CSRF);

        $name = $category->name;

        // The tab goes now; its conversations are re-sorted by a job when there
        // were any (#672), and the message says so. Primary is refused by the
        // manager — create() and rename() already report a refusal as a message,
        // and a delete that escaped as a 500 would say nothing at all.
        try {
            $resort = $this->manager->remove($category);
        } catch (InvalidInboxCategoryException $e) {
            $this->addFlash('error', $this->translator->trans($e->translationKey));

            return $this->back();
        }

        $this->addFlash('success', $this->translator->trans(
            null === $resort ? 'settings.categories.deleted' : 'settings.categories.deleted_resorting',
            ['%name%' => $name],
        ));

        return $this->back($mailbox);
    }

    /**
     * Back to where the change was made: the reader's Categories page, or
     * the Inbox tabs editor of the organisation mailbox it was made for.
     */
    private function back(?Account $mailbox = null): Response
    {
        return null !== $mailbox
            ? $this->redirectToRoute('app_mailbox_tabs', ['id' => $mailbox->id])
            : $this->redirectToRoute('app_settings_page', ['page' => 'categories']);
    }

    /**
     * Whose tabs: the reader's, or an organisation mailbox's they manage
     * (`?mailbox=`, #1096). See MailboxTabSettings.
     *
     * @return array{0: User, 1: ?Account}
     */
    private function owner(Request $request): array
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->tabSettings->ownerFor($request, $user);
    }

    /** The category is the reader's own, or the managed mailbox's; that mailbox when it is. */
    private function assertOwns(Request $request, InboxCategory $category): ?Account
    {
        [$owner, $mailbox] = $this->owner($request);

        if (null === $mailbox) {
            $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $category);
        } elseif ($category->usr !== $owner) {
            throw $this->createAccessDeniedException();
        }

        return $mailbox;
    }
}

<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Entity\Mail\Account;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\User\User;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\Mail\SendPermission;
use App\Service\Mail\SignatureProvider;
use App\Service\Mail\UnifiedInboxes;
use App\Domain\Enum\Mail\SendRight;
use App\Twig\SenderAvatarExtension;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Turbo\TurboBundle;

/**
 * A member's own settings for a mailbox shared with them (#1000): Settings →
 * Accounts → Shared with you. Each route changes the person's row and nothing
 * of the mailbox's, so the owner and every other member see no difference.
 *
 * Every route answers 404 for a mailbox that is not shared with the person,
 * their own included: there is nothing of theirs to keep about it.
 */
#[Route('/account/shared', name: 'app_shared_mailbox_')]
#[IsGranted('ROLE_USER')]
final class SharedMailboxController extends AbstractController
{
    use ChecksCsrf;

    /** Matches the column (SharedMailboxPreference::$senderName). */
    public const int SENDER_NAME_MAX_LENGTH = 100;

    public function __construct(
        private readonly SharedMailboxPreferences $preferences,
        private readonly UnifiedInboxes           $inboxes,
        private readonly SendPermission           $sending,
        private readonly SignatureProvider        $signatures,
    ) {
    }

    /** The name and colour, in a dialog like the owner's nickname. */
    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Account $account): Response
    {
        [$user, $preference] = $this->preferenceOf($account);
        $sendMode            = $this->sending->modeFor($user, $account);

        if ($request->isMethod('GET')) {
            return $this->render('settings/accounts/_shared_edit_modal.html.twig', [
                'account'    => $account,
                'preference' => $preference,
                'sendMode'   => $sendMode,
            ]);
        }

        $this->assertCsrf($request, 'shared-mailbox' . $account->id);

        $nickname = trim((string) $request->request->get('nickname', ''));

        if (mb_strlen($nickname) > Account::NICKNAME_MAX_LENGTH) {
            throw new BadRequestHttpException(sprintf('A nickname is at most %d characters.', Account::NICKNAME_MAX_LENGTH));
        }

        $preference->nickname = '' === $nickname ? null : $nickname;

        // The owner's colour, a palette entry, or one of the person's own —
        // the same three the owner has, and refused rather than guessed for
        // anything else, since the value is printed into a style attribute.
        $colour = (string) $request->request->get('colour', '');

        if ('' === $colour) {
            $preference->colorIndex  = null;
            $preference->customColor = null;
        } elseif ('custom' === $colour) {
            $custom = (string) $request->request->get('custom', '');

            if (1 !== preg_match(Account::CUSTOM_COLOR_PATTERN, $custom)) {
                throw new BadRequestHttpException('The colour is not a #rrggbb colour.');
            }

            $preference->colorIndex  = null;
            $preference->customColor = strtolower($custom);
        } else {
            $index = filter_var($colour, FILTER_VALIDATE_INT);

            if (false === $index || 0 > $index || SenderAvatarExtension::ACCOUNT_COLOURS <= $index) {
                throw new BadRequestHttpException('The colour is not one of the account palette.');
            }

            $preference->colorIndex  = $index;
            $preference->customColor = null;
        }

        // The name and signature to send with (#1004), only for a member who
        // may send from the mailbox: the fields are not drawn for anybody
        // else, and what they would set would never be used.
        if (SendRight::None !== $sendMode) {
            // Only senders have a sender name (#1008); a draft-only member's
            // form has no such field, and it stays as it was.
            $senderName = true === $sendMode->sends()
                ? trim((string) $request->request->get('senderName', ''))
                : (string) $preference->senderName;

            if (mb_strlen($senderName) > self::SENDER_NAME_MAX_LENGTH) {
                throw new BadRequestHttpException(sprintf('A sender name is at most %d characters.', self::SENDER_NAME_MAX_LENGTH));
            }

            $preference->senderName = '' === $senderName ? null : $senderName;

            $signature             = $this->signatures->sanitize((string) $request->request->get('signature', ''));
            $preference->signature = '' === trim(strip_tags($signature, '<img>')) ? null : $signature;
        }

        $this->preferences->save($preference);

        return $this->changed($request, 'settings.shared_mailboxes.saved');
    }

    /**
     * Out of the person's sidebar, counts, search and inbox, or back. Refused
     * while an administrator keeps the mailbox always visible.
     */
    #[Route('/{id}/hidden', name: 'hidden', methods: ['POST'])]
    public function hidden(Request $request, Account $account): Response
    {
        [, $preference, $entry] = $this->preferenceOf($account);

        $this->assertCsrf($request, 'shared-mailbox' . $account->id);

        $hide = true === $request->request->getBoolean('hidden');

        if (true === $hide && true === $entry['rights']->alwaysVisible) {
            throw new BadRequestHttpException('This mailbox is always visible.');
        }

        $preference->hidden = $hide;

        // Hidden is out of the inbox too: a mailbox the person cannot see in
        // the sidebar should not fill their inbox either.
        if (true === $hide) {
            $preference->inbox = null;
        }

        $this->preferences->save($preference);

        return $this->changed($request, $hide ? 'settings.shared_mailboxes.hidden_on' : 'settings.shared_mailboxes.hidden_off');
    }

    /** Which of the person's own inboxes lists its mail as well, or none. */
    #[Route('/{id}/inbox', name: 'inbox', methods: ['POST'])]
    public function inbox(Request $request, Account $account): Response
    {
        [$user, $preference, $entry] = $this->preferenceOf($account);

        $this->assertCsrf($request, 'shared-mailbox' . $account->id);

        $id = (int) $request->request->get('inbox', 0);

        if (0 === $id) {
            $preference->inbox = null;
        } else {
            $inbox = $this->inboxes->find($user, $id);

            if (null === $inbox) {
                throw new BadRequestHttpException('That is not one of your inboxes.');
            }

            if (true === $entry['hidden']) {
                throw new BadRequestHttpException('A hidden mailbox is in no inbox.');
            }

            $preference->inbox = $inbox;
        }

        $this->preferences->save($preference);

        return $this->changed($request, null === $preference->inbox ? 'settings.shared_mailboxes.inbox_off' : 'settings.shared_mailboxes.inbox_on');
    }

    /**
     * Whether the mailbox's labels join the person's merged label list while
     * its mail is in one of their inboxes (#1347).
     */
    #[Route('/{id}/labels', name: 'labels', methods: ['POST'])]
    public function labels(Request $request, Account $account): Response
    {
        [, $preference] = $this->preferenceOf($account);

        $this->assertCsrf($request, 'shared-mailbox' . $account->id);

        $preference->showLabels = true === $request->request->getBoolean('show');

        $this->preferences->save($preference);

        return $this->changed($request, $preference->showLabels ? 'settings.shared_mailboxes.labels_on' : 'settings.shared_mailboxes.labels_off');
    }

    /** One place up or down in the person's Shared mailboxes section. */
    #[Route('/{id}/move', name: 'move', methods: ['POST'])]
    public function move(Request $request, Account $account): Response
    {
        [$user] = $this->preferenceOf($account);

        $this->assertCsrf($request, 'shared-mailbox' . $account->id);

        $ids  = array_map(static fn (array $entry): int => (int) $entry['account']->id, $this->preferences->listed($user));
        $at   = (int) array_search((int) $account->id, $ids, true);
        $to   = 'up' === $request->request->get('direction') ? $at - 1 : $at + 1;

        if (0 <= $to && $to < \count($ids)) {
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            $this->preferences->arrange($user, $ids);
        }

        return $this->changed($request, 'settings.shared_mailboxes.moved');
    }

    /**
     * The person, their row for the mailbox, and its entry, or 404.
     *
     * @return array{0: User, 1: SharedMailboxPreference, 2: array{account: Account, rights: \App\Domain\DTO\Mail\MailboxRights, preference: SharedMailboxPreference, hidden: bool}}
     */
    private function preferenceOf(Account $account): array
    {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        foreach ($this->preferences->listed($user) as $entry) {
            if ($entry['account']->id === $account->id) {
                return [$user, $entry['preference'], $entry];
            }
        }

        throw $this->createNotFoundException();
    }

    private function changed(Request $request, string $toast): Response
    {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return $this->render('settings/accounts/_shared.stream.html.twig', ['toastMessage' => $toast]);
    }
}

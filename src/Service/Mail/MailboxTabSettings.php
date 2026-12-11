<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Security\Voter\MailboxVoter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Whose inbox tab settings a request changes (#1096).
 *
 * The reader's own, unless it names an organisation mailbox in `?mailbox=`:
 * then the mailbox's, which are its holder's, and only for somebody with
 * Manage on it. Everybody who opens the mailbox sees the tabs those settings
 * make. The sorting and tab endpoints ask here rather than reading
 * getUser(), so one set of endpoints serves both cards.
 */
final readonly class MailboxTabSettings
{
    public function __construct(
        private AccountRepository $accounts,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    /**
     * @return array{0: User, 1: ?Account} whose settings, and the mailbox when they are one's
     *
     * @throws AccessDeniedException for a mailbox that is not an organisation's or not the reader's to manage
     */
    public function ownerFor(Request $request, User $reader): array
    {
        $id = $request->query->getInt('mailbox');

        if (0 === $id) {
            return [$reader, null];
        }

        $mailbox = $this->accounts->find($id);
        $holder  = $mailbox?->usr;

        if (null === $mailbox || null === $holder || false === $mailbox->isOrganisation
            || false === $this->authorization->isGranted(MailboxVoter::MANAGE, $mailbox)) {
            throw new AccessDeniedException('Not a mailbox whose tabs you manage.');
        }

        return [$holder, $mailbox];
    }
}

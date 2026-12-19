<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Service\Mail\MailboxAccess;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `mailbox_rights(account)`: what the reader may do with a mailbox (#597), so
 * a template draws only the actions the server would carry out.
 *
 * The same answer MailboxVoter gives, from the same per-request memo: free for
 * the reader's own mailboxes, one read per shared one however many rows ask.
 * Drawing is not the guard — every route checks again.
 */
final class MailboxRightsExtension extends AbstractExtension
{
    public function __construct(
        private readonly MailboxAccess $access,
        private readonly Security      $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('mailbox_rights', $this->rights(...)),
        ];
    }

    public function rights(?Account $account): MailboxRights
    {
        if (null === $account) {
            return MailboxRights::none();
        }

        return $this->access->rightsForReader($this->security->getUser(), $account);
    }
}

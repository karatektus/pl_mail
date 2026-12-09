<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\DTO\Mail\MailboxRights;
use App\Entity\Mail\Account;
use App\Entity\Mail\SharedMailboxPreference;
use App\Entity\Mail\UnifiedInbox;
use App\Entity\User\User;
use App\Service\Mail\SharedMailboxPreferences;
use App\Service\Mail\UnifiedInboxes;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * The reader's shared mailboxes with their own settings for each (#1000), for
 * Settings → Accounts → Shared with you and for whether that card is offered.
 */
final class SharedMailboxExtension extends AbstractExtension
{
    public function __construct(
        private readonly SharedMailboxPreferences $preferences,
        private readonly UnifiedInboxes           $inboxes,
        private readonly Security                 $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('shared_mailbox_entries', $this->entries(...)),
            new TwigFunction('shared_mailbox_inboxes', $this->inboxes(...)),
        ];
    }

    /** @return list<array{account: Account, rights: MailboxRights, preference: SharedMailboxPreference, hidden: bool}> */
    public function entries(): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->preferences->listed($user) : [];
    }

    /**
     * The reader's own inboxes a shared mailbox can be put in, Other included:
     * it is an inbox like the rest when it is shown.
     *
     * @return list<UnifiedInbox>
     */
    public function inboxes(): array
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->inboxes->all($user) : [];
    }
}

<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\User\User;
use App\Repository\User\Group\GroupRepository;
use App\Service\Oidc\OidcIdentity;
use App\Service\Oidc\OidcSettings;
use Doctrine\ORM\EntityManagerInterface;
use App\Service\Crypto\MailboxKeys;
use Psr\Log\LoggerInterface;

/**
 * Brings a person's memberships of the groups that follow single sign-on in
 * line with what the provider just said about them (#979).
 *
 * At every sign-in through the provider, and only then. The provider has no
 * way to tell plMail that somebody left a group in between, so a person who
 * is moved out of "support" at the provider keeps the group here until their
 * next sign-in. docs/features/admin.md says so; the way to take somebody's
 * access away at once is to suspend them, not to wait for the provider.
 *
 * Runs whatever team features says. Groups are kept while the switch is off
 * and only stop counting (UserGroups), so keeping them current costs nothing
 * and means turning team features on finds them right.
 *
 * Groups whose members are chosen by hand are never touched.
 */
final readonly class GroupSync
{
    public function __construct(
        private GroupRepository        $groups,
        private OidcSettings           $settings,
        private EntityManagerInterface $entityManager,
        private LoggerInterface        $logger,
        private MailboxKeys            $mailboxKeys,
    ) {
    }

    public function syncFromSignIn(User $user, OidcIdentity $identity): void
    {
        if (null === $identity->groups) {
            $claim = $this->settings->current()->groupsClaim;

            // Configured but not sent is worth a line in the log: it is the
            // state a missing scope or mapper at the provider produces, and
            // nothing on screen would say so.
            if ('' !== $claim) {
                $this->logger->warning('Single sign-on sent no "{claim}" claim; group memberships left as they were', [
                    'claim' => $claim,
                    'user'  => $user->id,
                ]);
            }

            return;
        }

        $changed = false;

        foreach ($this->groups->findFollowingSso() as $group) {
            $changed = (true === $group->matchesClaim($identity->groups)
                ? $group->addMember($user)
                : $group->removeMember($user)) || $changed;
        }

        if (true === $changed) {
            $this->entityManager->flush();

            // A group left takes its mailboxes' keys with it (#1032). One
            // joined waits for an admin to hand them over: nobody's browser
            // that holds them is here.
            $this->mailboxKeys->prune();

            $this->logger->info('Synced group memberships from single sign-on', [
                'user'   => $user->id,
                'groups' => $identity->groups,
            ]);
        }
    }
}

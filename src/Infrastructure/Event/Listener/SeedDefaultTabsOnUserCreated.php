<?php

declare(strict_types=1);

namespace App\Infrastructure\Event\Listener;

use App\Domain\Enum\Mail\DefaultTab;
use App\Entity\Mail\InboxCategory;
use App\Entity\User\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Gives every new reader their default tabs.
 *
 * THE ROWS ARE THE TABS. Without them a reader has no Primary row, and Primary
 * is not decoration: it is the tab the settings page fixes at the top, the key
 * `primary` resolves to, and the fallback the assistant files unmatched mail
 * into. A reader created after the seeding migration ran had none of it — the
 * settings page threw on a null id, and the assistant's answer pointed at no
 * row.
 *
 * A listener rather than a line in each path that creates a user (setup, the
 * admin form, single sign-on, the backup restorer, the demo provisioner), for
 * the reason WhatsNewFirstSighting gives: a sixth path would not have the line.
 *
 * onFlush, not postPersist: postPersist runs while the insert is being
 * executed, and an entity persisted there waits for the NEXT flush — so a
 * request that creates a user and then renders would still see them with no
 * tabs. Here the rows join the very flush that inserts the user, and a reader
 * is never momentarily a reader without tabs.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class SeedDefaultTabsOnUserCreated
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em  = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        $arriving = $uow->getScheduledEntityInsertions();

        foreach ($arriving as $entity) {
            if (false === $entity instanceof User) {
                continue;
            }

            if (true === $this->arrivesWithTabs($entity, $arriving)) {
                continue;
            }

            foreach (DefaultTab::cases() as $tab) {
                $category = InboxCategory::fromDefault($tab, $entity);

                $em->persist($category);
                $uow->computeChangeSet($em->getClassMetadata(InboxCategory::class), $category);
            }
        }
    }

    /**
     * Whether the flush already brings this user their BUILT-IN rows.
     *
     * The backup restorer is the case: it creates the categories its file
     * carries in the same flush as the reader, and a restored reader must get
     * exactly those — not those plus a second set of the defaults.
     *
     * A FILE WRITTEN BEFORE THIS FEATURE CARRIES NO BUILT-IN ROWS AT ALL (the
     * export predates `provider_key`), and such a reader still needs Primary:
     * without it the settings page builds a rename URL with no id, and there is
     * nothing for mail that matches no tab to land in. So the question is not
     * "does any row arrive" but "does PRIMARY arrive".
     *
     * @param list<object> $arriving
     */
    private function arrivesWithTabs(User $user, array $arriving): bool
    {
        foreach ($arriving as $entity) {
            if ($entity instanceof InboxCategory && $entity->usr === $user && true === $entity->isPrimary) {
                return true;
            }
        }

        return false;
    }
}

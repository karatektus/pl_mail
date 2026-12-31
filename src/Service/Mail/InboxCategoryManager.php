<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Domain\Enum\AppLocale;
use App\Domain\Enum\Job\JobKind;
use App\Domain\Enum\Mail\DefaultTab;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Exception\InvalidInboxCategoryException;
use App\Entity\Job\BackgroundJob;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\ResortMailboxMessage;
use App\Infrastructure\Messaging\Message\ResortRemovedCategoryMessage;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Repository\Mail\MessageThread\MessageThreadCategoryRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Making, renaming and removing the inbox tabs a reader made themselves.
 *
 * NAMES ARE CHECKED HERE, NOT BY A CONSTRAINT. Per reader and without regard to
 * case, which an index cannot say in Doctrine attributes (see InboxCategory),
 * and a built-in tab's name is refused outright: a strip with two tabs both
 * called Promotions, or one a reader typed beside the real one, is a strip
 * nobody can trust. The built-ins are refused by every name they go by: the
 * value the enum stores and the label each interface language shows, since a
 * German reader's "Werbung" beside the built-in Werbung is the same two tabs
 * called the same thing — and a household where one person reads German and
 * another English shares an installation, not a language.
 *
 * REMOVAL DOES WHAT THE DATABASE CANNOT. The two columns that file mail under a
 * category are ON DELETE SET NULL, so the foreign keys un-file the mail and the
 * conversations on their own. They cannot clear a PIN. A conversation the reader
 * dragged into the category carries MessageThread::$categoryPinnedAt, every
 * recompute skips a pinned thread, and once its category was gone it would
 * stay pinned to nothing for ever — filed in no tab of the reader's, never
 * resolved again, and nothing on screen to say why. So the pins of everything
 * in the category are cleared first, in the same transaction.
 *
 * A thread pinned to a BUILT-IN tab, or to another of the reader's categories,
 * is not touched: it was never pinned to this one.
 */
final readonly class InboxCategoryManager
{
    public function __construct(
        private InboxCategoryRepository $categories,
        private MessageThreadCategoryRepository $messageThreadCategoryRepository,
        private EntityManagerInterface $em,
        private TranslatorInterface $translator,
        private \App\Jmap\State\StateManager $stateManager,
        private InboxTabChanges $tabChanges,
        private MessageBusInterface $bus,
    ) {
    }

    /**
     * @throws InvalidInboxCategoryException
     */
    public function create(User $owner, string $name, ?string $description = null): InboxCategory
    {
        $category              = new InboxCategory();
        $category->usr         = $owner;
        $category->name        = $this->validName($owner, $name, null);
        $category->description = $this->validDescription($description);

        // A BUILT-IN THE READER REMOVED COMES BACK AS ITSELF. Naming a new tab
        // "Promotions" should restore Promotions — its key, its provider label
        // and its place among the built-ins — rather than mint a tab of the
        // reader's own that merely shares the word and receives none of the
        // mail Gmail labels. Its description is the reader's, falling back to
        // the shipped one when they leave the box empty.
        $restored = $this->removedBuiltInNamed($owner, $category->name);

        if (null !== $restored) {
            $category->providerKey = $restored->value;
            $category->isPrimary   = $restored->isPrimary();
            $category->description ??= $restored->shippedDescription();

            $owner->categorySorting->switchOff(array_values(array_filter(
                $owner->categorySorting->switchedOff(),
                static fn (MessageCategory $off): bool => $off !== $restored->category(),
            )));
        }

        $this->em->persist($category);
        $this->em->flush();

        // The id exists only now, and so does the key a phone knows it by.
        $this->tabChanges->created($owner, [$category->tabKey()]);
        $this->em->flush();

        // A RESTORED BUILT-IN HAS MAIL WAITING. Everything that arrived while
        // the tab was gone was folded onto Primary at ingest — the rules read
        // "switched off" and moved on — and the evidence that would put it back
        // (the Gmail label, an unsubscribe header) is still on the rows, but
        // nothing re-reads it on its own. Without this the reader gets their tab
        // back half empty while the mail they expected sits in Primary.
        if (null !== $restored) {
            $this->bus->dispatch(new ResortMailboxMessage((int) $owner->id));
        }

        return $category;
    }

    /**
     * @throws InvalidInboxCategoryException
     */
    public function rename(InboxCategory $category, string $name, ?string $description = null): void
    {
        // Primary is the only name that is fixed: it is where everything that
        // matched nothing lands, and the inbox opens on it. Every other tab's
        // name is the reader's, built-in or not — the KEY stays the enum word
        // whatever they call it, so a provider label and a JMAP client still
        // name the same tab.
        if (true !== $category->isPrimary) {
            $category->name = $this->validName($category->usr, $name, $category);
        }

        $category->description = $this->validDescription($description);

        $this->tabChanges->updated($category->usr, [$category->tabKey()]);
        $this->em->flush();
    }

    /**
     * A description, trimmed and size-checked, or null.
     *
     * NULL IS NOT AN ERROR: a tab nobody describes is simply never chosen by
     * the assistant, which is what every tab was before descriptions existed.
     * An empty box means that.
     */
    private function validDescription(?string $description): ?string
    {
        $description = trim((string) preg_replace('/^\s+|\s+$/u', '', (string) $description));

        if ('' === $description) {
            return null;
        }

        if (mb_strlen($description) > InboxCategory::DESCRIPTION_MAX_LENGTH) {
            throw new InvalidInboxCategoryException('settings.categories.error.description_too_long');
        }

        return $description;
    }

    /**
     * Remove the category, un-file everything in it and free the pins into it —
     * and queue putting the conversations it held back in the tab they belong
     * in (#672).
     *
     * The tab goes now; the re-sort is a job. Re-sorting is one conversation at
     * a time with a change record for the apps each, and a category of years of
     * newsletters is tens of thousands of them: measured at about a third of a
     * millisecond each, enough to take a big category past PHP's thirty seconds
     * — and the removal with it, since it all ran in one transaction. Until the
     * job reaches them the conversations sit in whichever built-in tab they last
     * had, which is where they were before they were filed here anyway.
     *
     * @return BackgroundJob|null the re-sort, or null when there was nothing in the category
     */
    public function remove(InboxCategory $category): ?BackgroundJob
    {
        // PRIMARY IS THE ONE TAB THAT CANNOT GO: everything that matches no
        // other tab falls in it, and the inbox opens on it.
        if (true === $category->isPrimary) {
            throw new InvalidInboxCategoryException('settings.categories.error.primary_fixed');
        }

        $owner = $category->usr;
        $name  = $category->name;

        $held = $this->em->wrapInTransaction(function () use ($category): array {
            // Recorded while the id is still there to be named.
            $this->tabChanges->destroyed($category->usr, [$category->tabKey()]);

            // Its key leaves the stored order too, so the order never names
            // a tab that is gone — InboxTabs would skip it, but a restore or
            // a later category could otherwise read it.
            $category->usr->categorySorting->arrange(array_values(array_diff(
                $category->usr->categorySorting->tabOrder,
                [$category->tabKey()],
            )));

            // Taken BEFORE the delete, because the delete is what empties the
            // column this is read from.
            $held = $this->messageThreadCategoryRepository->findIdsInUserCategory((int) $category->id);

            $this->messageThreadCategoryRepository->unpinFromUserCategory((int) $category->id);

            // The foreign keys un-file the rows; what is already loaded in this
            // request still points at the category, and the next flush would
            // try to write the reference back. Mirrored here.
            $loaded = $this->em->getUnitOfWork()->getIdentityMap();

            foreach ($loaded[MessageThread::class] ?? [] as $thread) {
                if ($thread instanceof MessageThread && $thread->userCategory === $category) {
                    $thread->userCategory = null;
                }
            }

            foreach ($loaded[Message::class] ?? [] as $message) {
                if (false === $message instanceof Message) {
                    continue;
                }

                if ($message->ruleCategory === $category) {
                    $message->ruleCategory = null;
                }

                // The assistant's own answer points at the same row, and a
                // message already loaded would write the deleted id back on the
                // next flush — a foreign key error, or a reference to a tab
                // that no longer exists.
                if ($message->aiCategoryTab === $category) {
                    $message->aiCategoryTab = null;
                    $message->aiTabDecides  = false;
                }
            }

            $this->em->remove($category);
            $this->em->flush();

            return $held;
        });

        // THE ROW IS GONE, so the word it answered to is switched off. A
        // built-in removed by the reader must not come back as the rules'
        // answer for the next Gmail label that names it — MessageCategorizer
        // folds a switched-off category onto Primary, and InboxTabs draws no
        // tab for it, so the mail arrives in Primary.
        $provider = null === $category->providerKey ? null : MessageCategory::tryFrom($category->providerKey);

        if (null !== $provider && MessageCategory::Primary !== $provider) {
            // Merged, not replaced: switchOff() sets the whole list, and the
            // reader's other switched-off tabs are not this one's business.
            // Deduplicated BY VALUE, not with array_unique() — that one compares
            // the entries as strings, and an enum case has no __toString().
            $off = $category->usr->categorySorting->switchedOff();

            if (false === in_array($provider, $off, true)) {
                $off[] = $provider;
            }

            $category->usr->categorySorting->switchOff($off);

            $this->em->flush();
        }

        if ([] === $held) {
            return null;
        }

        // Freed is not the same as resolved. A conversation dragged into the
        // category kept whatever built-in category it had when it was dragged,
        // and with its pin gone nothing would look at it again until its next
        // message — it would sit in a stale tab for days, in the one place this
        // removal was meant to put right. The foreign keys have already emptied
        // the verdicts, and nothing in the database now says which
        // conversations these were — so the list travels on the job.
        $job       = new BackgroundJob($owner, JobKind::ResortRemovedCategory);
        $job->view = [
            'scope'      => 'category',
            'value'      => '',
            'unreadOnly' => false,
            'name'       => $name,
            'threadIds'  => array_values(array_map(intval(...), $held)),
        ];

        $this->em->persist($job);
        $this->em->flush();

        $this->bus->dispatch(new ResortRemovedCategoryMessage((int) $job->id));

        return $job;
    }

    /**
     * Resolve these conversations' tabs from their messages, and tell the apps
     * about the ones that moved. ResortRemovedCategoryHandler runs it a batch
     * at a time.
     *
     * @param list<int> $threadIds
     *
     * @return int how many moved
     */
    public function resort(array $threadIds): int
    {
        $moved = 0;

        foreach ($this->messageThreadCategoryRepository->recomputeCategoriesForThreads($threadIds) as $accountId => $threads) {
            $this->stateManager->recordThreadsTouched($accountId, $threads);
            $moved += count($threads);
        }

        $this->em->flush();

        return $moved;
    }

    /** Whether the reader still has this built-in as a tab. */
    private function hasBuiltIn(User $owner, DefaultTab $tab): bool
    {
        foreach ($this->categories->findForUserOrdered($owner) as $existing) {
            if ($existing->providerKey === $tab->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * The built-in whose word or label this name is, when the reader no longer
     * has it.
     *
     * Only a REMOVED one: while it is a tab they have, its name is taken and
     * validName() has already refused the word.
     */
    private function removedBuiltInNamed(User $owner, string $name): ?DefaultTab
    {
        $present = [];

        foreach ($this->categories->findForUserOrdered($owner) as $existing) {
            if (null !== $existing->providerKey) {
                $present[$existing->providerKey] = true;
            }
        }

        $wanted = mb_strtolower($name);

        foreach (DefaultTab::cases() as $tab) {
            if (true === isset($present[$tab->value])) {
                continue;
            }

            if (true === $tab->isPrimary()) {
                continue;
            }

            if ($wanted === mb_strtolower($tab->shippedName())) {
                return $tab;
            }

            foreach (AppLocale::cases() as $locale) {
                $label = $this->translator->trans('tabs.' . $tab->value, [], 'messages', $locale->value);

                if ($wanted === mb_strtolower($label)) {
                    return $tab;
                }
            }
        }

        return null;
    }

    /**
     * The built-in whose stored value or interface label this name is, if any.
     *
     * Its own method rather than a bool, because two callers ask the same
     * question and want different halves of it: validName() wants to know
     * whether the tab is still the reader's, create() which tab to restore.
     */
    private function builtInNamed(string $name): ?DefaultTab
    {
        $wanted = mb_strtolower($name);

        foreach (DefaultTab::cases() as $tab) {
            if ($wanted === $tab->value) {
                return $tab;
            }

            if ($wanted === mb_strtolower($tab->shippedName())) {
                return $tab;
            }

            foreach (AppLocale::cases() as $locale) {
                $label = $this->translator->trans('tabs.' . $tab->value, [], 'messages', $locale->value);

                if ($wanted === mb_strtolower($label)) {
                    return $tab;
                }
            }
        }

        return null;
    }

    private function validName(User $owner, string $name, ?InboxCategory $renaming): string
    {
        // Unicode whitespace both ends: a name pasted with a non-breaking space
        // would otherwise be a tab nobody can tell from its neighbour.
        $name = (string) preg_replace('/^\s+|\s+$/u', '', $name);

        if ('' === $name) {
            throw new InvalidInboxCategoryException('settings.categories.error.empty');
        }

        if (mb_strlen($name) > InboxCategory::NAME_MAX_LENGTH) {
            throw new InvalidInboxCategoryException('settings.categories.error.too_long');
        }

        // A BUILT-IN'S WORD IS TAKEN WHILE THE READER HAS THAT TAB, in any
        // interface language: the strip would otherwise draw two tabs with one
        // name. Once they have removed it the word is free — and create()
        // reads it as "bring that built-in back", see removedBuiltInNamed().
        //
        // A built-in RENAMING ITSELF is exempt: calling Promotions "Promotions"
        // is not an ambiguity, and the guard used to refuse it.
        if (null === $renaming?->providerKey) {
            $claimed = $this->builtInNamed($name);

            if (null !== $claimed && true === $this->hasBuiltIn($owner, $claimed)) {
                throw new InvalidInboxCategoryException('settings.categories.error.reserved');
            }
        }

        foreach ($this->categories->findForUserOrdered($owner) as $existing) {
            if ($existing === $renaming) {
                continue;
            }

            if (mb_strtolower($existing->name) === mb_strtolower($name)) {
                throw new InvalidInboxCategoryException('settings.categories.error.taken');
            }
        }

        return $name;
    }
}

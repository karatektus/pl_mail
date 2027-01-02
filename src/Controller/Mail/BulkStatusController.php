<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Domain\DTO\Mail\InboxTab;
use App\Domain\Enum\Job\JobKind;
use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\ListLevel;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Exception\LabelRowFilingRefused;
use App\Entity\Job\BackgroundJob;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\Mail\InboxCategory;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\RunBulkStatusMessage;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\InboxCategory\InboxCategoryRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Security\Voter\LabelVoter;
use App\Security\Voter\MailboxVoter;
use App\Security\Voter\OwnershipVoter;
use App\Service\Label\LabelRowFiling;
use App\Service\Label\LabelForMailbox;
use App\Service\Mail\AllMailView;
use App\Service\Mail\DiscardedView;
use App\Service\Mail\DraftsView;
use App\Service\Mail\InboxTabs;
use App\Service\Mail\ListViewResolver;
use App\Service\Mail\MailPlacement;
use App\Service\Mail\MessagePurger;
use App\Service\Mail\MoveToService;
use App\Service\Mail\StatusUndoService;
use App\Service\Mail\ThreadPinService;
use App\Service\Mail\ThreadSnoozeService;
use App\Service\Mail\ThreadStatusUpdater;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Bulk mail actions — one request for a whole selection.
 *
 * Its own controller rather than another route on ThreadStatusController,
 * because that one is prefixed `/status/{type}/{id}` and every route on it is
 * about ONE conversation named in the path. A bulk action is about a set named
 * in the body, and hanging it off that prefix would have produced
 * `/status/thread/17/bulk/archive` — a URL that names a conversation it does
 * not act on.
 */
#[Route('/status/bulk', name: 'app_status_bulk_')]
#[IsGranted('ROLE_USER')]
final class BulkStatusController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    /**
     * The actions that refuse a whole-view selection.
     *
     * Most of them are a drop target and nothing else: a drag names the
     * rows it is carrying, so "everything in this view" is not a shape any of
     * them can arrive in. Spelled as a list rather than inline so the guard
     * below and this reasoning stay in one place as they are joined.
     *
     * `label` is absent since #804: the toolbar's label menu is its second
     * caller, the toolbar can select a whole view, and JobKind::Label and
     * ::Unlabel run it — refusing it left "Label as" labelling the page on
     * screen under a banner saying every conversation was selected.
     * `move-to` is absent for the same reason, and JobKind::MoveTo runs it.
     * Star and Pin stay: the toolbar greys them out for a whole view.
     *
     * `purge` is not in it either: emptying Spam or the bin is a whole view
     * by definition. What it may be a whole view OF is PURGEABLE_VIEWS below.
     *
     * @var list<string>
     */
    private const array EXPLICIT_ONLY = ['move', 'category', 'star', 'pin'];

    /**
     * What filing $thread under the reader's $tab writes: the entity for a
     * custom tab, the enum for a built-in one (setCategory() takes either).
     *
     * An organisation mailbox's conversation goes into the mailbox's tab of
     * the same name, its holder's (#1096); refused when it has none. Anybody
     * else's into the reader's own, never into a shared mailbox's tab,
     * which is shown in their inbox but is not theirs to file into.
     */
    private function tabTarget(MessageThread $thread, InboxTab $tab, User $user): InboxCategory|MessageCategory
    {
        $holder = true === $thread->account?->isOrganisation ? $thread->account->usr : null;
        $tab    = null !== $holder ? $this->inboxTabs->counterpart($holder, $tab) : ($tab->shared ? null : $tab);
        $target = match (true) {
            null === $tab        => null,
            $tab->isCustom()     => $this->inboxCategories->find((int) $tab->categoryId),
            default              => $tab->builtIn,
        };

        if (null === $target) {
            throw $this->createAccessDeniedException('Unknown inbox category.');
        }

        return $target;
    }

    /**
     * The views a delete for good may take whole.
     *
     * Spam and the bin, and nothing else: they are the two lists that hold only
     * mail already thrown away once, so "everything in this view" cannot reach
     * mail that was not. A search, a label or the inbox can, which is why an
     * explicit selection there is checked message by message and a whole view
     * is refused before a job exists.
     *
     * @var list<string>
     */
    private const array PURGEABLE_VIEWS = ['spam', 'trash'];

    public function __construct(
        private readonly MessageThreadRepository $threadRepository,
        private readonly MessageRepository       $messageRepository,
        private readonly LabelRepository         $labelRepository,
        private readonly ThreadStatusUpdater     $status,
        private readonly EntityManagerInterface  $entityManager,
        private readonly MessageBusInterface     $bus,
        private readonly ThreadSnoozeService     $snoozeService,
        private readonly MoveToService           $moveTo,
        private readonly LabelForMailbox         $labelsForMailbox,
        private readonly StatusUndoService       $undo,
        private readonly MessagePurger           $purger,
        private readonly MailPlacement           $placement,
        private readonly InboxTabs               $inboxTabs,
        private readonly InboxCategoryRepository $inboxCategories,
        private readonly AccountRepository       $accountRepository,
        private readonly DraftsView              $draftsView,
        private readonly DiscardedView           $discardedView,
        private readonly ThreadPinService        $pins,
        private readonly TranslatorInterface     $translator,
        private readonly LabelRowFiling          $rowFiling,
    ) {
    }

    /**
     * Asks before a move makes folders (#1347): which accounts have no folder
     * of the name, said before anything is made there. Opened in the app's
     * dialog by the stream askToMakeFolders() answers the move with; its two
     * buttons post the same move back, saying whether to make them.
     */
    #[Route('/move-to/folders', name: 'folders', methods: ['GET'])]
    public function folders(Request $request): Response
    {
        $target = $this->labelRepository->find($request->query->getInt('labelId'));

        if (null === $target || null !== $target->role) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(LabelVoter::SEE, $target);

        $accounts = [];

        foreach ($request->query->all('accounts') as $id) {
            $account = $this->accountRepository->find((int) $id);

            if (null === $account) {
                throw $this->createNotFoundException();
            }

            $this->denyAccessUnlessGranted(MailboxVoter::ORGANIZE, $account);
            $accounts[] = $account;
        }

        return $this->render('thread/status/_make_folders.html.twig', [
            'target'   => $target,
            'accounts' => $accounts,
            'ids'      => array_map(intval(...), $request->query->all('ids')),
            'type'     => 'message' === $request->query->getString('type') ? 'message' : 'thread',
            'scope'    => $request->query->getString('scope'),
            'value'    => $request->query->getString('value'),
        ]);
    }

    /**
     * One request for a whole selection, and for a whole view.
     *
     * The toolbar used to post once per conversation, in parallel. That is fine
     * for the fifty rows a page can hold and impossible for what was asked for
     * — "select everything in this folder" over a bin holding two hundred would
     * have opened two hundred connections, and a real mailbox is worse.
     *
     * It also could not answer the other half of what the list needs. Each of
     * those responses redrew its own row, so the pager kept saying "1–5 of 5"
     * over four rows and an emptied list never showed its empty state: nothing
     * in a per-row stream knows what the list as a whole now looks like. This
     * answers with the list frame, once, which is the only thing that does.
     *
     * @see ListViewResolver for why the view arrives as a named scope rather
     *      than as the URL the user is on — it is resolved by
     *      RunBulkStatusHandler now, where the work happens.
     */
    #[Route('/{action}', name: 'run', methods: ['POST'], requirements: ['action' => 'archive|trash|read|restore|snooze|move|move-to|label|category|star|pin|purge'])]
    public function bulk(Request $request, string $action): Response
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user = $this->getUser();

        // Delete forever is the user's switch (Settings → Inbox → Disposal),
        // enforced here and not only by the toolbar that draws the button: the
        // same rule ThreadStatusController::purge keeps for a single row.
        if ('purge' === $action && false === $user->deleteNowButtons) {
            throw $this->createAccessDeniedException('Deleting for good is switched off in Settings → Inbox → Disposal.');
        }

        // JSON from the toolbar and the menus; a form from the dialog that
        // asks before folders are made for a move (askToMakeFolders()).
        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : $request->request->all();

        // Started from All Mail (LabelRole::AllMail): archived or snoozed, a
        // conversation is still in that list, so its row is redrawn rather
        // than taken away — and drawn with the account dot only in the list
        // across every account. Presentation only; every thread below is
        // authorised on its own.
        $fromAllMail = AllMailView::names((string) ($body['scope'] ?? ''));
        $unifiedRows = false === $fromAllMail || AllMailView::isUnified((string) ($body['value'] ?? ''));

        // Only a drag posts move or category, and a drag carries
        // the rows it picked up. There is no "select every conversation in this view and
        // drop it" gesture, so the whole-view path below has no caller for
        // these (nor for star and pin, which the toolbar greys out for a
        // whole view) and no JobKind to run them under — JobKind::forAction()
        // would throw for them, deep inside startJob(). Refused here instead,
        // where the reason is legible.
        if (true === ($body['all'] ?? false) && true === in_array($action, self::EXPLICIT_ONLY, true)) {
            throw $this->createAccessDeniedException(
                sprintf('The "%s" action takes an explicit list of conversations.', $action),
            );
        }

        // A view the worker cannot resolve is refused here, while somebody is
        // waiting for the answer. Accepted, it became a job over no
        // conversations that finished as Done: "Started moving to bin" and
        // then nothing, with no error anywhere — which is what "select all"
        // on a search did before it had a scope of its own (#711).
        if (true === ($body['all'] ?? false) && false === ListViewResolver::names((string) ($body['scope'] ?? ''))) {
            throw $this->createAccessDeniedException(
                sprintf('"%s" is not a list a whole-view action can act on.', (string) ($body['scope'] ?? '')),
            );
        }

        // Emptying Spam or the bin, and only those — see PURGEABLE_VIEWS. The
        // worker checks each conversation again before it removes one, so this
        // is the legible refusal and not the only one.
        if ('purge' === $action
            && true === ($body['all'] ?? false)
            && false === in_array((string) ($body['scope'] ?? ''), self::PURGEABLE_VIEWS, true)
        ) {
            throw $this->createAccessDeniedException('Only Spam and the bin can be emptied for good.');
        }

        // Resolved and refused ahead of the whole-view hand-off below as well
        // as ahead of the inline path, because this is the one payload-carrying
        // action that can take either: a job started for a label that is
        // somebody else's would fail in a worker, minutes later, in a log.
        $target = null;

        if ('move-to' === $action) {
            // The Inbox, Spam and Trash rows name a role rather than an id —
            // see MoveToService::systemTarget() for why they cannot rely on
            // one. Everything else is a label the user made, by id.
            $target = '' !== (string) ($body['role'] ?? '')
                ? $this->moveTo->systemTarget($user, (string) $body['role'])
                : $this->labelRepository->find((int) ($body['labelId'] ?? 0));

            if (null === $target) {
                throw $this->createAccessDeniedException('Unknown destination label.');
            }

            // Seen is enough for a custom label: it names the path (#1347).
            $this->denyAccessUnlessGranted(null === $target->role ? LabelVoter::SEE : LabelVoter::USE, $target);

            // The picker offers the Inbox, the user's labels, Spam and Trash.
            // MoveToService::accepts() is that list for a caller that is not
            // the picker.
            if (false === $this->moveTo->accepts($target)) {
                throw $this->createAccessDeniedException(
                    sprintf('Mail cannot be moved to %s.', $target->role?->value),
                );
            }
        }

        // The label of a whole-view "Label as" (#804), checked as the inline
        // branch below checks it — a job started for a label that is somebody
        // else's, or for Inbox, would otherwise fail in a worker.
        if ('label' === $action && true === ($body['all'] ?? false)) {
            $target = $this->labelRepository->find((int) ($body['labelId'] ?? 0));

            if (null === $target) {
                throw $this->createAccessDeniedException('Unknown label.');
            }

            // Seen is enough for a custom label: it names the path (#1347).
            $this->denyAccessUnlessGranted(null === $target->role ? LabelVoter::SEE : LabelVoter::USE, $target);

            if (true === $target->isSystem) {
                throw $this->createAccessDeniedException('System state is moved into, not labelled with.');
            }
        }

        // A WHOLE VIEW GOES TO A WORKER. An explicit list of ids does not.
        //
        // The two are different sizes by construction: a list of ids comes from
        // rows on screen and is bounded by the page, while a view selection is
        // however much mail the user has. Doing the second one inline is what
        // produced `Maximum execution time of 30 seconds exceeded` on a mailbox
        // with five thousand unread — every thread hydrated, every message
        // loaded, an ownership check apiece, inside a request with thirty
        // seconds to live. The user got a broken page and no way to tell how
        // much of it had happened.
        //
        // The small case stays inline deliberately. It is the common one, it
        // finishes in milliseconds, and answering it with "started" instead of
        // the result would make every ordinary archive feel slower.
        if (true === ($body['all'] ?? false)) {
            return $this->startJob($user, $action, $body, $target?->id);
        }

        // THE DROP PAYLOADS ARE READ AND REFUSED BEFORE ANY WORK IS DONE.
        //
        // Both used to be resolved down where they are used, which put them
        // after the "nothing was selected" early return — so a request naming a
        // category that does not exist answered 200 as long as its id list was
        // empty. That is the difference between a route that refuses bad input
        // and one that refuses it only when it happens to have something to do.
        $category    = null;
        $destination = null;

        if ('category' === $action) {
            // Resolved against THIS reader's own tabs as well as the five, and
            // a key that is somebody else's category is refused exactly like a
            // made-up one: see InboxTabs::resolve().
            $category = $this->inboxTabs->resolve($user, (string) ($body['category'] ?? ''));

            // A refusal, where MailController falls back to Primary on the same
            // input. The difference is what the two are: `?tab=` is
            // a URL somebody may have mistyped, and showing them the inbox is
            // the kind answer. This is a write, and "filed it under Primary
            // because I did not recognise what you asked for" is not something
            // an interface should do quietly.
            // A shared mailbox's tab (#1096) is filed into only for that
            // mailbox's own conversations: see tabTargets().
            if (null === $category) {
                throw $this->createAccessDeniedException('Unknown inbox category.');
            }
        }

        if ('move' === $action) {
            $destination = $this->labelRepository->find((int) ($body['labelId'] ?? 0));

            if (null === $destination) {
                throw $this->createAccessDeniedException('Unknown destination folder.');
            }

            $this->denyAccessUnlessGranted(LabelVoter::USE, $destination);

            // Sent, Drafts and Snoozed are not places mail can be filed —
            // LabelRole::acceptsMoves() holds the whole argument. The sidebar
            // renders no drop target for them, and this is the other half of
            // that: a rule stated only in a template is a rule the next caller
            // does not have.
            $role = $destination->role;

            if (null !== $role && false === $role->acceptsMoves()) {
                throw $this->createAccessDeniedException(
                    sprintf('Mail cannot be moved into %s.', $role->value),
                );
            }
        }

        // THE ROWS ARE CONVERSATIONS — OR, IN THE EMAIL LIST, EMAILS (#615).
        //
        // The list says which. With conversation view off its rows carry
        // email ids, and reading those as conversation ids would act on other
        // mail entirely. Every row is authorised on its own below, whichever
        // kind it is, so `type` decides only how the ids are read.
        //
        // $threads stays the conversations involved either way, for the one
        // action that is a conversation's at both levels: the category tab.
        $emailRows = 'message' === ($body['type'] ?? 'thread');
        $ids       = array_map(intval(...), (array) ($body['ids'] ?? []));

        if (true === $emailRows) {
            /** @var list<Message> $emails */
            $emails  = $this->messageRepository->findBy(['id' => $ids]);
            $threads = self::threadsOf($emails);
            $rows    = $emails;
        } else {
            $emails  = [];
            $threads = $this->threadRepository->findBy(['id' => $ids]);
            $rows    = $threads;
        }

        // Grouped by account, and that is not an optimisation.
        // ThreadStatusUpdater resolves the destination label and its IMAP
        // folder from the FIRST message's account — which is right for every
        // caller that names one conversation, and wrong for a selection
        // spanning two mailboxes: everything would be filed into the first
        // account's Archive. One call per account keeps each resolution
        // correct, and there are rarely more than three.
        $byAccount = [];

        // The same messages, ungrouped: what an Undo has to remember is the
        // selection as a whole, whichever account each part of it is on.
        $selected = [];

        // Delete in a Drafts list takes the drafts, not the conversations they
        // answer, and Restore in the bin or Spam takes what is in there — the
        // rules ThreadStatusController::trash() and ::restore() keep for one row.
        $draftsOnly = 'trash' === $action
            && $this->draftsView->names((string) ($body['scope'] ?? ''), (string) ($body['value'] ?? ''));
        $discardedOnly = 'restore' === $action
            && $this->discardedView->names((string) ($body['scope'] ?? ''), (string) ($body['value'] ?? ''));

        // What the action needs of each row's mailbox (#597): organizing, or
        // for read and unread either organizing or sending. Filing under a tab
        // stays the owner's: tabs are the reader's own. Moving and labelling
        // are organizing, with a label that fits each row's mailbox (#1014),
        // checked below once the rows are grouped.
        // An organisation mailbox's tabs are the mailbox's (#1096), so filing
        // one of its conversations is organizing it.
        $right = match ($action) {
            'read'     => MailboxVoter::FLAG,
            'category' => OwnershipVoter::OWN,
            default    => MailboxVoter::ORGANIZE,
        };

        foreach ($rows as $row) {
            // Every row, not just the first: the ids arrive from a browser
            // and a selection can be edited before it is posted.
            $this->denyAccessUnlessGranted(
                'category' === $action && true === $row->account?->isOrganisation ? MailboxVoter::ORGANIZE : $right,
                $row,
            );

            $among    = $row instanceof MessageThread ? $row->messages : [$row];
            $messages = match (true) {
                $draftsOnly    => DraftsView::draftsAmong($among),
                $discardedOnly => DiscardedView::discardedAmong($among),
                default        => $among,
            };

            foreach ($messages as $message) {
                $byAccount[(int) $message->account?->id][] = $message;
                $selected[]                                 = $message;
            }
        }

        // A custom label goes only on mail of a mailbox it fits (#1014): a
        // person's own on their own mailboxes, a shared mailbox's on that one.
        $filedUnder = match ($action) {
            'move-to', 'label' => $target ?? $this->labelRepository->find((int) ($body['labelId'] ?? 0)),
            'move'             => $destination,
            default            => null,
        };

        // Mail is moved to each mailbox's own label with the path (#1347), and
        // a mailbox without one refuses: a folder is not made by moving. A
        // label put on is each mailbox's own too, made where it is missing —
        // in a mailbox that owns its labels; one that does not yet refuses.
        $attaching = 'label' === $action && false !== ($body['attach'] ?? true);

        if (null !== $filedUnder && null === $filedUnder->role && 'move-to' !== $action && ('label' !== $action || $attaching)) {
            foreach ($byAccount as $messages) {
                $own = $attaching
                    ? $this->labelsForMailbox->forLabelling($filedUnder, $messages[0]->account)
                    : $this->labelsForMailbox->existing($filedUnder, $messages[0]->account);

                if (null === $own) {
                    throw $this->createAccessDeniedException('The label is not one of this mailbox\'s.');
                }
            }
        }

        if ([] === $byAccount) {
            return $this->renderTurboStream('thread/status/_bulk.stream.html.twig', [
                'count'   => 0,
                'threads' => [],
                'leaves'  => false,
            ]);
        }

        // DELETE FOR GOOD — the only action here that destroys mail.
        //
        // The single-row route (ThreadStatusController::purge) is the rule and
        // this is the same rule over a selection: only mail already thrown away
        // once, in the bin or in Spam, because "delete forever" one click from
        // "archive" has no undo to catch the mistake.
        //
        // Every conversation is checked before any is removed, so a selection
        // that holds one with nothing thrown away is refused whole. Trimming it
        // to the allowed part would delete mail on the strength of a list the
        // browser sent that does not match what the person was shown.
        //
        // A conversation only part of which is thrown away gives up that part
        // and keeps the rest: its row in the bin showed only the deleted side
        // (BinView), as ThreadStatusController::purge() does for one row.
        if ('purge' === $action) {
            $doomed = [];

            foreach ($rows as $row) {
                $discarded = array_values(array_filter(
                    $row instanceof MessageThread ? $row->messages->toArray() : [$row],
                    $this->placement->isDiscarded(...),
                ));

                if ([] === $discarded) {
                    throw $this->createAccessDeniedException(
                        'Only mail already in the trash or in spam can be deleted for good.',
                    );
                }

                array_push($doomed, ...$discarded);
            }

            // Before the purge, not after: a purged row has no id left, and
            // the stream that removes it is addressed by it.
            $threadIds = array_map(static fn ($row): ?int => $row->id, $rows);

            $this->purger->purge($doomed);

            return $this->renderTurboStream('thread/status/_bulk_purge.stream.html.twig', [
                'threadIds' => $threadIds,
            ]);
        }

        // MOVE TO — the target on, the label of the list it was started from
        // off. The request names that list and nothing more; which label comes
        // off is MoveToService::plan()'s answer, not the client's.
        if ('move-to' === $action) {
            $scope = (string) ($body['scope'] ?? '');
            $value = (string) ($body['value'] ?? '');

            // Each mailbox's own label with the path (#1347). Where it has
            // none: made, where a label is all moving needs (Gmail, JMAP,
            // POP3); asked first, where it needs a folder on the mail server
            // that other mail apps see too (plain IMAP, Outlook).
            $skipped = [];

            if (null === $target->role) {
                $makeFolders = array_key_exists('makeFolders', $body)
                    ? filter_var($body['makeFolders'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
                    : null;
                $folders = $this->rowFiling->foldersNeeded($target, $byAccount);

                if ([] !== $folders && null === $makeFolders) {
                    return $this->askToMakeFolders($target, array_keys($folders), $rows, $emailRows, $body);
                }

                try {
                    $skipped = $this->rowFiling->prepareMove($target, $byAccount, true === $makeFolders);
                } catch (LabelRowFilingRefused $e) {
                    if (LabelRowFilingRefused::NOT_OWN === $e->reason) {
                        throw $this->createAccessDeniedException('The label is not one of this mailbox\'s.');
                    }

                    return $this->renderTurboStream('_partials/_toast.stream.html.twig', [
                        'message' => $this->translator->trans('label.move_folders.failed', ['%account%' => $e->account->label, '%error%' => $e->getPrevious()?->getMessage() ?? '']),
                        'type'    => 'error',
                    ]);
                }
            }

            $undoToken = $this->undo->remember($selected);

            // Moving a conversation to the list it is already in. The picker
            // hides that entry; answered as "nothing happened" rather than
            // refused, because that is what it is.
            if (false === $this->rowFiling->move($user, $target, true === $emailRows ? $emails : $threads, $skipped, $scope, $value)) {
                return $this->renderTurboStream('thread/status/_bulk.stream.html.twig', [
                    'count'   => 0,
                    'threads' => [],
                    'leaves'  => false,
                ]);
            }

            return $this->renderTurboStream('thread/status/_moved_to.stream.html.twig', [
                'count'     => count($rows),
                'threads'   => $rows,
                'label'     => $target,
                'staying'   => array_values(array_filter(
                    $rows,
                    fn ($row): bool => $this->moveTo->staysInView($row, $user, $scope, $value),
                )),
                'undoToken' => $undoToken,
            ]);
        }

        // SNOOZE IS PER CONVERSATION, through the same service the single-row
        // route and Thread/set use — it moves the Inbox label off, queues the
        // provider archive and remembers when to undo it. Not the per-account
        // grouping below: the service resolves each thread's own account.
        //
        // Both directions leave the list they were started from: a snoozed
        // conversation leaves the inbox, a woken one leaves Snoozed.
        //
        // Emails in the email list are snoozed one by one (#615), per account
        // for the labels the service resolves from the first of them.
        if ('snooze' === $action) {
            $until = self::snoozeUntil($body);

            if (true === $emailRows) {
                foreach ($byAccount as $messages) {
                    null === $until
                        ? $this->snoozeService->wakeEmails($messages)
                        : $this->snoozeService->snoozeEmails($messages, $until);
                }
            } else {
                foreach ($threads as $thread) {
                    null === $until
                        ? $this->snoozeService->wake($thread)
                        : $this->snoozeService->snooze($thread, $until);
                }
            }

            return $this->renderTurboStream('thread/status/_bulk.stream.html.twig', [
                'count'   => count($rows),
                'threads' => $rows,
                'unified' => $unifiedRows,
                'leaves'  => false === $fromAllMail,
            ]);
        }

        // STARRING, ONLY EVER ON — the drop on Starred, its one caller.
        //
        // Per conversation like the category below: the Starred view lists
        // threads by their own starredAt, so that is the column that answers
        // whether one is starred already. Not the row's star button, which
        // toggles — dropping a starred conversation onto Starred must leave
        // it starred. It stays in the list it came from, redrawn with its star.
        if ('star' === $action) {
            true === $emailRows
                ? $this->status->starEmails($emails)
                : $this->status->starThreads($threads);

            return $this->renderTurboStream('thread/status/_bulk.stream.html.twig', [
                'count'   => count($rows),
                'threads' => $rows,
                'unified' => $unifiedRows,
                'leaves'  => false,
            ]);
        }

        // PINNING A SELECTION (#654), the toolbar's Pin and `p` over ticked rows.
        //
        // One answer for the lot, as a toggle reads on one row: if every
        // ticked conversation is pinned, Pin takes the pins off; otherwise it
        // pins the ones that are not, and leaves the pinned ones' end times
        // alone. The reminder counts only what this would add, and is asked
        // once for the selection rather than once per conversation.
        //
        // In the email list the pins are the emails' own (#615), as the row's
        // thumbtack makes them.
        if ('pin' === $action) {
            $unpinned = array_values(array_filter(
                $rows,
                static fn (MessageThread|Message $row): bool => false === ($row instanceof Message
                    ? ThreadPinService::emailPinned($row)
                    : ThreadPinService::conversationPinned($row)),
            ));

            if ([] === $unpinned) {
                true === $emailRows ? $this->pins->unpinEmails($emails) : $this->pins->unpin(array_values($threads));
            } elseif (true !== ($body['confirmed'] ?? false) && true === $this->pins->wouldPassReminder($user, count($unpinned))) {
                return $this->json(
                    ThreadStatusController::pinReminder($this->translator, $this->generateUrl('app_settings_page', ['page' => 'message-list']), $user->pinReminderAt),
                    Response::HTTP_CONFLICT,
                );
            } else {
                true === $emailRows
                    ? $this->pins->pinEmails(array_values(array_filter($unpinned, static fn ($row): bool => $row instanceof Message)))
                    : $this->pins->pin(array_values(array_filter($unpinned, static fn ($row): bool => $row instanceof MessageThread)));
            }

            return $this->renderTurboStream('thread/status/_bulk.stream.html.twig', [
                'count'   => count($rows),
                'threads' => $rows,
                'unified' => $unifiedRows,
                'leaves'  => false,
            ]);
        }

        // A CATEGORY IS A FACT ABOUT A CONVERSATION, NOT ABOUT ITS MESSAGES.
        //
        // Every other action here mutates labels, which live on messages, so
        // they all go through the per-account grouping below. The inbox tabs
        // filter on MessageThread::$category — one column, on the row the tab
        // strip counts — so this one is applied to the threads directly and
        // returns before the grouping it has no use for.
        if ('category' === $action) {
            // Every target first, so a refusal writes nothing.
            $targets = [];

            foreach ($threads as $thread) {
                $targets[] = [$thread, $this->tabTarget($thread, $category, $user)];
            }

            foreach ($targets as [$thread, $target]) {
                $this->status->setCategory($thread, $target);
            }

            return $this->renderTurboStream('thread/status/_category.stream.html.twig', [
                'count'    => count($rows),
                'threads'  => $rows,
                'category' => $category,
            ]);
        }

        // ATTACHING A LABEL, WHICH IS NOT MOVING INTO ONE.
        //
        // A drop on a folder and a drop on a label are two gestures now, and
        // the difference is which half of the sidebar was dropped on: the rows
        // above LABELS are places, so landing there means the conversation IS
        // there and nowhere else; a label is a thing a conversation wears, so
        // landing on one adds it and leaves the mail where it was.
        //
        // The rule is a property of the TARGET rather than of the label, and it
        // has to be: the same custom label appears twice in the sidebar, once
        // under LABELS meaning "everywhere" and once under an account meaning
        // "that account's folder". Which one was dropped on is the question,
        // and only the drop knows.
        //
        // System labels are refused, exactly as /status/{type}/{id}/label
        // refuses them: attaching Inbox or Trash without detaching what the
        // mail already carries is a half-move, and leaves a conversation
        // claiming to be in two places. Those rows send `move` instead.
        if ('label' === $action) {
            $label = $this->labelRepository->find((int) ($body['labelId'] ?? 0));

            if (null === $label) {
                throw $this->createAccessDeniedException('Unknown label.');
            }

            // Seen is enough for a custom label: it names the path (#1347).
            $this->denyAccessUnlessGranted(null === $label->role ? LabelVoter::SEE : LabelVoter::USE, $label);

            if (true === $label->isSystem) {
                throw $this->createAccessDeniedException('System state is moved into, not labelled with.');
            }

            // Absent means attach, which is all a drop has ever asked for. The
            // toolbar's label menu is the caller that sends it: it used to
            // post once per ticked row to /status/thread/{id}/label, which was
            // one toast and one Undo per conversation the moment that route
            // gained them.
            $attach    = false !== ($body['attach'] ?? true);
            $undoToken = $this->undo->remember($selected);

            try {
                $this->rowFiling->label($byAccount, $label, $attach);
            } catch (LabelRowFilingRefused) {
                throw $this->createAccessDeniedException('The label is not one of this mailbox\'s.');
            }

            return $this->renderTurboStream('thread/status/_labelled.stream.html.twig', [
                'count'     => count($rows),
                'threads'   => $rows,
                'label'     => $label,
                'attach'    => $attach,
                'undoToken' => $undoToken,
            ]);
        }

        // A branch of its own rather than a fifth arm in the match below,
        // because a match arm reading `$this->status->move($messages,
        // $destination)` makes a promise about a variable the arms around it
        // know nothing about, and only the reader can see that the two
        // conditions are the same condition.
        if ('move' === $action) {
            $undoToken = $this->undo->remember($selected);

            // A drop on Archive is archiving, by another gesture.
            if (LabelRole::Archive === $destination->role) {
                $this->undo->alsoUnread($undoToken, $this->status->readOnArchive($selected, $user));
            }

            foreach ($byAccount as $messages) {
                // From the folder the list shows, where it shows one: that
                // copy is the one a drop moves (#221 step 3).
                $from = $this->moveTo->viewedFolder(
                    $user,
                    $this->status->accountOf($messages[0]),
                    (string) ($body['scope'] ?? ''),
                    (string) ($body['value'] ?? ''),
                );

                $this->status->move($messages, $destination, $from);
            }

            // Its own template rather than a flag on the shared one, and the
            // difference is a toast. Every other action here is a button whose
            // label already said what it would do and whose result is somewhere
            // the user can go and look at. A move is a drop — aimed by pointer
            // at a row a couple of dozen pixels tall — that ends with the
            // conversation gone from the list and nothing on screen saying
            // where it went.
            return $this->renderTurboStream('thread/status/_move.stream.html.twig', [
                'count'     => count($rows),
                'threads'   => $rows,
                'label'     => $destination,
                'undoToken' => $undoToken,
            ]);
        }

        // Archive is the one of these four with an Undo, so it is the one whose
        // "before" is written down. Trash has the bin and Restore; read has
        // the button beside it.
        $undoToken = 'archive' === $action
            ? $this->undo->remember($selected)
            : null;

        if (null !== $undoToken) {
            $this->undo->alsoUnread($undoToken, $this->status->readOnArchive($selected, $user));
        }

        foreach ($byAccount as $messages) {
            match ($action) {
                'archive' => $this->status->archive($messages),
                'trash'   => $this->status->trash($messages),
                'restore' => $this->status->restore($messages),
                'read'    => $this->status->markRead($messages, true === ($body['read'] ?? true)),
            // Unreachable: the route requirement above is the allow-list, so a
            // fifth action cannot arrive here without being added there too.
            // Stated rather than assumed, because the day someone widens the
            // requirement and forgets this arm, a silent no-op is the worst
            // possible answer for an action that says it deleted things.
            //
            // move, move-to, label, category, star and purge are not here on
            // purpose: each is handled by a branch of its own above, which is
            // where the payload they need is resolved.
                default   => throw $this->createNotFoundException(sprintf('Unknown bulk action "%s".', $action)),
            };
        }

        return $this->renderTurboStream('thread/status/_bulk.stream.html.twig', [
            'count'   => count($rows),
            'threads' => $rows,
            'unified' => $unifiedRows,
            // Whether the conversation is still in the list it was acted on
            // from. Archive, trash and restore all move it somewhere else;
            // marking read leaves it exactly where it was and only changes how
            // it draws. All Mail holds archived mail too, so archiving there
            // leaves it in place.
            'leaves'    => 'read' !== $action && false === ('archive' === $action && $fromAllMail),
            'undoToken' => $undoToken,
            'undoToast' => 'toast.archived',
        ]);
    }
    /**
     * Hand a whole-view action to a worker and say so.
     *
     * The job row is created here rather than in the handler so the answer can
     * name it: the page gets an indicator with something in it immediately,
     * instead of a spinner waiting for a worker to pick the envelope up.
     *
     * @param array<string, mixed> $body
     * @param int|null             $labelId the resolved target of a move-to or a label;
     *                             the id rather than what the body said,
     *                             because the body may have named a role
     */
    private function startJob(User $user, string $action, array $body, ?int $labelId = null): Response
    {
        $until = 'snooze' === $action ? self::snoozeUntil($body) : null;
        $job   = new BackgroundJob($user, JobKind::forAction($action, true === ($body['read'] ?? true), null === $until, false !== ($body['attach'] ?? true)));

        $job->view = [
            'scope'      => (string) ($body['scope'] ?? ''),
            'value'      => (string) ($body['value'] ?? ''),
            'unreadOnly' => true === ($body['unreadOnly'] ?? false),
            // What the list on screen held: its emails, in the email list
            // (#615), or its conversations — "select all, delete" in the
            // email list must not reach the replies it did not show.
            'level'      => 'message' === ($body['type'] ?? 'thread') ? ListLevel::Email->value : ListLevel::Conversation->value,
        ];

        // The two actions with a payload the worker needs. On the job with the
        // view rather than in the envelope, for the reason the view is there.
        if ('snooze' === $action) {
            $job->view['until'] = $until?->format(DATE_ATOM);
        }

        // Already resolved, owned and accepted by bulk() before it got here.
        if ('move-to' === $action || 'label' === $action) {
            $job->view['labelId'] = $labelId;
        }

        $this->entityManager->persist($job);
        $this->entityManager->flush();

        $this->bus->dispatch(new RunBulkStatusMessage((int) $job->id));

        return $this->renderTurboStream('mail/_job_started.stream.html.twig', [
            'job' => $job,
        ]);
    }

    /**
     * The conversations a selection of emails is in, each once.
     *
     * @param list<Message> $emails
     *
     * @return list<MessageThread>
     */
    private static function threadsOf(array $emails): array
    {
        $threads = [];

        foreach ($emails as $email) {
            if (null !== $email->thread) {
                $threads[(int) $email->thread->id] = $email->thread;
            }
        }

        return array_values($threads);
    }

    /**
     * The wake time a snooze asked for, or null to wake the selection.
     *
     * The same reading as ThreadStatusController::snooze(), fallback included:
     * an unparseable date from the browser's snooze menu becomes "in 1 day"
     * rather than a refusal, exactly as it does for one row.
     *
     * @param array<string, mixed> $body
     */
    private static function snoozeUntil(array $body): ?DateTimeImmutable
    {
        if (null === ($body['until'] ?? null)) {
            return null;
        }

        try {
            return new DateTimeImmutable((string) $body['until']);
        } catch (\Exception) {
            return new DateTimeImmutable('+1 day');
        }
    }

    /**
     * The answer to a move that would make folders: the app's dialog, opened
     * by an element the stream puts on the page (ui--modal's autoOpen).
     *
     * @param list<int>                          $accountIds
     * @param list<Message>|list<MessageThread>  $rows
     * @param array<string, mixed>               $body
     */
    private function askToMakeFolders(Label $target, array $accountIds, array $rows, bool $emailRows, array $body): Response
    {
        $url = $this->generateUrl('app_status_bulk_folders', [
            'labelId'  => $target->id,
            'accounts' => $accountIds,
            'ids'      => array_map(static fn (Message|MessageThread $row): int => (int) $row->id, $rows),
            'type'     => $emailRows ? 'message' : 'thread',
            'scope'    => (string) ($body['scope'] ?? ''),
            'value'    => (string) ($body['value'] ?? ''),
        ]);

        return $this->renderTurboStream('thread/status/_ask_make_folders.stream.html.twig', ['url' => $url]);
    }
}

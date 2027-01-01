<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Domain\Enum\Mail\LabelRole;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Security\Voter\LabelVoter;
use App\Security\Voter\MailboxVoter;
use App\Service\Label\LabelForMailbox;
use App\Service\Mail\AllMailView;
use App\Service\Mail\DiscardedView;
use App\Service\Mail\DraftsView;
use App\Service\Mail\ThreadSnoozeService;
use App\Service\Mail\MailPlacement;
use App\Service\Mail\MessagePurger;
use App\Service\Mail\StatusUndoService;
use App\Service\Mail\ThreadPinService;
use App\Service\Mail\ThreadStatusUpdater;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The mail list's status buttons: star, pin, archive, trash, label, snooze, read.
 *
 * Each action resolves and authorises a set of messages, hands it to
 * ThreadStatusUpdater — which owns what these mutations mean — and renders the
 * Turbo Stream that patches the row. Every route addresses either one message
 * or a whole thread through the same `{type}` segment, so the only thing that
 * differs per action below is which template and which subject it renders.
 */
#[Route('/status/{type}/{id}', name: 'app_status_', requirements: ['type' => 'message|thread', 'id' => '\d+'])]
#[IsGranted('IS_AUTHENTICATED')]
class ThreadStatusController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    public function __construct(
        private readonly MessageRepository       $messageRepository,
        private readonly MessageThreadRepository $threadRepository,
        private readonly LabelRepository         $labelRepository,
        private readonly ThreadStatusUpdater     $status,
        private readonly ThreadSnoozeService     $snoozeService,
        private readonly MessagePurger          $purger,
        private readonly MailPlacement          $placement,
        private readonly StatusUndoService      $undo,
        private readonly AllMailView            $allMail,
        private readonly DraftsView             $draftsView,
        private readonly DiscardedView          $discardedView,
        private readonly ThreadPinService       $pins,
        private readonly TranslatorInterface    $translator,
        private readonly LabelForMailbox        $labelsForMailbox,
    ) {}

    #[Route('/star', name: 'star', methods: ['POST'])]
    public function star(Request $request, string $type, int $id): Response
    {
        $messages = $this->resolveMessages($request, $type, $id);
        $message  = $messages[0];

        $this->status->star($messages);

        return $this->renderTurboStream('thread/status/_star.stream.html.twig', [
            $type => 'message' === $type ? $message : $message->thread,
        ]);
    }

    /**
     * Pin or unpin the conversation, one click (#654).
     *
     * Pinning past the owner's reminder count answers 409 with the question
     * to ask instead of pinning: the reminder nags, it does not refuse, so the
     * client asks "pin anyway?" and posts again with `confirmed`. Asked here
     * rather than in the browser because the count is across every account,
     * which no page has on it.
     *
     * A message row pins that email (#615): the email list's rows, and a
     * search hit. Each list reads both levels, so it shows in the other view
     * as well — see ThreadPinService.
     *
     * The answer redraws the row where it stands and says in X-Pinned which
     * way it went; moving the row into the pinned group is the client's (see
     * assets/pin.js), so the rest of the list stays where it is.
     */
    #[Route('/pin', name: 'pin', methods: ['POST'])]
    public function pin(Request $request, string $type, int $id): Response
    {
        $messages = $this->resolveMessages($request, $type, $id);
        $email    = $messages[0];
        $thread   = $email->thread ?? throw $this->createNotFoundException();

        /** @var User $user */
        $user      = $this->getUser();
        $body      = json_decode($request->getContent(), true);
        $confirmed = true === (is_array($body) ? ($body['confirmed'] ?? false) : false);
        $pinnedNow = 'message' === $type ? ThreadPinService::emailPinned($email) : ThreadPinService::conversationPinned($thread);

        if (false === $pinnedNow && false === $confirmed && true === $this->pins->wouldPassReminder($user)) {
            return $this->json(
                self::pinReminder($this->translator, $this->generateUrl('app_settings_page', ['page' => 'message-list']), $user->pinReminderAt),
                Response::HTTP_CONFLICT,
            );
        }

        $pinned = 'message' === $type ? $this->pins->toggleEmail($email) : $this->pins->toggle($thread);

        $response = $this->renderTurboStream('thread/status/_pin.stream.html.twig', [
            $type => 'message' === $type ? $messages[0] : $thread,
        ]);
        $response->headers->set('X-Pinned', $pinned ? 'true' : 'false');

        return $response;
    }

    /**
     * The "pin anyway?" question, shared with the selection toolbar's Pin
     * (BulkStatusController) so the two ask it in the same words.
     *
     * @return array{reminder: string, confirm: string, settings: string, settingsUrl: string}
     */
    public static function pinReminder(TranslatorInterface $translator, string $settingsUrl, int $reminderAt): array
    {
        return [
            'reminder'    => $translator->trans('pin.reminder.question', ['%count%' => $reminderAt]),
            'confirm'     => $translator->trans('pin.reminder.confirm'),
            'settings'    => $translator->trans('pin.reminder.settings'),
            'settingsUrl' => $settingsUrl . '#card-pinning',
        ];
    }

    #[Route('/archive', name: 'archive', methods: ['POST'])]
    public function archive(Request $request, string $type, int $id): Response
    {
        $messages = $this->resolveMessages($request, $type, $id);

        // Before the archive, not after: what Undo puts back is what the
        // messages carried, and a snapshot taken a line later is a record of
        // the thing to be undone. See StatusUndoService.
        $undoToken = $this->undo->remember($messages);

        /** @var User $user */
        $user = $this->getUser();

        $this->undo->alsoUnread($undoToken, $this->status->readOnArchive($messages, $user));
        $this->status->archive($messages);

        return $this->renderTurboStream('thread/status/_archive.stream.html.twig', [
            $type       => 'message' === $type ? $messages[0] : $messages[0]->thread,
            'undoToken' => $undoToken,
            ...$this->allMailRow($request, $messages[0]->thread),
        ]);
    }

    #[Route('/trash', name: 'trash', methods: ['POST'])]
    public function trash(Request $request, string $type, int $id): Response
    {
        $messages = $this->resolveMessages($request, $type, $id);
        $subject  = 'message' === $type ? $messages[0] : $messages[0]->thread;

        // In a Drafts list the row is a draft, and Delete takes the draft —
        // not the conversation it answers. See DraftsView.
        if ('thread' === $type && true === $this->inDraftsList($request)) {
            $messages = DraftsView::draftsAmong($messages);

            // Nothing in it is a draft any more (sent or discarded from another
            // tab since the list was drawn), so nothing here is the user's to
            // delete: the row goes, the conversation stays.
            if ([] === $messages) {
                return $this->renderTurboStream('thread/status/_delete.stream.html.twig', [
                    $type => $subject,
                ]);
            }
        }

        // Trash answers with an Undo, as archive does, and for the same reason:
        // the row is gone either way, and since #527 a swipe can do this with no
        // tap in front of it. Remembered before the move, so the snapshot is what
        // the messages wore, snooze included (StatusUndoService::remember()).
        $undoToken = $this->undo->remember($messages);

        $this->status->trash($messages);

        return $this->renderTurboStream('thread/status/_delete.stream.html.twig', [
            $type       => $subject,
            'undoToken' => $undoToken,
            'undoToast' => 'toast.trashed',
        ]);
    }

    /**
     * Out of the trash or spam, back into the inbox.
     *
     * The bin could be reached and not left. An over-eager delete, or a real
     * mail the spam filter got wrong, could only be rescued by finding it and
     * attaching Inbox by hand from the label menu — which is not something
     * somebody looking at a wrongly binned mail would think to try.
     */
    #[Route('/restore', name: 'restore', methods: ['POST'])]
    public function restore(Request $request, string $type, int $id): Response
    {
        $messages = $this->resolveMessages($request, $type, $id);
        $subject  = 'message' === $type ? $messages[0] : $messages[0]->thread;

        // From the bin or Spam, only what is in there comes back — the row
        // showed nothing else (DiscardedView).
        $body = $request->getPayload()->all();

        if ('thread' === $type && true === $this->discardedView->names((string) ($body['scope'] ?? ''), (string) ($body['value'] ?? ''))) {
            $messages = DiscardedView::discardedAmong($messages);
        }

        // Empty when it was restored from another tab since the list was
        // drawn: nothing left to bring back, and the row goes either way.
        if ([] !== $messages) {
            $this->status->restore($messages);
        }

        return $this->renderTurboStream('thread/status/_delete.stream.html.twig', [
            $type => $subject,
        ]);
    }

    /**
     * Delete for good. The only route in plMail that destroys mail.
     *
     * Separate from /trash rather than a flag on it, because they are different
     * promises: trash moves a conversation and can be undone by moving it back,
     * this ends it. A caller that reaches the wrong one of the two by fumbling
     * a boolean is a caller that deletes somebody's mail by accident.
     *
     * Only reachable for mail already in the trash or in spam. Not because the
     * operation could not work elsewhere, but because "delete forever" on an
     * inbox conversation is a click away from "archive" and there is no undo to
     * catch the mistake. The bin is the confirmation step the interface already
     * has; this route enforces what the templates already show.
     *
     * On a conversation only part of which is thrown away, the flame in Trash
     * deletes that part and leaves the rest where it is. It was refused whole,
     * as a request that named mail outside the bin; but the row it was pressed
     * on shows only the deleted side (BinView), and that is all it promised.
     * Only a conversation with nothing thrown away at all is refused.
     */
    #[Route('/purge', name: 'purge', methods: ['POST'])]
    public function purge(Request $request, string $type, int $id): Response
    {
        // The user's switch (Settings → Inbox → Disposal), enforced here and not
        // only by the templates that draw the button: a switch that merely hid
        // the flame would leave this route answering a hand-made POST.
        /** @var User $user */
        $user = $this->getUser();

        if (false === $user->deleteNowButtons) {
            throw $this->createAccessDeniedException('Deleting for good is switched off in Settings → Inbox → Disposal.');
        }

        $messages  = $this->resolveMessages($request, $type, $id);
        $discarded = array_values(array_filter($messages, $this->placement->isDiscarded(...)));

        if ([] === $discarded) {
            throw $this->createAccessDeniedException(
                'Only mail already in the trash or in spam can be deleted for good.',
            );
        }

        // Captured before the purge: the row is about to stop existing, and the
        // stream that removes it from the list is addressed by its id. A
        // conversation that keeps its live mail keeps its id as well, and its
        // row still leaves the list it was purged from, which showed only the
        // part that is gone.
        $target = 'message' === $type ? $messages[0]->id : $messages[0]->thread?->id;

        $this->purger->purge($discarded);

        return $this->renderTurboStream('thread/status/_purge.stream.html.twig', [
            'targetId' => $target,
        ]);
    }

    /**
     * Attach or detach a custom label.
     * Expects JSON body: { "labelId": 42, "attach": true }
     */
    #[Route('/label', name: 'label', methods: ['POST'])]
    public function label(Request $request, string $type, int $id): Response
    {
        // Anybody who may organize the mailbox (#1014), with a label that fits
        // it: the mailbox's own once it owns its labels, else the owner's.
        $messages = $this->resolveMessages($request, $type, $id);

        $body    = json_decode($request->getContent(), true);
        $labelId = (int) ($body['labelId'] ?? 0);
        $attach  = (true === array_key_exists('attach', $body) && true === $body['attach']);

        $label = $this->labelRepository->find($labelId);

        if (null === $label) {
            throw $this->createAccessDeniedException();
        }

        // Seen is enough for a custom label: it names the path, and what goes
        // on the mail is its mailbox's own label with it (#1347).
        $this->denyAccessUnlessGranted(true === $label->isSystem ? LabelVoter::USE : LabelVoter::SEE, $label);

        if (true === $label->isSystem) {
            // System state is mutated via the dedicated actions only.
            throw $this->createAccessDeniedException();
        }

        // Each mailbox's own label with the path (#1347): a row of the merged
        // list names several, and the mail of one mailbox takes its own. Put
        // on, one is made where the mailbox has none; taken off, a mailbox
        // without one has nothing to take off.
        $byLabel = [];

        foreach ($messages as $message) {
            $own = $attach ? $this->labelsForMailbox->forLabelling($label, $message->account) : $this->labelsForMailbox->existing($label, $message->account);

            if (null !== $own) {
                $byLabel[(int) $own->id][0]   = $own;
                $byLabel[(int) $own->id][1][] = $message;
            }
        }

        // Put on, every message has its mailbox's label or none could be made
        // (a mailbox that does not own its labels yet): refused, as before.
        if ($attach && count($messages) !== array_sum(array_map(static fn (array $group): int => count($group[1]), $byLabel))) {
            throw $this->createAccessDeniedException('The label is not one of this mailbox\'s.');
        }

        $undoToken = $this->undo->remember($messages);

        foreach ($byLabel as [$own, $mail]) {
            $this->status->applyLabel($mail, $own, $attach, asCopy: true);
        }

        return $this->renderTurboStream('thread/status/_label.stream.html.twig', [
            $type       => 'message' === $type ? $messages[0] : $messages[0]->thread,
            'label'     => $label,
            'attach'    => $attach,
            'undoToken' => $undoToken,
        ]);
    }

    #[Route('/snooze', name: 'snooze', methods: ['POST'])]
    public function snooze(Request $request, string $type, int $id): Response
    {
        $messages = $this->resolveMessages($request, $type, $id);
        $thread   = $messages[0]->thread;

        // Expects JSON body: { "until": "2026-07-10T08:00:00Z" }
        // Sending no / null "until" clears the snooze.
        $body  = json_decode($request->getContent(), true);
        $until = null;

        if (true === is_array($body) && true === array_key_exists('until', $body)) {
            if (null !== $body['until']) {
                try {
                    $until = new DateTimeImmutable((string) $body['until']);
                } catch (\Exception) {
                    $until = new DateTimeImmutable('in 1 day');
                }
            }
        }

        // Through the service, not $thread->snoozedUntil: snoozing has to move the
        // Inbox label off and propagate that outward. Writing the column here
        // is what this endpoint used to do, and it left the conversation
        // sitting in the inbox — locally and at the provider — while the row
        // vanished from the list, until the sweep "woke" a thread that had
        // never left. Thread/set goes through the same service for the same
        // reason. The one deliberate difference is above: a form post gets the
        // "in 1 day" fallback on an unparseable date, where the JMAP method
        // refuses it — see ThreadSetMethod::snoozeDate().
        //
        // An email row snoozes that email alone (#615), and waking it wakes
        // whatever put it away, its conversation included when that was it.
        if ('message' === $type) {
            null === $until
                ? $this->snoozeService->wakeEmails($messages)
                : $this->snoozeService->snoozeEmails($messages, $until);
        } elseif (null === $until) {
            $this->snoozeService->wake($thread);
        } else {
            $this->snoozeService->snooze($thread, $until);
        }

        // No recordJmapUpdates/flush: the service records its own state
        // changes and flushes, because the label moves have to be visible to
        // the propagator jobs it queues.

        // Woken in Snoozed, the conversation has left that list: the row goes,
        // as it does for the same action over a selection (BulkStatusController).
        // It used to be redrawn in place, awake, in a list of snoozed mail — and
        // the browser now hides it the moment the action is chosen (#335), so a
        // redraw would bring it back for no reason the reader could see.
        $view = (string) ($request->getPayload()->all()['scope'] ?? '');

        return $this->renderTurboStream('thread/status/_snooze.stream.html.twig', [
            'thread' => $thread,
            'row'    => 'message' === $type ? $messages[0] : $thread,
            'woken'  => null === $until && LabelRole::Snoozed->value === $view,
            ...$this->allMailRow($request, $thread),
        ]);
    }

    #[Route('/read', name: 'mark_read', methods: ['POST'])]
    public function markRead(Request $request, string $type, int $id): Response
    {
        $messages = $this->resolveMessages($request, $type, $id, MailboxVoter::FLAG);
        $thread   = $messages[0]->thread;

        $body       = json_decode($request->getContent(), true);
        $markAsRead = (true === array_key_exists('read', $body) && true === $body['read']);

        $this->status->markRead($messages, $markAsRead);

        return $this->renderTurboStream('thread/status/_read.stream.html.twig', [
            $type        => 'message' === $type ? $messages[0] : $thread,
            'markAsRead' => $markAsRead,
        ]);
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The messages an action addresses, authorised before they are returned.
     *
     * The CSRF check lives here rather than in each action for the reason the
     * ownership check does: six actions all mutate, and a seventh that forgot
     * one of the two guards would look exactly like the six that did not. Every
     * caller of these routes is a Stimulus controller that already sends the
     * `ajax` token from the `csrf-token` meta tag in X-CSRF-Token — see
     * message_row, list_toolbar, thread_read, label_menu and message_actions —
     * so this pins down a token the frontend was already sending and the server
     * was throwing away. Nothing in assets/ had to change to turn it on.
     *
     * The shared `ajax` id, not one per action: that is what the meta tag mints
     * and what MailController and DevSyncController already check for the same
     * kind of fetch-driven list action. Per-action ids would be stronger — see
     * ChecksCsrf — but they buy little where all six live on one page behind one
     * token, and they cannot be adopted here without reissuing tokens per row.
     *
     * Fails closed on every path that is not a hit, because none of the three
     * used to. An id matching no row reached accountOf(), whose parameter is
     * not nullable, and died there with a TypeError — so a missing id answered
     * 500 while a real id belonging to somebody else answered 403, and the
     * difference between the two was an existence check anybody could run
     * against every id on the server. A `{type}` outside the two below left
     * $messages empty, which walked the ownership loop without entering it and
     * failed afterwards on $messages[0]; the route requirement now rejects it
     * first, and the `default` arm keeps the guarantee if that ever loosens.
     *
     * Absence and an empty thread are both 404 here rather than an empty list,
     * so the non-empty return type every caller relies on for $messages[0]
     * holds by construction.
     *
     * @return non-empty-list<Message>
     */
    private function resolveMessages(Request $request, string $type, int $id, string $attribute = MailboxVoter::ORGANIZE): array
    {
        $this->assertCsrf($request, 'ajax');

        $messages = match ($type) {
            // array_filter drops the null that find() returns for a missing
            // row, so the [] === check below catches it with the rest.
            'message' => array_filter([$this->messageRepository->find($id)]),
            'thread'  => $this->threadRepository->find($id)?->messages->toArray() ?? [],
            default   => [],
        };

        if ([] === $messages) {
            throw $this->createNotFoundException();
        }

        $this->assertAllowed($messages, $attribute);

        return array_values($messages);
    }

    /**
     * Every message in the set, not just the first, for the action's right:
     * ORGANIZE by default, FLAG for read and unread (which sending allows as
     * well).
     *
     * A thread's messages all belong to one account today, so checking one
     * would pass the same test — but "today" is a data invariant rather than a
     * schema one, and the cost of checking all of them is a field comparison
     * per row already in memory.
     *
     * Through the voter, which reaches the owner by `Message::$account`. This
     * used to ask ThreadStatusUpdater::accountOf(), whose mailbox-then-thread
     * walk exists for Gmail-API messages that carry no mailbox and ends at the
     * NULLABLE `$message->thread` — an ownership check that could fatal on a
     * message with neither. The direct link is required by the schema.
     *
     * @param iterable<Message> $messages
     */
    private function assertAllowed(iterable $messages, string $attribute): void
    {
        foreach ($messages as $message) {
            $this->denyAccessUnlessGranted($attribute, $message);
        }
    }

    /**
     * Whether the request came from a Drafts list (DraftsView). The list names
     * itself in the body, as it does for All Mail below.
     */
    private function inDraftsList(Request $request): bool
    {
        $body = $request->getPayload()->all();

        return $this->draftsView->names((string) ($body['scope'] ?? ''), (string) ($body['value'] ?? ''));
    }

    /**
     * How a row acted on from All Mail is redrawn: archived or snoozed, it is
     * still in that list (LabelRole::AllMail), so it is replaced rather than
     * removed — and drawn with the account dot only in the list across every
     * account, as the unified Inbox draws it.
     *
     * The list names itself in the request body, as it does for Move to.
     * Read after the action has been authorised on the messages themselves,
     * and only ever deciding what the row looks like.
     *
     * @return array{stays: bool, unified: bool}
     */
    private function allMailRow(Request $request, ?MessageThread $thread): array
    {
        $body  = $request->getPayload()->all();
        $scope = (string) ($body['scope'] ?? '');
        $value = (string) ($body['value'] ?? '');
        $user  = $this->getUser();

        if (false === AllMailView::names($scope) || null === $thread || false === $user instanceof User) {
            return ['stays' => false, 'unified' => true];
        }

        return [
            'stays'   => $this->allMail->holds($thread, $user, $value),
            'unified' => AllMailView::isUnified($value),
        ];
    }
}

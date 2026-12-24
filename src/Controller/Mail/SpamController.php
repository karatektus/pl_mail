<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\Mail\MailboxAccess;
use App\Service\Mail\MoveToService;
use App\Service\Mail\SpamSenderResolver;
use App\Service\Mail\StatusUndoService;
use App\Service\Rule\SpamFilterCreator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The spam button: move one conversation to Spam, and optionally make the
 * filter that does the same to whatever its sender writes next.
 *
 * Two routes, because the button is a menu. The first renders what the menu
 * offers for this conversation — which depends on who it is from, and that is
 * worked out here rather than rendered into every row of a list of fifty. The
 * second does it.
 *
 * The move itself is "Move to → Spam" and goes through the same service, so
 * what leaves which list, what the provider is told and what an Undo puts back
 * are all exactly what they are from the picker. What this adds is the filter.
 *
 * One conversation at a time. A selection has no single sender to offer a
 * filter for; the list toolbar's own button moves it and offers nothing else.
 */
#[Route('/status/thread/{id}', name: 'app_status_spam_', requirements: ['id' => '\d+'])]
#[IsGranted('ROLE_USER')]
final class SpamController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    private const string NO_FILTER = 'none';

    public function __construct(
        private readonly MessageThreadRepository $threads,
        private readonly SpamSenderResolver      $senders,
        private readonly SpamFilterCreator       $filters,
        private readonly MoveToService           $moveTo,
        private readonly StatusUndoService       $undo,
        private readonly TranslatorInterface     $translator,
        private readonly MailboxAccess           $access,
    ) {
    }

    /** The menu's contents for this conversation. A fragment, loaded when the button is pressed. */
    #[Route('/spam-menu', name: 'menu', methods: ['GET'])]
    public function menu(int $id): Response
    {
        /** @var User $user */
        $user   = $this->getUser();
        $thread = $this->thread($id, $user);

        // Without the filter, the menu is the move alone: a member of an
        // organisation mailbox who may organize but not manage it (#1096).
        $mayFilter = null !== $thread->account && $this->access->mayFilterSpam($user, $thread->account);

        return $this->render('mail/_spam_menu_panel.html.twig', [
            'sender' => true === $mayFilter ? $this->senders->of($thread, $user) : null,
        ]);
    }

    #[Route('/spam', name: 'report', methods: ['POST'])]
    public function report(Request $request, int $id): Response
    {
        $this->assertCsrf($request, 'ajax');

        /** @var User $user */
        $user   = $this->getUser();
        $thread = $this->thread($id, $user);

        $body = json_decode($request->getContent(), true);
        $body = is_array($body) ? $body : [];

        $filter = (string) ($body['filter'] ?? self::NO_FILTER);

        // Refused before anything moves: a request that asked for a filter and
        // got only the move would be half obeyed, with a toast that could not
        // say which half.
        if (self::NO_FILTER !== $filter && false === in_array($filter, SpamFilterCreator::SCOPES, true)) {
            throw new BadRequestHttpException('Unknown filter.');
        }

        if (self::NO_FILTER !== $filter && (null === $thread->account || false === $this->access->mayFilterSpam($user, $thread->account))) {
            throw $this->createAccessDeniedException('Only somebody who manages the mailbox writes its filter.');
        }

        $sender = self::NO_FILTER === $filter ? null : $this->senders->of($thread, $user);

        if (self::NO_FILTER !== $filter && null === $sender) {
            throw new BadRequestHttpException('This conversation has no sender to filter.');
        }

        // The mailbox owner's Spam and lists, as the whole-view job plans it
        // (RunBulkStatusHandler): its mail wears the owner's system labels,
        // and in an organisation mailbox (#1096) that is the mailbox's own
        // Spam, the one every member sees — never the reporter's.
        $owner  = $thread->account->usr ?? $user;
        $target = $this->moveTo->systemTarget($owner, 'spam');

        if (null === $target) {
            throw $this->createAccessDeniedException('No spam label.');
        }

        $scope = (string) ($body['scope'] ?? '');
        $value = (string) ($body['value'] ?? '');
        $move  = $this->moveTo->plan($owner, $target, $scope, $value);

        // Pressed on mail that is already in Spam, from the Spam list. The
        // button is not drawn there; the honest answer to a caller that posts
        // anyway is that nothing happened.
        if (true === $move->isNoop) {
            return $this->renderTurboStream('thread/status/_bulk.stream.html.twig', [
                'count'   => 0,
                'threads' => [],
                'leaves'  => false,
            ]);
        }

        $undoToken = $this->undo->remember($thread->messages);

        $this->moveTo->move([$thread], $move);

        $message = null;

        if (null !== $sender) {
            [$rule, $created] = $this->filters->create($user, $sender, $filter, $thread->account);

            // Only a rule this press made goes back with the Undo.
            if (true === $created) {
                $this->undo->alsoRemove($undoToken, $rule);
            }

            $message = $this->translator->trans('toast.spam_filtered', [
                '%sender%' => $this->filters->pattern($sender, $filter),
            ]);
        }

        return $this->renderTurboStream('thread/status/_moved_to.stream.html.twig', [
            'count'     => 1,
            'threads'   => [$thread],
            'label'     => $target,
            'staying'   => true === $this->moveTo->staysInView($thread, $user, $scope, $value) ? [$thread] : [],
            'undoToken' => $undoToken,
            'message'   => $message,
        ]);
    }

    /**
     * The conversation, for its owner or — in an organisation mailbox — a
     * member who may organize it (#1096). Somebody who cannot read it gets the
     * voter's answer; a reader who may not report it is refused as well.
     */
    private function thread(int $id, User $user): MessageThread
    {
        $thread = $this->threads->find($id);

        if (null === $thread) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(MailboxVoter::READ, $thread);

        if (null === $thread->account || false === $this->access->mayReportSpam($user, $thread->account)) {
            throw $this->createAccessDeniedException('Only the owner reports this mailbox\'s mail as spam.');
        }

        return $thread;
    }
}

<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Domain\DTO\Mail\ComposeContext;
use App\Domain\DTO\Mail\MailtoLink;
use App\Domain\Exception\SealRefused;
use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Entity\User\User;
use App\Infrastructure\Messaging\Message\SendMessageMessage;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\Message\MessageSendRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\Crypto\SealedDrafts;
use App\Service\Label\LabelChangePropagator;
use App\Service\Mail\ComposeFormFactory;
use App\Service\Mail\ComposeWindow;
use App\Service\Mail\DefaultBccProvider;
use App\Service\Mail\DefaultReplyToProvider;
use App\Service\Mail\DraftAddressFields;
use App\Service\Mail\DraftAttachmentService;
use App\Service\Mail\DraftPersister;
use App\Service\Mail\ForwardAsAttachment;
use App\Service\Mail\ForwardedAttachments;
use App\Service\Mail\InvalidScheduleException;
use App\Service\Mail\MessageEraser;
use App\Service\Mail\ReplyDraftBuilder;
use App\Service\Mail\ScheduledSendResolver;
use App\Service\Mail\SendAndArchive;
use App\Service\Mail\SendsUnderWay;
use App\Service\Mail\UndoSendWindow;
use App\Service\Mail\SenderResolver;
use App\Service\Mail\SendSize\SendSizeCheck;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Label-based compose: the From selector is an Account (unmapped form field),
 * not a Mailbox. Drafts carry the chosen account's Drafts label; for plain-
 * IMAP accounts the physical Drafts folder is attached as mailbox, for Gmail
 * accounts mailbox stays null.
 *
 * What a draft *is* — how it is addressed, saved, threaded, attached to and
 * announced — lives in App\Service\Mail, next to the JMAP writer that has to
 * agree with it. What is left here is the part that only makes sense in front
 * of a browser: which frame the window is in, which template answers, and who
 * is allowed to ask.
 */
#[Route('/compose', name: 'app_compose_')]
class ComposeController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    // How long a send is held and how long its cancel is offered are the
    // user's (#1228) and come from UndoSendWindow, which also says why the
    // cancel window is shorter than the hold. They were constants here.

    /**
     * The window's draft was saved by the request that opened it, to hold the
     * files or pictures a forward or reply copies — not because anything was
     * written. Closed untouched, the composer deletes it again (#1206): an
     * untouched reply or forward leaves no draft (#1216), and a draft the
     * server made only to hang copies off is no exception to that.
     *
     * A render-time extra rather than part of the context, on purpose: only
     * the first render of the window is the one the server saved for. Any
     * later render — a validation error, a cancelled send — is of a draft
     * somebody has since worked on, and must not be deleted on close.
     */
    private const string OPENED_SAVED = 'openedSaved';

    /**
     * The field the Send pill and its Send & archive entry post: "1" to file
     * the conversation once the mail has gone, "0" not to. Absent means the
     * person's default. See SendAndArchive.
     */
    public const string ARCHIVE_AFTER_SEND = 'archive_after_send';

    public function __construct(
        private readonly EntityManagerInterface  $em,
        private readonly MessageRepository       $messageRepository,
        private readonly MessageSendRepository $messageSendRepository,
        private readonly ComposeWindow           $window,
        private readonly ComposeFormFactory      $formFactory,
        private readonly MessageBusInterface     $bus,
        private readonly ReplyDraftBuilder       $replyDrafts,
        private readonly DraftPersister          $drafts,
        private readonly DraftAttachmentService  $draftAttachments,
        private readonly ForwardedAttachments    $forwardedAttachments,
        private readonly ForwardAsAttachment     $forwardAsAttachment,
        private readonly MessageThreadRepository $threadRepository,
        private readonly DraftAddressFields      $addressFields,
        private readonly SenderResolver          $senders,
        private readonly MessageEraser           $eraser,
        private readonly LabelChangePropagator   $labelChanges,
        private readonly TranslatorInterface     $translator,
        private readonly ScheduledSendResolver   $schedules,
        private readonly RequestStack            $requestStack,
        private readonly SealedDrafts            $sealedDrafts,
        private readonly DefaultBccProvider      $defaultBcc,
        private readonly DefaultReplyToProvider  $defaultReplyTo,
        private readonly SendSizeCheck           $sendSize,
        private readonly UndoSendWindow          $undoSend,
        private readonly SendAndArchive          $sendAndArchive,
        private readonly SendsUnderWay           $underWay,
    )
    {
    }

    #[Route('/new', name: 'new', methods: ['GET'])]
    #[Route('/edit/{id}', name: 'edit', methods: ['GET'])]
    public function compose(ComposeContext $ctx, ?Message $message = null): Response
    {
        if (null === $message) {
            $account = $this->window->defaultAccountFor($this->currentUser());

            // A fresh install has no account, and Message::$account is not
            // nullable — so composing used to fatal at exactly the moment the
            // app is emptiest. Say what is missing instead.
            if (null === $account) {
                return $this->render('compose/_no_account.html.twig', [], new Response(null, Response::HTTP_OK));
            }

            $message = new Message();
            $message->account = $account;

            // A blank message still starts signed. Seeded here rather than in
            // the browser so the body the editor opens with is the body an
            // autosave would store — a signature added client-side after
            // render is one the "has the user typed anything yet" guard
            // (minChars) would have to be taught to ignore.
            //
            // With an empty paragraph ABOVE it, and that paragraph is not
            // decoration: a body consisting only of the signature block has
            // nowhere to write, so the caret lands INSIDE the signature and
            // the first thing typed becomes part of it — and is then thrown
            // away by the next From switch, which replaces the block. Same
            // `<div><br></div>` ReplyDraftBuilder puts above a quote, for the same
            // reason.
            $message->bodyHtml = $this->window->signatureSeed($account);

            $link = $this->mailtoLink();

            if (null === $link) {
                $message->toAddresses = $this->addressedTo();
            } else {
                // Above the signature, as a person would have typed it. Not a
                // draft yet: nothing is saved until the first autosave, so a
                // link opened by mistake leaves nothing behind but the window.
                $message->toAddresses  = [] === $link->to ? null : $link->to;
                $message->ccAddresses  = [] === $link->cc ? null : $link->cc;
                $message->bccAddresses = [] === $link->bcc ? null : $link->bcc;
                $message->subject      = '' === $link->subject ? null : $link->subject;
                $message->bodyHtml     = $link->bodyHtml() . $message->bodyHtml;
            }

            // After the link's own recipients, so a mailto: that already names
            // the backup address does not get it twice. Only here, on a window
            // being built: a saved draft reopened below keeps the Bcc row the
            // sender left it with.
            $this->defaultBcc->applyTo($message, $account, $account->displayAddress);
            $this->defaultReplyTo->applyTo($message, $account, $account->displayAddress);
        } else {
            $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $message);
            $this->assertEditableDraft($message);

            // A window opened now would outlive the draft in it.
            if (true === $this->underWay->has($message->id)) {
                return $this->render('compose/_being_sent.html.twig');
            }

            $account = $message->account;
        }

        $form = $this->formFactory->create($message, $ctx, $this->currentUser());
        $form->get('account')->setData($this->senders->tokenFor($message, $account));
        $this->addressFields->hydrate($form, $message, $this->getUser());

        return $this->renderWindow($form, $message, $ctx);
    }

    /**
     * The message a `mailto:` link asked for: `?mailto=`, which is where the
     * browser puts the whole link when plMail is its handler for the scheme
     * (registerProtocolHandler and the manifest's protocol_handlers both name
     * /compose/new?mailto=%s), and where a mailto: clicked inside a message is
     * sent. Null when there is none, or when it is not a mailto: at all.
     *
     * The same parameter for both on purpose: a page-level visit to this URL is
     * redirected into the dock with its query intact (see renderWindow), so the
     * browser handler needs no route of its own, and login sends a signed-out
     * reader back to it like any other page.
     */
    private function mailtoLink(): ?MailtoLink
    {
        $query = $this->requestStack->getCurrentRequest()?->query;

        return MailtoLink::parse((string) $query?->get('mailto', ''));
    }

    /**
     * The recipient a link asked for: `?to=` (and `name=`), as the contact
     * page's email links send. Nothing for an address that is not one — the
     * link is a URL anybody can type.
     *
     * @return list<array{name: ?string, address: string}>|null
     */
    private function addressedTo(): ?array
    {
        $query = $this->requestStack->getCurrentRequest()?->query;
        $email = AddressHelper::email((string) $query?->get('to', ''));

        if (false === AddressHelper::isValidEmail($email)) {
            return null;
        }

        $name = trim((string) $query?->get('name', ''));

        return [['name' => '' === $name ? null : mb_substr($name, 0, 255), 'address' => $email]];
    }

    #[Route('/reply/{id}', name: 'reply', methods: ['GET'])]
    public function reply(ComposeContext $ctx, Message $original): Response
    {
        return $this->replyWindow($ctx, $original);
    }

    #[Route('/reply-all/{id}', name: 'reply_all', methods: ['GET'])]
    public function replyAll(ComposeContext $ctx, Message $original): Response
    {
        return $this->replyWindow($ctx, $original, replyAll: true);
    }

    /**
     * Reply to a message with a signed copy of one of its PDF attachments.
     *
     * One request, not three. The browser could open the reply, wait for the
     * frame, dig the draft id out of it and then post the file — that is three
     * round trips and three ways to end up with a draft nobody attached
     * anything to. The window this answers with already has the chip on it.
     *
     * What is trusted here, and what is not: the BYTES are the browser's, and
     * everything said about them is re-established on this side. The type comes
     * from finfo over the uploaded file, which is the magic-byte check —
     * `%PDF-` is not spelled out here because getMimeType() already reads it,
     * and a hand-rolled prefix test would be the weaker of the two. The
     * FILENAME is derived from the original part rather than taken from the
     * upload, because a client-supplied name is a path and an extension we
     * would then be storing and echoing back.
     */
    #[Route('/reply-signed/{id}', name: 'reply_signed', methods: ['POST'])]
    public function replySigned(Request $request, ComposeContext $ctx, MessagePart $part): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $part);
        $this->assertCsrf($request, 'reply_signed' . $part->id);

        $file = $request->files->get('document');

        if (false === $file instanceof UploadedFile || false === $file->isValid()) {
            throw new BadRequestHttpException('No document.');
        }

        // finfo over the bytes, which IS the magic-byte check. Written out
        // rather than delegated to PdfAttachment::matches(), which reads a
        // DECLARED type and is right for deciding whether to offer a reader —
        // and wrong for deciding whether to store what a browser just posted.
        if ('application/pdf' !== $file->getMimeType()) {
            throw new BadRequestHttpException('Not a PDF.');
        }

        if ($file->getSize() > DraftAttachmentService::MAX_BYTES) {
            throw new BadRequestHttpException('Too large.');
        }

        $original = $part->message;

        $ctx     = $ctx->withReplyTo($original->id);
        $account = $this->replyAccount($original);
        $draft   = $this->replyDrafts->reply($original, $account);

        // Saved before the file is attached, because the bytes are bucketed by
        // message id and a draft the reply window has merely built does not
        // have one yet — the browser's first autosave is what usually creates
        // the row, and there is no autosave before this.
        $draft->sentBy = $this->currentUser();
        $this->drafts->save($draft, $account);

        $this->draftAttachments->attachBytes(
            $draft,
            $this->signedName($part),
            'application/pdf',
            (string) file_get_contents($file->getPathname()),
        );

        $this->embedQuotedImages($original, $draft, $account);

        return $this->composeWindow($ctx, $draft, $account);
    }

    /**
     * What the signed copy is called, derived here rather than accepted.
     *
     * A name posted by the client is a path and an extension that we would then
     * store and hand back on download. This one comes off the part being
     * signed, so it inherits whatever the sender called it, with the suffix
     * that says what happened to it.
     */
    private function signedName(MessagePart $part): string
    {
        $name = basename((string) ($part->filename ?: 'document.pdf'));
        $stem = preg_replace('/\.pdf$/i', '', $name);

        return ('' === $stem || null === $stem ? 'document' : $stem) . '-signed.pdf';
    }

    /**
     * The images the quoted original shows, copied onto a draft that is already
     * saved (#1206) — saved because the copies are bucketed by message id.
     *
     * Saved again when any came along: embed() marks the quote's references as
     * the draft's own, and the row has to hold the body the window shows even
     * when the window is closed before its first autosave. One copy for the
     * forward and every kind of reply, so they cannot come to differ.
     */
    private function embedQuotedImages(Message $original, Message $draft, Account $account): void
    {
        if (0 < $this->forwardedAttachments->embed($original, $draft)) {
            $this->drafts->save($draft, $account);
        }
    }

    /**
     * The body reply() and replyAll() share, which was the whole of both.
     */
    private function replyWindow(ComposeContext $ctx, Message $original, bool $replyAll = false): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $original);

        $ctx     = $ctx->withReplyTo($original->id);
        $account = $this->replyAccount($original);
        $draft   = $this->replyDrafts->reply($original, $account, replyAll: $replyAll);

        // The images the quoted original shows come along, as on a forward;
        // its files do not. A reply to a mail without such images stays
        // unsaved until its first autosave, as before.
        if (false === $this->forwardedAttachments->showsImages($original)) {
            return $this->composeWindow($ctx, $draft, $account);
        }

        $draft->sentBy = $this->currentUser();
        $this->drafts->save($draft, $account);
        $this->embedQuotedImages($original, $draft, $account);

        return $this->composeWindow($ctx, $draft, $account, [self::OPENED_SAVED => true]);
    }

    /**
     * The account a reply or forward starts on: the original's mailbox when
     * this person may write from it, else their own default. Replying needs
     * that right (#1008), so a reply always starts on the mailbox; a member
     * who may only read forwards from their own address.
     */
    private function replyAccount(Message $original): ?Account
    {
        if ($this->isGranted(MailboxVoter::DRAFT, $original)) {
            return $original->account;
        }

        return $this->window->defaultAccountFor($this->currentUser());
    }

    /**
     * A built draft, dressed as the window that edits it.
     *
     * @param array<string, mixed> $extra render-time variables, as renderWindow() takes them
     */
    private function composeWindow(ComposeContext $ctx, Message $draft, Account $account, array $extra = []): Response
    {
        $form = $this->formFactory->create($draft, $ctx, $this->currentUser());
        $form->get('account')->setData($this->senders->tokenFor($draft, $account));
        $this->addressFields->hydrate($form, $draft, $this->getUser());

        return $this->renderWindow($form, $draft, $ctx, $extra);
    }

    #[Route('/forward/{id}', name: 'forward', methods: ['GET'])]
    public function forwardMessage(ComposeContext $ctx, Message $original): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $original);

        $account = $this->replyAccount($original);
        $draft   = $this->replyDrafts->forward($original);

        // The window behaves differently for a forward — the caret belongs in
        // To (the quote IS the content; the missing piece is who gets it), and
        // the empty-body question would be asked about a body that is not
        // empty. The mode is how the client knows which case it is in.
        //
        // On the CONTEXT rather than as a render-time extra, and that is the
        // fix for a real bug: an extra is set by this action and lost by every
        // other render of the same window. Cancel a forward and the window
        // that came back was a plain new message, so sending it again asked
        // whether you meant to send an empty mail — about the forward in it.
        // The context rides in the URL, so it survives the trip.
        $ctx = $ctx->withMode(ComposeContext::MODE_FORWARD);

        // The files go with it. Saved first, like the signed reply, because
        // the bytes are bucketed by message id and a draft the window has
        // merely built does not have one — the window then edits that row
        // instead of creating one on its first autosave. A mail with nothing
        // to copy stays unsaved, as before. The images the body shows come
        // along too.
        $saved = false;

        if (true === $this->forwardedAttachments->has($original)) {
            $draft->sentBy = $this->currentUser();
            $this->drafts->save($draft, $account);
            $this->forwardedAttachments->copy($original, $draft);
            $this->embedQuotedImages($original, $draft, $account);
            $saved = true;
        }

        return $this->composeWindow($ctx, $draft, $account, [self::OPENED_SAVED => $saved]);
    }

    /**
     * Forward as attachment (#1199): a window with each original attached as
     * an .eml instead of quoted.
     *
     * `messages[]` names emails, `conversations[]` conversations — the two
     * kinds of row a list shows (#615) — and a conversation stands for its
     * newest message (ForwardAsAttachment::newestOf()). The message menu sends
     * one email, the list toolbar whatever is ticked. Not `thread`, which
     * already names the conversation an inline window belongs to
     * (ComposeContext) and is read as a single id.
     *
     * Reading is the right it needs, as for a plain forward, and the window
     * starts on the first message's mailbox when the reader may write from
     * it. Saved before attaching, because the bytes are bucketed by message
     * id. An original that cannot be had is named in the window rather than
     * left out without a word.
     */
    #[Route('/forward-attached', name: 'forward_attached', methods: ['GET'])]
    public function forwardAttached(Request $request, ComposeContext $ctx): Response
    {
        $originals = $this->forwardOriginals($request);

        if ([] === $originals) {
            throw $this->createNotFoundException();
        }

        foreach ($originals as $original) {
            $this->denyAccessUnlessGranted(MailboxVoter::READ, $original);
        }

        $account = $this->replyAccount($originals[0]);
        $draft   = $this->replyDrafts->forwardAsAttachment($originals, $account);
        $ctx     = $ctx->withMode(ComposeContext::MODE_FORWARD);

        $draft->sentBy = $this->currentUser();
        $this->drafts->save($draft, $account);

        $missing = $this->forwardAsAttachment->attach($originals, $draft);

        $form = $this->formFactory->create($draft, $ctx, $this->currentUser());
        $form->get('account')->setData($this->senders->tokenFor($draft, $account));
        $this->addressFields->hydrate($form, $draft, $this->getUser());

        foreach ($missing as $original) {
            $form->addError(new FormError($this->translator->trans('compose.forward_attached.missing', [
                '%subject%' => '' === trim((string) $original->subject) ? $this->translator->trans('mail.no_subject') : $original->subject,
            ])));
        }

        return $this->renderWindow($form, $draft, $ctx);
    }

    /**
     * The messages a forward-as-attachment link names, in the order it names
     * them, each once. Ids that name nothing are dropped; the list is capped
     * at ForwardAsAttachment::MAX_MESSAGES.
     *
     * @return list<Message>
     */
    private function forwardOriginals(Request $request): array
    {
        $ids = static fn (string $key): array => array_slice(array_values(array_unique(array_filter(
            array_map('intval', array_filter($request->query->all($key), 'is_scalar')),
            static fn (int $id): bool => $id > 0,
        ))), 0, ForwardAsAttachment::MAX_MESSAGES);

        $originals = [];

        foreach ($ids('messages') as $id) {
            $message = $this->messageRepository->find($id);

            if (null !== $message && false === $message->isDraft()) {
                $originals[$message->id] = $message;
            }
        }

        foreach ($ids('conversations') as $id) {
            $thread  = $this->threadRepository->find($id);
            $message = null === $thread ? null : $this->forwardAsAttachment->newestOf($thread);

            if (null !== $message) {
                $originals[$message->id] = $message;
            }
        }

        return array_slice(array_values($originals), 0, ForwardAsAttachment::MAX_MESSAGES);
    }

    #[Route('/draft', name: 'form_new', methods: ['POST'])]
    #[Route('/draft/{id}', name: 'form_edit', methods: ['POST'])]
    public function draft(Request $request, ComposeContext $ctx, ?Message $message = null): Response
    {
        if (null === $message) {
            $message = new Message();
            $message->account = $this->window->defaultAccountFor($this->currentUser());
        } else {
            $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $message);
            $this->assertEditableDraft($message);
        }

        $this->applyReplyContext($message, $ctx);
        $form = $this->formFactory->create($message, $ctx, $this->currentUser());

        $form->handleRequest($request);

        // The address rows are unmapped: copied onto the draft here.
        $this->addressFields->apply($form, $message);

        if ($form->isSubmitted() && $form->isValid()) {
            $token   = $form->get('account')->getData();
            $account = $this->senders->accountFor($token, $this->getUser())
                ?? $message->account
                ?? $this->window->defaultAccountFor($this->currentUser());

            if (null === $account) {
                throw $this->createNotFoundException('No active account to compose from.');
            }

            // Who wrote it, apart from the From address (#1004): checked
            // again when the send runs.
            $message->sentBy = $this->currentUser();

            $this->drafts->save(
                $message,
                $account,
                $this->senders->addressFor($token, $account, $this->getUser()),
                $this->senders->nameFor($token, $account, $this->getUser()),
            );

            $refusal = $this->acceptSealed($request, $message, sending: false);

            if (null !== $refusal) {
                $form->addError(new FormError($refusal));

                return $this->renderWindow($form, $message, $ctx);
            }

            return $this->renderWindow($form, $message, $ctx, ['saved' => true]);
        }

        return $this->renderWindow($form, $message, $ctx);
    }

    #[Route('/send', name: 'mail_send', methods: ['POST'])]
    #[Route('/send/{id}', name: 'mail_send_draft', methods: ['POST'])]
    public function send(Request $request, ComposeContext $ctx, ?Message $message): Response
    {
        $gone = null;

        if (null === $message) {
            $message = new Message();
        } else {
            $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $message);

            // The form writes into the message it is given, so what was typed
            // in a window left open goes into a message of its own and never
            // into the one that has been sent. Sealed mail keeps its answer
            // below: its text is not here to compare or to keep.
            if (null !== $message->sentAt && null === $message->crypto && false === $message->sealedDraft) {
                $gone    = $message;
                $message = $this->successorOf($gone);
            }
        }

        $this->applyReplyContext($message, $ctx);
        $form = $this->formFactory->create($message, $ctx, $this->currentUser(), ['Default', 'send']);

        $form->handleRequest($request);

        // Apply Tom Select address fields
        $this->addressFields->apply($form, $message);

        if ($form->isSubmitted() && $form->isValid()) {
            if (null !== $gone) {
                return $this->sentBefore($form, $gone, $message, $ctx);
            }

            if (null !== $message->sentAt) {
                return $this->sendResponse($message, $ctx);
            }

            // Belt and braces behind the Count constraint in ComposeType.
            //
            // That rule proves the *selection* is not empty; this proves the
            // addresses about to go on the wire are addresses. They reach here
            // from Contact rows, which are only ever created from a validated
            // address — but a row can also arrive from a sync, an import or a
            // restore, and none of those are this form. Refusing here means
            // there is no path through the controller that dispatches a send
            // to something that is not an address.
            $unsendable = $this->window->firstUnsendableAddress($message);

            if (null !== $unsendable) {
                $form->get('toAddresses')->addError(new FormError(
                    $this->translator->trans(
                        'compose.recipient_invalid',
                        ['{{ address }}' => $unsendable],
                        'validators',
                    ),
                ));

                return $this->renderWindow($form, $message, $ctx);
            }

            $token   = $form->get('account')->getData();
            $account = $this->senders->accountFor($token, $this->getUser())
                ?? $message->account
                ?? $this->window->defaultAccountFor($this->currentUser());

            if (null === $account) {
                throw $this->createNotFoundException('No active account to send from.');
            }

            // Who wrote it, apart from the From address (#1004): checked
            // again when the send runs.
            $message->sentBy = $this->currentUser();

            $this->drafts->save(
                $message,
                $account,
                $this->senders->addressFor($token, $account, $this->getUser()),
                $this->senders->nameFor($token, $account, $this->getUser()),
            );

            // Drafts only (#1008): the draft is kept in the mailbox, for somebody
            // who may send from it to send.
            if (false === $this->isGranted(MailboxVoter::SEND, $account)) {
                $form->addError(new FormError($this->translator->trans('compose.draft_only_refused', [
                    '%mailbox%' => $account->name ?? $account->email ?? '',
                ])));

                return $this->renderWindow($form, $message, $ctx);
            }

            $refusal = $this->acceptSealed($request, $message, sending: true);

            if (null !== $refusal) {
                $form->addError(new FormError($refusal));

                return $this->renderWindow($form, $message, $ctx);
            }

            // After the seal, which may have replaced the body (#1205).
            $tooLarge = $this->sendSize->refusal($message, $account);

            if (null !== $tooLarge) {
                $form->addError(new FormError($tooLarge));

                return $this->renderWindow($form, $message, $ctx);
            }

            // The row's schedule as it stands, usually none: the envelope is
            // only honoured while the row still says the same. See
            // SendMessageMessage. Held for the user's undo window (#1228);
            // Off dispatches with no delay at all rather than a DelayStamp of
            // nothing, so the send is not routed through the delayed queue.
            $hold = $this->undoSend->holdMs($this->currentUser());

            $answered = $this->conversationToArchive($request, $message, $ctx);

            // Before the dispatch: with the undo window off the worker may be
            // done, and have taken the mark off a failed send, before this
            // request is.
            $this->underWay->begin((int) $message->id);

            $this->bus->dispatch(
                new SendMessageMessage(
                    $message->id,
                    $message->submissionSendAt,
                    $answered?->id,
                    null !== $answered ? SendAndArchive::newestIn($answered) : null,
                ),
                $hold > 0 ? [new DelayStamp($hold)] : [],
            );

            return $this->sendResponse($message, $ctx);
        }

        return $this->renderWindow($form, $message, $ctx);
    }

    /**
     * Send later: the same message, the same checks, a longer hold.
     *
     * Deliberately a near-twin of send() rather than a flag on it. The two
     * differ in exactly one line — the DelayStamp — and everything before it
     * has to be identical, because a scheduled send is a send: the same
     * recipient validation, the same firstUnsendableAddress() refusal, the same
     * DraftPersister::save(). A mail held until Monday that turns out on Monday
     * to have an unsendable address is a bounce nobody is watching for, three
     * days after the window that could have said so was closed.
     *
     * What it does NOT share is the send guard's hold. That delay *is* the
     * undo window (UndoSendWindow); here the hold is whatever was
     * asked for, and the cancel affordance is the schedule itself — the toast
     * and the menu both offer it for as long as the mail has not left.
     */
    #[Route('/schedule', name: 'mail_schedule', methods: ['POST'])]
    #[Route('/schedule/{id}', name: 'mail_schedule_draft', methods: ['POST'])]
    public function schedule(Request $request, ComposeContext $ctx, ?Message $message): Response
    {
        if (null === $message) {
            $message = new Message();
        } else {
            $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $message);
        }

        $this->applyReplyContext($message, $ctx);
        $form = $this->formFactory->create($message, $ctx, $this->currentUser(), ['Default', 'send']);

        $form->handleRequest($request);

        $this->addressFields->apply($form, $message);

        if (false === $form->isSubmitted() || false === $form->isValid()) {
            return $this->renderWindow($form, $message, $ctx);
        }

        // Already gone. Nothing to hold, and nothing the user can be told that
        // is not already on their screen.
        if (null !== $message->sentAt) {
            return $this->sendResponse($message, $ctx);
        }

        // The time first, before anything is written: a schedule the server
        // will not accept must not leave a saved draft looking scheduled.
        try {
            $user = $this->getUser();

            $sendAt = $this->schedules->resolve(
                (string) $request->request->get('schedule_at', ''),
                $user instanceof User ? $user : null,
            );
        } catch (InvalidScheduleException $refusal) {
            $form->addError(new FormError($this->translator->trans(
                $refusal->translationKey,
                ['%days%' => ScheduledSendResolver::maxDays()],
            )));

            return $this->renderWindow($form, $message, $ctx);
        }

        $unsendable = $this->window->firstUnsendableAddress($message);

        if (null !== $unsendable) {
            $form->get('toAddresses')->addError(new FormError(
                $this->translator->trans(
                    'compose.recipient_invalid',
                    ['{{ address }}' => $unsendable],
                    'validators',
                ),
            ));

            return $this->renderWindow($form, $message, $ctx);
        }

        $token   = $form->get('account')->getData();
        $account = $this->senders->accountFor($token, $this->getUser())
            ?? $message->account
            ?? $this->window->defaultAccountFor($this->currentUser());

        if (null === $account) {
            throw $this->createNotFoundException('No active account to send from.');
        }

        $message->sentBy = $this->currentUser();

        $this->drafts->save(
            $message,
            $account,
            $this->senders->addressFor($token, $account, $this->getUser()),
            $this->senders->nameFor($token, $account, $this->getUser()),
        );

        // Drafts only (#1008): the draft is kept in the mailbox, for somebody
        // who may send from it to send.
        if (false === $this->isGranted(MailboxVoter::SEND, $account)) {
            $form->addError(new FormError($this->translator->trans('compose.draft_only_refused', [
                '%mailbox%' => $account->name ?? $account->email ?? '',
            ])));

            return $this->renderWindow($form, $message, $ctx);
        }

        $refusal = $this->acceptSealed($request, $message, sending: true);

        if (null !== $refusal) {
            $form->addError(new FormError($refusal));

            return $this->renderWindow($form, $message, $ctx);
        }

        // A mail held until Monday that is too large is a refusal nobody is
        // watching for on Monday. See SendSizeCheck.
        $tooLarge = $this->sendSize->refusal($message, $account);

        if (null !== $tooLarge) {
            $form->addError(new FormError($tooLarge));

            return $this->renderWindow($form, $message, $ctx);
        }

        // Set after the save, because the save is what mints the id for a draft
        // that did not have one — and this is the column EmailSubmission/get
        // reads as `pending` (with sentAt still null), so the JMAP clients see
        // the schedule the moment it exists.
        $message->submissionSendAt = $sendAt;

        // Re-scheduling a draft whose previous hold was cancelled: the flag
        // SendMessageHandler reads has to be down again, or this envelope is
        // swallowed by the last cancel. The durable half is cleared for the
        // same reason EmailSubmissionSetMethod clears it on re-submission —
        // this submission is pending, not canceled.
        $message->cancelled            = false;
        $message->submissionCancelledAt = null;

        // And the claim with them. A previous send that failed releases its own
        // claim, but a draft that was claimed and then rescheduled must not
        // arrive at SendMessageHandler already looking owned — claimForSend()
        // would refuse it and the hold would expire in silence.
        $message->sendClaimedAt = null;

        $this->em->flush();

        $this->bus->dispatch(
            new SendMessageMessage($message->id, $message->submissionSendAt),
            [new DelayStamp($this->schedules->delayMs($sendAt))],
        );

        return $this->scheduleResponse($message, $ctx, $sendAt);
    }

    #[Route('/undo/{id}', name: 'mail_undo', methods: ['POST'])]
    public function undo(Request $request, ComposeContext $ctx, Message $message): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::SEND, $message);
        // The shared `ajax` token, sent by every fetch() caller in the X-CSRF-Token
        // header (assets/csrf.js). A logged-in session alone is not enough: this
        // route changes state, and any page the user visits can POST to it.
        $this->assertCsrf($request, 'ajax');

        // Whether the cancel arrived in time is decided in one statement, and
        // this is the answer to it. Before, nothing asked: the flag was written
        // and the composer confirmed unconditionally, so a cancel that lost the
        // race to SendMessageHandler still said "send cancelled" while the mail
        // was on the wire. Clicking cancel at 9.9s of a ten-second hold did
        // exactly that, reproducibly.
        //
        // Note this must be answered BEFORE the message is re-read for the
        // form: a lost cancel means the send is in flight or done, and what the
        // user needs then is the truth, not their draft back.
        if (false === $this->callOffSend($message)) {
            return $this->sendAlreadyGoneResponse($ctx, $message);
        }

        $form = $this->formFactory->create($message, $ctx, $this->currentUser());
        $form->get('account')->setData($this->senders->tokenFor($message, $message->account));
        $this->addressFields->hydrate($form, $message, $this->getUser());

        // Inline: pull the message back out of the thread and re-open the
        // editor where it was. Dock: the original toast + re-docked window.
        if (true === $ctx->inline) {
            return $this->renderTurboStream('compose/_inline_undo.stream.html.twig', [
                'form'         => $form,
                'message'      => $message,
                'ctx'          => $ctx,
                'threadEntity' => $message->thread,
                // The reopened editor is a full compose window, and the window
                // reads pickerIntegrations. The dock undo already learned this
                // (see below); the inline path renders the same window with
                // `only`, so without it the cancel flushed and then 500'd on
                // the reopen — the same silent draft-with-no-way-back the dock
                // undo used to leave, one frame over.
                'pickerIntegrations' => $this->window->pickerIntegrationsFor($this->currentUser()),
            ]);
        }

        // Every variable the window needs, and as a turbo-stream.
        //
        // This used to be a bare render() of form+message, which meant the
        // template reached _window.html.twig without `ctx` or
        // `pickerIntegrations` — and the window reads both. Under
        // strict_variables that is a 500; without it the integration picker
        // silently vanished and the frame/url params defaulted to the dock's.
        //
        // Either way the undo POST never returned a window, so the toast
        // faded and the draft was filed with no way back to it — while the
        // cancel above had already gone through. Cancelling a send has to
        // *reopen* what was being written, which is the whole point of it.
        return $this->renderTurboStream('compose/_dock_undo.stream.html.twig', [
            'form'    => $form,
            'message' => $message,
            'ctx'     => $ctx,
            'pickerIntegrations' => $this->window->pickerIntegrationsFor($this->currentUser()),
        ]);
    }

    /**
     * Call a scheduled send off from the list row, without opening anything.
     *
     * Same act as undo(), different surface — and the difference is the whole
     * point of it. undo() answers with the composer reopened, because it exists
     * to catch a send you regretted while its undo window was still running
     * and you were still looking at what you wrote. A hold set on Friday is
     * called off on Monday from a list of forty rows, where reopening the
     * window would be an interruption, not a rescue. So this one answers with
     * the row it was clicked on, redrawn.
     *
     * `type` and `draft_scope` come back with the request because the row is
     * the same partial rendered three ways: a thread row in a list, a bare
     * message row, and the Drafts variant that names the recipient rather than
     * the participants. Redrawing it from the message alone would swap one for
     * another under the pointer.
     */
    #[Route('/unschedule/{id}', name: 'mail_unschedule', methods: ['POST'])]
    public function unschedule(Request $request, Message $message): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::SEND, $message);
        $this->assertCsrf($request, 'ajax');

        // Already gone: nothing is written — not even `cancelled`, which on a
        // message SendMessageHandler has finished with means nothing and reads
        // like a lie — and submissionSendAt stays, because on a sent message it
        // is the record of when the mail was due.
        //
        // Not gone: the same question undo() asks, asked the same way. The row
        // on screen was rendered some time ago, so the hold may have come due
        // while the user was looking at it; callOffSend() is what distinguishes
        // "called off" from "you were too late", and the row has to be redrawn
        // as whichever it was. It used to assume the former unconditionally.
        $cancelled = null === $message->sentAt && $this->callOffSend($message);

        $thread = $message->thread;
        $type   = 'message' === $request->query->get('type') || null === $thread
            ? 'message'
            : 'thread';

        return $this->renderTurboStream('compose/_unschedule.stream.html.twig', [
            'row'         => 'thread' === $type ? $thread : $message,
            'type'        => $type,
            'draft_scope' => $request->query->getBoolean('draft_scope'),
            'cancelled'   => $cancelled,
        ]);
    }

    /**
     * Lower the flag SendMessageHandler reads, and take the hold off.
     *
     * `cancelled` is deliberately not recorded as a JMAP change: it is a flag
     * the handler reads and clears, and EmailMapper publishes nothing derived
     * from it. The message is still the same unsent draft it was a moment ago,
     * so waking every client for it would be a push about nothing changing.
     *
     * The hold is not private traffic, though. While submissionSendAt stands
     * with sentAt null, EmailSubmissionGetMethod reports the submission as
     * `pending` and every JMAP client shows a schedule — for mail the handler
     * has just been told to drop. Leaving it would have made cancelling a
     * scheduled send invisible everywhere except the browser that did it, and
     * permanent: nothing else ever clears that column for a message that never
     * leaves.
     *
     * Only while it has not left. On a sent message the column is the record of
     * when it was due, and EmailSubmission/get falls back to it; erasing that
     * would be rewriting history to undo something that already happened.
     *
     * Answers whether the cancel actually took. False means SendMessageHandler
     * had already claimed the message and the mail is gone or going — see
     * MessageSendRepository::cancelSend(), which is where that is decided, and in
     * one statement so there is no window for the two to disagree.
     *
     * No longer writes through the entity, and that is the point rather than a
     * detail. Setting a property and flushing is a read-modify-write across the
     * whole request, and the handler's send used to fit inside it; the UPDATE
     * below is the same decision compressed into something the database
     * serialises for us. The entity is refreshed afterwards only so the caller
     * renders what the row now says.
     */
    private function callOffSend(Message $message): bool
    {
        $won = $this->messageSendRepository->cancelSend((int) $message->id);

        if (true === $won) {
            $this->underWay->end((int) $message->id);
        }

        // The row moved underneath the entity either way — we won and it is
        // cancelled, or we lost and the handler is writing sentAt onto it.
        $this->em->refresh($message);

        return $won;
    }

    /** An empty message in the same conversation as one that has been sent. */
    private function successorOf(Message $gone): Message
    {
        $message             = new Message();
        $message->account    = $gone->account;
        $message->thread     = $gone->thread;
        $message->inReplyTo  = $gone->inReplyTo;
        $message->references = $gone->references;

        return $message;
    }

    /**
     * Send, pressed in a window whose message had already gone.
     *
     * Nothing is sent: answering as if it had been is how a correction typed
     * after the mail left was lost. Unchanged, the window only has to close.
     * Changed, the text is kept as a draft of its own and the window says so.
     *
     * @param FormInterface<Message> $form
     */
    private function sentBefore(FormInterface $form, Message $gone, Message $typed, ComposeContext $ctx): Response
    {
        if (true === $this->saysTheSame($gone, $typed)) {
            return $this->renderTurboStream('compose/_already_sent.stream.html.twig', [
                'message' => $gone,
                'thread'  => $gone->thread,
                'ctx'     => $ctx,
            ]);
        }

        $token   = $form->get('account')->getData();
        $account = $this->senders->accountFor($token, $this->getUser()) ?? $gone->account;

        $typed->sentBy = $this->currentUser();

        $this->drafts->save(
            $typed,
            $account,
            $this->senders->addressFor($token, $account, $this->getUser()),
            $this->senders->nameFor($token, $account, $this->getUser()),
        );

        $form->addError(new FormError($this->translator->trans('compose.status.sent_elsewhere_kept')));

        return $this->renderWindow($form, $typed, $ctx);
    }

    private function saysTheSame(Message $gone, Message $typed): bool
    {
        $text  = static fn (?string $body): string => trim((string) preg_replace('/\s+/u', ' ', $body ?? ''));
        $to    = static fn (Message $message): array => array_map(
            static fn (array $address): string => mb_strtolower((string) ($address['address'] ?? '')),
            [...$message->toAddresses ?? [], ...$message->ccAddresses ?? [], ...$message->bccAddresses ?? []],
        );
        $words = null !== $typed->bodyHtml && '' !== trim($typed->bodyHtml)
            ? $this->drafts->plainTextBody($typed->bodyHtml)
            : $typed->bodyText;

        return $text($gone->subject) === $text($typed->subject)
            && $text($gone->bodyText) === $text($words)
            && $to($gone) === $to($typed);
    }

    /**
     * The honest answer to a cancel that arrived too late.
     *
     * There is no draft to reopen here and nothing to undo: the message has
     * been claimed by the handler and is on its way out or already out. Saying
     * "send cancelled" and handing the window back — which is what this used to
     * do unconditionally — was the worst possible answer, because it told the
     * user the one thing that was not true about an action nobody can reverse.
     *
     * The window is not restored, deliberately. Restoring it would put an
     * editable copy of a mail that has been sent on screen, and the next
     * autosave would file it as a draft beside the sent copy.
     */
    private function sendAlreadyGoneResponse(ComposeContext $ctx, Message $message): Response
    {

        return $this->renderTurboStream('compose/_undo_too_late.html.twig', [
            'message' => $message,
            'thread'  => $message->thread,
            'ctx'     => $ctx,
        ]);
    }

    /**
     * A send changes nothing on screen — the window stays put and becomes its
     * own cancel.
     *
     * This used to branch: the dock got a toast with an Undo link and had its
     * window closed underneath it, the inline composer was replaced by a
     * countdown bar in the thread. Two surfaces, two lifetimes, and in both
     * cases the button the user had just pressed was gone by the time they
     * looked for a way back. Now there is one answer for both, and it only
     * hands the live window the URLs it cannot address by itself — see
     * compose/_sending.stream.html.twig.
     *
     * The toast is not deleted, only unused: compose/_send_toast.html.twig and
     * compose--undo-send are still here while this shape is reviewed.
     */
    private function sendResponse(Message $message, ComposeContext $ctx): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        $feedback = (string) $user->getSetting(
            User::SETTING_COMPOSE_SEND_FEEDBACK,
            User::SEND_FEEDBACK_OPTIMISTIC,
        );

        $cancelWindow = $this->undoSend->cancelMs($user);

        // Off (#1228): there is nothing to cancel, so there is nothing to
        // count down — in either shape. The window closes now and the message
        // is filed the way the end of a cancel window files it; the outcome
        // toast is the worker's, as always.
        if (0 === $cancelWindow) {
            return $this->sent($ctx, $message);
        }

        $undoUrl = $this->generateUrl(
            'app_compose_mail_undo',
            $ctx->urlParams() + ['id' => $message->id],
        );

        // The default. The composer closes now and the toast carries the undo —
        // see compose/_sent_optimistic.stream.html.twig for the trade between
        // the two, which is a real one in both directions.
        if (User::SEND_FEEDBACK_HOLD !== $feedback) {
            return $this->renderTurboStream('compose/_sent_optimistic.stream.html.twig', [
                'message' => $message,
                'thread'  => $message->thread,
                'ctx'     => $ctx,
                'undoUrl' => $undoUrl,
                // The CANCEL window, not the send delay — see UndoSendWindow.
                'cancelWindow' => $cancelWindow,
            ]);
        }

        return $this->renderTurboStream('compose/_sending.stream.html.twig', [
            'ctx'     => $ctx,
            'undoUrl'   => $undoUrl,
            'settleUrl' => $this->generateUrl(
                'app_compose_mail_sent',
                $ctx->urlParams() + ['id' => $message->id],
            ),
            // The CANCEL window, not the send delay. Offering the whole delay
            // is what let a click land after the worker had already claimed
            // the message — see UndoSendWindow.
            'cancelWindow' => $cancelWindow,
        ]);
    }

    /**
     * The cancel window has run out: file the message and close the window.
     *
     * Deliberately a separate request rather than something the send response
     * could have done, because it happens a cancel window after that response
     * and the difference between the two moments is the entire feature. Until
     * it runs, the composer is still on screen with the message in it and one
     * click calls the send off.
     *
     * Nothing here writes. It is a POST because it is an instruction and not a
     * resource — nothing should replay it out of a cache or a prefetch — and
     * it answers the same streams a too-late cancel does, because "this
     * message has gone" is the same fact either way.
     *
     * Safe to lose. If the browser is closed inside the window the mail still
     * goes; only the tidying is skipped, and the next render of the thread
     * shows the message where this would have put it.
     */
    #[Route('/sent/{id}', name: 'mail_sent', methods: ['POST'])]
    public function sent(ComposeContext $ctx, Message $message): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $message);

        return $this->renderTurboStream('compose/_sent.stream.html.twig', [
            'message' => $message,
            'thread'  => $message->thread,
            'ctx'     => $ctx,
        ]);
    }

    /**
     * A scheduled send closes the window and says when, wherever it was.
     *
     * Not sendResponse(): that one's inline branch appends the message to the
     * open conversation, because it IS going out and the countdown is the
     * cancel. A schedule has no countdown to run — the mail is not on its way
     * for hours — so the draft stays a draft, its row keeps its place in the
     * thread, and the only change on screen is the window closing and a toast
     * naming the time.
     *
     */
    private function scheduleResponse(Message $message, ComposeContext $ctx, \DateTimeImmutable $sendAt): Response
    {
        return $this->renderTurboStream('compose/_scheduled.stream.html.twig', [
            'message'   => $message,
            'ctx'       => $ctx,
            'sendAt'    => $sendAt,
            'thread'    => $message->thread,
            'cancelUrl' => $this->generateUrl(
                'app_compose_mail_undo',
                $ctx->urlParams() + ['id' => $message->id],
            ),
        ]);
    }

    /**
     * Whether a draft is still there, for a compose window that has it open.
     *
     * Asked when the user's mail changed: the draft may have been deleted in
     * another browser or on a phone (#1116), or have been sent underneath the
     * window. An answer either way rather than a 404, because a draft that has
     * gone is what is being asked about.
     */
    #[Route('/draft-exists/{id}', name: 'draft_exists', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function draftExists(int $id): JsonResponse
    {
        $message = $this->messageRepository->find($id);

        if (null === $message) {
            return new JsonResponse(['exists' => false, 'sent' => false]);
        }

        $this->denyAccessUnlessGranted(MailboxVoter::READ, $message);

        $sent = null !== $message->sentAt;

        return new JsonResponse(['exists' => false === $sent, 'sent' => $sent]);
    }

    /**
     * The conversation row for a draft, as its own turbo-frame. Used to put
     * the row back after the in-place editor closes, and to materialise the
     * row for a draft the autosave created while the reply box was open.
     */
    #[Route('/draft-row/{id}', name: 'draft_row', methods: ['GET'])]
    public function draftRow(Message $message): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $message);

        return $this->render('mail/_thread_message.html.twig', [
            'message'  => $message,
            'expanded' => false,
        ]);
    }

    /**
     * The conversation's message for one whose send has settled, as the frame
     * the worker's outcome stream put in its place.
     *
     * For a message built in the browser — a reply to encrypted mail, most
     * often. The conversation shows it as being sent while the send job holds
     * it, because there is nothing to read yet; once the job has finished,
     * mail/_send_outcome.stream.html.twig swaps it for a frame that loads
     * this. Rendered here, in the person's own request, rather than in the
     * worker: the message opens through the keyring, whose CSRF token and
     * user belong to a session the worker does not have.
     *
     * The message says what it became. Sent, it opens like any encrypted mail
     * of the person's own; refused, it is a draft again, and the row says so.
     */
    #[Route('/settled-row/{id}', name: 'settled_row', methods: ['GET'])]
    public function settledRow(Message $message): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $message);

        return $this->render('compose/_settled_row.html.twig', [
            'message' => $message,
        ]);
    }

    /**
     * Discard: the trash button in the compose window really deletes the
     * draft instead of just closing the window on top of it.
     */
    /**
     * The sealed draft, for the composer to open in the browser that holds the
     * key. Never cached by anything between: it is the draft.
     */
    #[Route('/sealed/{id}', name: 'sealed_draft', methods: ['GET'])]
    public function sealedDraft(Message $message): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $message);

        $draft = $this->sealedDrafts->draftOf($message);

        if (null === $draft) {
            throw $this->createNotFoundException('This draft is not sealed.');
        }

        return new Response($draft, Response::HTTP_OK, [
            'Content-Type'           => 'application/pgp-encrypted',
            'Cache-Control'          => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Take what the browser sealed, and say why not when it cannot be taken.
     *
     * A send from a sealed draft needs the message the browser built: the
     * server holds nothing it could send instead. That is refused here, while
     * the window is still open to say so, rather than by the send job later.
     *
     * Flushed here: DraftPersister::save() has already written the row, and
     * this changes it again.
     */
    private function acceptSealed(Request $request, Message $message, bool $sending): ?string
    {
        try {
            $this->sealedDrafts->accept($request, $message, $sending);
        } catch (SealRefused $refused) {
            $this->em->flush();

            return $this->translator->trans($refused->getMessage());
        }

        $this->em->flush();

        if (true === $sending && true === $message->sealedDraft && null === $message->outgoingSeal) {
            return $this->translator->trans('compose.seal.unbuilt');
        }

        return null;
    }

    #[Route('/discard/{id}', name: 'discard', methods: ['POST'])]
    public function discard(Request $request, ComposeContext $ctx, Message $message): Response
    {
        $this->denyAccessUnlessGranted(MailboxVoter::DRAFT, $message);
        $this->assertCsrf($request, 'ajax');

        if (false === $message->isDraft() || null !== $message->sentAt) {
            throw $this->createAccessDeniedException('Only unsent drafts can be discarded.');
        }

        $messageId = $message->id;
        $thread    = $message->thread;

        // Before the row goes, because propagation reads the address off it.
        //
        // A draft synced down from the server used to be deleted here and left
        // sitting in the provider's Drafts folder — and once the row was gone
        // nothing could ever collect it, since incremental sync never re-offers
        // a UID below the high-water mark. The discard button says the draft is
        // discarded; it has to be discarded everywhere.
        //
        // LabelChangePropagator::delete() already knew how to say that to each
        // provider in its own terms — expunge on IMAP, the TRASH label on
        // Gmail, a move to Trash on Graph — and had no caller at all. A draft
        // that only ever existed locally has no address on any of them and
        // dispatches nothing.
        $this->labelChanges->delete([$message]);

        // Files, raw bytes, the JMAP destroy, the row, and the thread's
        // counters and labels — all of it, in the order the pieces depend on
        // each other. This used to be written out here and again, differently,
        // in the sync layer; MessageEraser is the one path now.
        $this->eraser->erase($message);

        // Before the flush, not after: a draft that was its conversation's only
        // message takes the thread with it (#299), the flush takes the thread's
        // id away, and the stream that drops its row is addressed by that id.
        $threadId = $this->window->rowToDrop(
            $thread,
            $messageId,
            $thread?->messages->count() ?? 0,
            'drafts' === $request->query->get('scope'),
        );

        $this->em->flush();

        return $this->renderTurboStream('compose/_discard.stream.html.twig', [
            'messageId' => $messageId,
            'ctx'       => $ctx,
            'threadId'  => $threadId,
        ]);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /** The conversation to archive once this send has gone (#1012), or null for none. */
    private function conversationToArchive(Request $request, Message $message, ComposeContext $ctx): ?MessageThread
    {
        // Which of the two the button pressed asked for: the pill and its
        // chevron entry each submit their own value. A send with no submitter
        // behind it — the keyboard shortcut — does what the pill would have.
        $asked = $request->request->has(self::ARCHIVE_AFTER_SEND)
            ? '1' === $request->request->getString(self::ARCHIVE_AFTER_SEND)
            : $this->currentUser()->sendAndArchiveByDefault;

        if (false === $asked) {
            return null;
        }

        return $this->sendAndArchive->conversationFor($message, $ctx, $this->currentUser());
    }

    /**
     * Re-attach a freshly created draft to the conversation it answers.
     *
     * The lookup is the controller's half of it: `replyTo` is a number that
     * came back from the browser, so the message it names is only the original
     * if the user owns it.
     *
     */
    private function applyReplyContext(Message $message, ComposeContext $ctx): void
    {
        if (null !== $message->thread || null === $ctx->replyTo) {
            return;
        }

        $original = $this->messageRepository->find($ctx->replyTo);

        if (null === $original || false === $this->isGranted(MailboxVoter::READ, $original)) {
            return;
        }

        $this->replyDrafts->linkToOriginal($message, $original);
    }

    /**
     */
    private function renderWindow(FormInterface $form, Message $message, ComposeContext $ctx, array $extra = []): Response
    {
        $request = $this->requestStack->getCurrentRequest();

        // A window is a FRAGMENT — it has no <html>, no stylesheet and no
        // JavaScript, because it is meant to land inside the dock frame that
        // already has all three. Reached as a page it rendered as raw HTML:
        // system font, native buttons, and every state of the send pill
        // visible at once as a single run of text.
        //
        // That is not an exotic path. It is a bookmark, a middle-click into a
        // new tab, the back button after a session expired, and any Turbo
        // fallback without JavaScript.
        //
        // So a request with no frame behind it is sent to the mailbox, which is
        // asked to open this same URL into its dock. The frame's own fetch then
        // arrives with the header and gets the fragment, so there is one code
        // path for the window itself and nothing here has to know how to render
        // a whole page.
        // GET only. A POST reaches this method too — the autosave and the send
        // re-render the window to show validation errors, with a 422 — and
        // those are not navigations: nobody bookmarks them, and answering one
        // with a redirect turns "your recipient is invalid" into a page load
        // that loses what was typed.
        if (null !== $request && true === $request->isMethod('GET') && false === $request->headers->has('Turbo-Frame')) {
            // Without `frame`, so the window opens in the DOCK.
            //
            // The frame id travels in the URL — a reply's link carries
            // `?frame=compose_inline&thread=…` — and that frame only exists on
            // the thread page it was rendered from. Carried through to the
            // mailbox it names a frame that is not there, Turbo has nowhere to
            // put the response, and the composer silently never appears.
            //
            // The dock is the right home for a bookmarked composer anyway: it
            // is the one surface every page has, and it is what any other mail
            // client opens a compose URL into. The thread and reply-to
            // parameters are kept, so the draft is still the reply it was.
            $query = $request->query->all();
            unset($query['frame']);

            $target = $request->getPathInfo();

            if ([] !== $query) {
                $target .= '?' . http_build_query($query);
            }

            return $this->redirectToRoute('app_mail_inbox', ['compose' => $target]);
        }

        return $this->render('compose/_window.html.twig', $extra + [
            'form'    => $form,
            'message' => $message,
            'ctx'     => $ctx,
            'pickerIntegrations' => $this->window->pickerIntegrationsFor($this->currentUser()),
        ]);
    }

    /**
     * The signed-in user, narrowed. Same shape as CalendarController's — the
     * services this controller delegates to take a User, not a UserInterface,
     * because they are about one person's mail rather than about a session.
     */
    private function currentUser(): User
    {
        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * Only an unsent draft opens in the editor.
     *
     * Ownership alone let any of the user's messages through, and an inbound
     * mail opened here had its raw bodyHtml printed into the app's document —
     * outside the sandboxed reading frame, with `|raw` — so a link to
     * /compose/edit/{id} ran a stranger's script. It also let the draft
     * autosave rewrite a received or sent mail in place. 404 rather than 403:
     * for this route, a message that is not a draft does not exist.
     */
    private function assertEditableDraft(Message $message): void
    {
        if (false === $message->isDraft() || null !== $message->sentAt) {
            throw $this->createNotFoundException();
        }
    }
}

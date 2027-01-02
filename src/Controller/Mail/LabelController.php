<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Controller\RendersTurboStreams;
use App\Domain\Enum\Job\JobKind;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Job\BackgroundJob;
use App\Entity\Label\Label;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Form\LabelDeleteType;
use App\Form\LabelType;
use App\Infrastructure\Messaging\Message\DeleteLabelMessage;
use App\Repository\Job\BackgroundJob\BackgroundJobRepository;
use App\Repository\Label\Label\LabelRepository;
use App\Repository\Mail\Account\AccountRepository;
use App\Security\Policy\RequiresFeature;
use App\Security\Voter\LabelVoter;
use App\Security\Voter\MailboxVoter;
use App\Security\Voter\OwnershipVoter;
use App\Service\Label\LabelDeletion;
use App\Service\Label\LabelNotifier;
use App\Service\Label\LabelPlaces;
use App\Service\Label\LabelResolver;
use App\Service\Label\LabelSplitter;
use App\Service\Label\LabelStructurePropagator;
use App\Service\Mail\MailChangeRecorder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * CRUD for user labels. Rendered inside the existing modal flow (same
 * pattern as account management).
 *
 * Remote propagation is intentionally lazy and best-effort:
 *   - Gmail: the label is created remotely on FIRST USE by
 *     ApplyGmailLabelsHandler::ensureRemoteLabel() — no API call here.
 *   - IMAP: no folder is created on label creation; per the location-label
 *     model a folder is only relevant when a message's location label is
 *     replaced, and destination resolution simply skips labels without a
 *     backing folder. Incoming folder sync links folders to labels when
 *     they appear.
 */
#[Route('/labels', name: 'app_label_')]
#[IsGranted('IS_AUTHENTICATED')]
final class LabelController extends AbstractController
{
    use ChecksCsrf;
    use RendersTurboStreams;

    public function __construct(
        private readonly LabelRepository        $labelRepository,
        private readonly EntityManagerInterface $em,
        private readonly LabelStructurePropagator $structurePropagator,
        private readonly MailChangeRecorder     $changes,
        private readonly TranslatorInterface    $translator,
        private readonly LabelNotifier          $labelNotifier,
        private readonly LabelDeletion          $deletion,
        private readonly BackgroundJobRepository $jobs,
        private readonly MessageBusInterface    $bus,
        private readonly LabelPlaces            $places,
        private readonly AccountRepository      $accounts,
        private readonly LabelResolver          $resolver,
        private readonly LabelSplitter          $splitter,
    ) {}

    /**
     * `?account=` makes the label on that account only (#690): "New label"
     * under an account, while labels are listed by account. It is bound there
     * at once, so it is listed under the account and the server is told about
     * it now, rather than the first time it is put on mail.
     */
    #[RequiresFeature(PolicyKey::Labels)]
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $account = $this->requestedAccount($request);
        $label   = new Label();

        // Under a shared mailbox that owns its labels, the label is the
        // mailbox's (#1014); anywhere else, the person's.
        $label->owner = true === $account?->ownsLabels ? $account : $this->currentUser();

        $form    = $this->createForm(LabelType::class, $label, [
            'action' => $this->generateUrl('app_label_new', null === $account ? [] : ['account' => $account->id]),
            'user'   => $label->owner,
        ]);

        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {

            // Refused, and the error is on the field: fall through to the
            // re-render below, which answers 422.
            if (false === $this->refuseTakenName($form, $label)) {
                $this->em->persist($label);
                $this->em->flush();

                // Same seam Mailbox/set uses, so a label made in the browser
                // and one made from a JMAP client behave identically.
                //
                // Without an account, no JMAP state to record and nothing to
                // propagate yet: a new label has no bindings, so it exists on
                // no account until it is first applied to mail.
                // LabelResolver::binding() records the Mailbox creation at
                // that point. With one, that point is now.
                if (null !== $account) {
                    $this->resolver->usedAsTagOn($label, $account);
                }

                $this->structurePropagator->created($label);
                $this->em->flush();
                $this->tellMailbox($label->account);

                return $this->labelListsStream('label.created', null !== $account);
            }
        }

        return $this->renderForm($form, $label, $account);
    }

    /**
     * `?account=` is the dialog opened from under one account, while labels
     * are listed by account (#690). For a label on other accounts too, a new
     * name or place there is for that account alone (LabelSplitter); a colour
     * on its own is still the label's.
     */
    #[RequiresFeature(PolicyKey::Labels)]
    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Label $label, Request $request): Response
    {
        $this->assertUsableLabel($label);

        $account = $this->requestedAccount($request);

        // Only an account the label is on; any other is the merged dialog.
        if (null !== $account && null === $label->bindingFor($account)) {
            $account = null;
        }

        // Captured before the form binds, and it is the only chance: an Exchange
        // master category has no id but its display name, so a rename that has
        // lost the old one has nothing to address at the provider. See
        // LabelStructurePropagator::renamed().
        $previousFullName = $label->fullName;
        $previousName     = $label->name;
        $previousParent   = $label->parent;

        $form = $this->createForm(LabelType::class, $label, [
            // Opened from a row's dialog (#1347): the form keeps saying so,
            // so a rejected save still offers the way back to the row.
            'action'        => $this->generateUrl('app_label_edit', (null === $account ? ['id' => $label->id] : ['id' => $label->id, 'account' => $account->id]) + ($request->query->getBoolean('row') ? ['row' => 1] : [])),
            'user'          => $label->owner,
            'edited_label'  => $label,
        ]);

        $form->handleRequest($request);

        $moved = $label->name !== $previousName || $label->parent !== $previousParent;

        if (true === $form->isSubmitted() && true === $form->isValid() && true === $moved) {
            $response = null !== $account
                ? $this->renameOnAccount($form, $label, [$account])
                : $this->joinEverywhere($form, $label);

            if (null !== $response) {
                return $response;
            }
        }

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            if (true === $this->refuseTakenName($form, $label, $label)) {
                // The form has already written the refused name onto the
                // managed entity. Nothing here flushes it, but "nothing
                // flushes" is a property of this request today and not of the
                // object: put the stored values back before anything can.
                $response = $this->renderForm($form, $label, $account);
                $this->em->refresh($label);

                return $response;
            }

            $this->em->flush();

            $this->structurePropagator->renamed($label, $previousFullName);
            $this->changes->labelChanged($label);
            $this->em->flush();
            $this->tellMailbox($label->account);

            return $this->labelListsStream('label.updated');
        }

        return $this->renderForm($form, $label, $account);
    }

    /**
     * The edit dialog's rename, for some accounts of a label rather than the
     * label (#690): from under one account, or for every account it is on
     * when joining another label from the merged list. Null when it is not
     * that — an ordinary rename, which the caller goes on to make.
     *
     * It is that when the name is another label's, which this account's part
     * joins (renaming "Flights2" back to "Flights"), or when the label is on
     * other accounts too, which keep it as it is. The form has written the new
     * name, place and colour onto the label, which must keep its own: they are
     * read off it and put back before anything flushes, and LabelSplitter gets
     * them as values.
     *
     * Refused, on the name field, where the label already there is on one of
     * these accounts (a label is on an account once), and where a new label
     * would differ from one that exists only in capitals — "sports" beside
     * "Sports" are two that findNameConflict() treats as one.
     *
     * @param list<Account> $accounts
     */
    private function renameOnAccount(FormInterface $form, Label $label, array $accounts): ?Response
    {
        $name   = (string) $label->name;
        $parent = $label->parent;
        $color  = $label->color;
        $into   = $this->splitter->joins($label, $parent, $name);
        $splits = 1 === count($accounts) && true === $this->splitter->splits($label, $accounts[0]);

        if (null === $into && false === $splits) {
            return null;
        }

        $this->em->refresh($label);

        $refused = null === $into && null !== $this->labelRepository->findNameConflict($label->owner ?? $this->currentUser(), $parent, $name);

        foreach ($accounts as $account) {
            $refused = $refused || false === $this->splitter->canMove($label, $account, $parent, $name);
        }

        if (true === $refused) {
            $form->get('name')->addError(new FormError($this->translator->trans('label.error.duplicate')));

            return $this->renderForm($form, $label, 1 === count($accounts) ? $accounts[0] : null);
        }

        foreach ($accounts as $account) {
            $this->splitter->renameOnAccount($label, $account, $name, $parent, $color);
        }

        $this->tellMailbox($label->account);

        return $this->labelListsStream('label.updated', true);
    }

    /**
     * From the merged list, a rename onto another label's name joins the two
     * when they share no account — so a split can be undone from Settings as
     * well as from under the account. Null when there is nothing to join, or
     * the label is on no account, and the rename goes on as an ordinary one,
     * whose name check then refuses a taken name as before.
     */
    private function joinEverywhere(FormInterface $form, Label $label): ?Response
    {
        $accounts = [];

        foreach ($label->bindings as $binding) {
            $accounts[] = $binding->account;
        }

        if ([] === $accounts || null === $this->splitter->joins($label, $label->parent, (string) $label->name)) {
            return null;
        }

        return $this->renameOnAccount($form, $label, $accounts);
    }

    /**
     * The `?account=` a label dialog is opened for, checked like the label
     * view's (MailController::requestedAccount()): it comes off the query
     * string, so an account that is not the user's is refused, not ignored.
     */
    private function requestedAccount(Request $request): ?Account
    {
        $id = $request->query->get('account');

        if (null === $id || '' === $id) {
            return null;
        }

        $account = $this->accounts->find($id);

        if (null === $account) {
            throw $this->createAccessDeniedException();
        }

        // Their own; or a shared mailbox that owns its labels, where they may
        // organize (#1014).
        if (false === $this->isGranted(OwnershipVoter::OWN, $account)
            && (false === $account->ownsLabels || false === $this->isGranted(MailboxVoter::ORGANIZE, $account))) {
            throw $this->createAccessDeniedException();
        }

        return $account;
    }

    /**
     * The delete dialog: what deleting this label will do, and — when it is a
     * folder on a mail server with mail in it — where that mail goes.
     *
     * A dialog rather than the browser's confirm(), which is what both delete
     * buttons used: a confirm can ask "are you sure" and cannot ask "where to".
     * Shown for every label, so the two buttons behave the same whether or not
     * there is a question to ask.
     */
    #[RequiresFeature(PolicyKey::Labels)]
    #[Route('/{id}/delete', name: 'delete_confirm', methods: ['GET'])]
    public function deleteConfirm(Label $label): Response
    {
        $this->assertUsableLabel($label);

        return $this->renderDeleteDialog($label, $this->deleteForm($label));
    }

    /**
     * Delete a label — straight away when it is only a tag, through a job when
     * it is a folder on a mail server.
     *
     * The split is issue #40. A label that is a folder on IMAP or Exchange was
     * removed here and left standing there, and the next sync put it back. The
     * folder has to go too, and a folder cannot go with mail in it without the
     * mail going with it — so its mail is moved to the place the person picked
     * first, and only then is the folder deleted, then the label. That is
     * minutes of work on a big folder and has to wait for the server, so it
     * is DeleteLabelHandler's, and this answers with the jobs indicator.
     *
     * A tag — a Gmail label, an Exchange category, a label that exists only
     * here — holds no mail, and goes as it always did.
     */
    #[RequiresFeature(PolicyKey::Labels)]
    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, Label $label): Response
    {
        $this->assertUsableLabel($label);

        // This is the destructive action of the three and was the only one
        // without a CSRF check.
        $this->assertCsrf($request, 'label-delete' . $label->id);

        if (true === $this->deletion->isOnAServer($label)) {
            return $this->startFolderDelete($request, $label);
        }

        // Dispatch before removal: the propagator reads the remote id and
        // name off the bindings, and there is nothing to read afterwards.
        //
        // For every label in the subtree, not only this one. The cascade below
        // removes the nested labels here, and a provider does not: Gmail
        // deleting "Work" leaves "Work/Invoices" standing, and the next sync
        // brings it back.
        foreach ($this->deletion->subtree($label) as $member) {
            $this->structurePropagator->deleted($member);
            $this->changes->labelDeleted($member);
        }

        // parent FK cascades — children go with it, and so do the bindings.
        // message_label / thread_label rows cascade too; the messages stay.
        //
        // Deleting here removes the label from EVERY account, which is what
        // the unified sidebar shows. JMAP's Mailbox/set destroy is the
        // per-account operation and only drops one binding.
        $mailbox = $label->account;

        $this->em->remove($label);
        $this->em->flush();
        $this->tellMailbox($mailbox);

        return $this->labelListsStream('label.deleted');
    }

    /**
     * The label lists, as the turbo-stream every label change answers with.
     *
     * For a tab told by LabelNotifier::publishLabelsStale() that its lists are
     * out of date — a label removed by a background job, where nobody was
     * signed in to render them for. Read-only, and this user's own labels.
     *
     * Answered to the asking tab only, not published (#745). Every tab of the
     * user heard the same nudge and asks for itself, so publishing here turned
     * one nudge into one redraw per tab in EVERY tab — N tabs, N² redraws of
     * the label trees, for a change that had already been made.
     */
    #[Route('/lists', name: 'lists', methods: ['GET'])]
    public function lists(): Response
    {
        return $this->labelListsStream(publish: false);
    }

    /**
     * Show/hide a label in the sidebar. Unlike the CRUD actions this also
     * allows SYSTEM labels — that's how the hidden Archive label becomes
     * user-enableable.
     */
    #[Route('/{id}/toggle-visibility', name: 'toggle_visibility', methods: ['POST'])]
    public function toggleVisibility(Request $request, Label $label): Response
    {
        $this->denyAccessUnlessGranted(LabelVoter::USE, $label);

        $this->assertCsrf($request, 'label-visibility' . $label->id);

        $label->isVisible = false === $label->isVisible;
        $this->em->flush();

        if (true === $label->isVisible) {
            $toastMessage = 'label.visibility.shown';
        } else {
            $toastMessage = 'label.visibility.hidden';
        }

        $this->changes->labelChanged($label);
        $this->em->flush();
        $this->tellMailbox($label->account);

        // A system row lives in the hand-written block above the label list,
        // which none of the three regions covers — so the eye flipped in the
        // settings list and the sidebar beside it went on showing the row
        // until the next full page load. The sidebar is re-rendered whole, and
        // only for this tab: the toggle exists on the settings page alone, so
        // this tab has no disclosure open for the re-render to shut, and
        // another tab sitting in Archive would have its "More" snapped closed.
        return $this->labelListsStream($toastMessage, $label->isSystem);
    }
    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Every label mutation refreshes the same three regions — the desktop
     * sidebar, the mobile drawer and the settings list — so they all return
     * this. Streams whose target is absent are no-ops, which is what lets one
     * response serve the sidebar modal and the settings page alike.
     *
     * ── And every OTHER tab of this user gets them too ───────────────────────
     * The lists are published on the user's Mercure topic on the way out. Until
     * this, the refresh reached exactly the tab that had pressed the button: a
     * second tab, or the same account open on a laptop, kept showing the old
     * name until something else made it re-render — which, since v0.2.34
     * answers a folder click with the list frame alone, means until its next
     * mailbox sync. See {@see LabelNotifier} for why the markup travels rather
     * than a "go and look" nudge.
     *
     * ── Rendered twice, deliberately ────────────────────────────────────────
     * The two copies differ by exactly one thing and it matters: the TOAST.
     * "Label created." belongs to the person who created it. Published, it
     * would pop unprompted in every other tab of theirs, and in this one it
     * would arrive a second time beside the one the response already carried.
     * So the shared copy is rendered without it.
     *
     * The second render costs no database round trips, MEASURED: a rename on a
     * user with ten labels in a two-level tree is 20 statements with one render
     * and 20 with two. The tree is read once here and handed to both, and
     * everything the sidebar macros ask SidebarCounts for is memoised per
     * request — so what is paid twice is Twig over an already-loaded tree,
     * which is the cheap half.
     *
     * Applying the published copy in the tab that caused it is harmless, and
     * that is why no echo-suppression exists: the three streams are `replace`
     * actions carrying identical markup, so the second pass swaps like for
     * like. Section and tree disclosure states survive it because they are
     * rendered from the stored preference rather than from the live DOM, which
     * is the same reason a navigation has always been able to rebuild them.
     */
    private function labelListsStream(?string $toastMessage = null, bool $refreshSidebar = false, bool $publish = true): Response
    {
        $user   = $this->currentUser();

        // Listed by account (#690), the labels are in the account trees, which
        // none of the three regions is: the sidebar is re-rendered whole, as
        // for a system label below.
        $refreshSidebar = $refreshSidebar || true === $user->labelsByAccount;
        $labels = $this->labelRepository->findForUserTreeOrdered($user);

        $lists = $this->renderView('label/_lists.stream.html.twig', [
            'toastMessage' => null,
            'labels'       => $labels,
        ]);

        if (true === $publish) {
            $this->labelNotifier->publishLabelsChanged($user, $lists);
        }

        if (null === $toastMessage && false === $refreshSidebar) {
            $body = $lists;
        } else {
            $body = $this->renderView('label/_lists.stream.html.twig', [
                'toastMessage'   => $toastMessage,
                'labels'         => $labels,
                'refreshSidebar' => $refreshSidebar,
            ]);
        }

        return new Response($body, headers: ['Content-Type' => 'text/vnd.turbo-stream.html']);
    }

    /**
     * Narrowed to User — IS_AUTHENTICATED is not a type, and the topic a label
     * change is published on is built from this user's id. A helper rather
     * than #[CurrentUser] because the private stream builder needs it too.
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
     * A submitted-but-invalid form must come back as 422, not 200:
     * modal_controller closes the dialog on any successful turbo:submit-end,
     * so a 200 here would swallow the errors and look like a silent save.
     */
    /**
     * Put an error on the form when the name is one the user already has, and
     * say whether it did.
     *
     * The rule is LabelRepository::findNameConflict() — the same call
     * Mailbox/set makes, so a name the apps are refused is refused here and
     * the other way round. This only decides where the sentence goes. It used
     * to be an exact-match lookup written out in new() alone: a rename was
     * never checked at all, and "work" beside "Work" passed both.
     *
     * $itself is the label being edited, which is not in its own way.
     *
     * Translated here, not in the theme: form_errors renders error.message
     * verbatim, and validator-produced errors arrive already translated —
     * re-translating them in the shared theme would be the riskier fix.
     */
    private function refuseTakenName(FormInterface $form, Label $label, ?Label $itself = null): bool
    {
        $taken = $this->labelRepository->findNameConflict(
            $label->owner ?? $this->currentUser(),
            $label->parent,
            (string) $label->name,
            $itself,
        );

        if (null === $taken) {
            return false;
        }

        // A system label's form has no name field; the error then belongs to
        // the form as a whole.
        $field = true === $form->has('name') ? $form->get('name') : $form;

        $field->addError(new FormError($this->translator->trans('label.error.duplicate')));

        return true;
    }

    /**
     * Hand a folder-backed label to DeleteLabelHandler, once there is a place
     * for its mail to go.
     */
    private function startFolderDelete(Request $request, Label $label): Response
    {
        $user = $this->currentUser();
        $form = $this->deleteForm($label);

        // Pressed twice, or from two tabs. The first job is already moving the
        // mail; a second would move whatever the first had not reached yet
        // somewhere else, if the two dialogs were answered differently.
        foreach ($this->jobs->findVisibleForUser($user) as $job) {
            if (JobKind::DeleteLabel === $job->kind && true === $job->isActive() && $label->id === ($job->view['labelId'] ?? null)) {
                return $this->renderTurboStream('_partials/_toast.stream.html.twig', [
                    'message' => $this->translator->trans('label.delete.already_running', ['%name%' => $label->fullName]),
                    'type'    => 'info',
                ]);
            }
        }

        // Mail still arriving from the server: the count the dialog showed is
        // short, and the folder would not empty. See LabelDeletion::stillImporting().
        if (0 < count($form->getErrors())) {
            return $this->renderDeleteDialog($label, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $destination = null;

        if (true === $form->has('destination')) {
            $form->handleRequest($request);

            $value       = $form->get('destination')->getData();
            $destination = $this->deletion->destination($label, $user, is_string($value) ? $value : '');

            // Blank, or a value the dialog did not offer. Either way the mail
            // has nowhere to go, and the folder is not deleted around it.
            if (null === $destination) {
                $form->get('destination')->addError(new FormError(
                    $this->translator->trans('label.delete.destination_required'),
                ));

                return $this->renderDeleteDialog($label, $form, Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        $job = new BackgroundJob($user, JobKind::DeleteLabel);

        // The scope and value every job carries, so anything reading a job as
        // a view over mail reads this one as the label it is emptying.
        $job->view = [
            'scope'         => 'label',
            'value'         => (string) $label->id,
            'unreadOnly'    => false,
            'labelId'       => $label->id,
            'destinationId' => $destination?->id,
        ];

        $this->em->persist($job);
        $this->em->flush();

        $this->bus->dispatch(new DeleteLabelMessage((int) $job->id));

        return $this->renderTurboStream('mail/_job_started.stream.html.twig', [
            'job' => $job,
        ]);
    }

    /**
     * The delete dialog's form — with the destination question when there is
     * mail in the label's folders, and with nothing to fill in otherwise.
     */
    private function deleteForm(Label $label): FormInterface
    {
        $destinations = [];

        $candidates = 0 === $this->deletion->mailInFolders($label)
            ? []
            : $this->deletion->destinations($label, $this->currentUser());

        foreach ($candidates as $value => $destination) {
            $destinations[$value] = null === $destination->role
                ? $destination->fullName
                : $this->translator->trans('sidebar.nav.' . $destination->role->value);
        }

        $form = $this->createForm(LabelDeleteType::class, null, [
            'action'       => $this->generateUrl('app_label_delete', ['id' => $label->id]),
            'destinations' => $destinations,
        ]);

        // Said on the dialog itself, before anybody presses anything, and
        // refused by the route if they press Delete anyway.
        $importing = $this->deletion->stillImporting($label);

        if (null !== $importing) {
            $form->addError(new FormError(
                $this->translator->trans('label.delete.still_importing', ['%name%' => $importing]),
            ));
        }

        return $form;
    }

    private function renderDeleteDialog(Label $label, FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        return $this->render('label/_delete.html.twig', [
            'label'     => $label,
            'form'      => $form,
            'onServer'  => $this->deletion->isOnAServer($label),
            'mailCount' => $this->deletion->mailInFolders($label),
            'nested'    => count($this->deletion->subtree($label)) - 1,
        ], new Response(status: $status));
    }

    private function renderForm(FormInterface $form, Label $label, ?Account $account = null): Response
    {
        if (true === $form->isSubmitted() && false === $form->isValid()) {
            $status = Response::HTTP_UNPROCESSABLE_ENTITY;
        } else {
            $status = Response::HTTP_OK;
        }

        return $this->render('label/_form.html.twig', [
            'form'   => $form,
            'label'  => $label,
            'places' => null === $label->id ? [] : $this->places->of($label, $this->currentUser()),
            'note'   => $this->accountNote($label, $account),
        ], new Response(status: $status));
    }

    /**
     * What the dialog says when it renames for one account (#690): that the
     * other accounts keep the label as it is. Null otherwise.
     */
    private function accountNote(Label $label, ?Account $account): ?string
    {
        if (null === $account) {
            return null;
        }

        $others = [];

        foreach ($label->bindings as $binding) {
            if ($binding->account !== $account) {
                $others[] = $binding->account->label;
            }
        }

        if (null === $label->id) {
            return $this->translator->trans('label.form.account_note.new', ['%account%' => $account->label]);
        }

        // On this account alone: a rename here is a rename, nothing to say.
        if ([] === $others) {
            return null;
        }

        return $this->translator->trans('label.form.account_note.rename', [
            '%account%' => $account->label,
            '%others%'  => implode(', ', $others),
            '%name%'    => $label->fullName,
        ]);
    }

    /**
     * Owning it is not enough — it also has to be a label the user made.
     *
     * The ownership half is the voter's; what stays here is the second
     * refusal, which is not about whose label it is but about what kind: a
     * system label (Inbox, Sent, Trash…) belongs to the user like any other,
     * and still must not be renamed or deleted through the custom-label routes.
     * The eye toggle is the deliberate exception and has its own route.
     */
    private function assertUsableLabel(Label $label): void
    {
        // Their own, or a shared mailbox's where they may organize (#1014).
        $this->denyAccessUnlessGranted(LabelVoter::USE, $label);

        if (true === $label->isSystem) {
            throw $this->createAccessDeniedException();
        }
    }

    /**
     * A shared mailbox's label changed (#1014): its other members' tabs, and
     * the owner's, fetch their label lists again. This person's own tabs have
     * them already, from labelListsStream().
     */
    private function tellMailbox(?Account $mailbox): void
    {
        if (null !== $mailbox) {
            $this->labelNotifier->publishMailboxLabelsStale($mailbox, $this->currentUser(), $this->generateUrl('app_label_lists'));
        }
    }
}

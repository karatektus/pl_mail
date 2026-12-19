<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\DTO\ConnectionTestResult;
use App\Domain\Enum\Account\AccountService;
use App\Domain\Enum\Account\IncomingProtocol;
use App\Domain\Exception\MailboxRefused;
use App\Domain\Helper\MailServerHost;
use App\Domain\Helper\StoredSecretTarget;
use App\Entity\Job\BackgroundJob;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Form\AccountType;
use App\Infrastructure\Messaging\Message\PurgeLocalMailMessage;
use App\Repository\Mail\Account\AccountRepository;
use App\Domain\Helper\AvatarStorage;
use App\Domain\Helper\SenderPictureReference;
use App\Security\Voter\OwnershipVoter;
use App\Service\Gmail\GmailCollection;
use App\Service\Graph\GraphSubscriptionManager;
use App\Service\Mail\AccountCreator;
use App\Service\Mail\AccountRemoval;
use App\Service\Mail\AccountRemovalState;
use App\Service\Mail\AccountServiceSwitch;
use App\Service\Mail\AliasSeeder;
use App\Service\Mail\ConnectionTester;
use App\Service\Mail\GmailApiClient;
use App\Service\Mail\IncomingProtocolSwitch;
use App\Service\Mail\ManagedMailboxes;
use App\Service\Mail\UnifiedInboxes;
use App\Twig\SenderAvatarExtension;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Throwable;

#[Route('/account', name: 'app_account_')]
#[IsGranted('ROLE_USER')]
final class AccountController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccountRepository      $accountRepository,
        private readonly LoggerInterface        $logger,
        private readonly GraphSubscriptionManager $graphSubscriptionManager,
        private readonly AliasSeeder $aliasSeeder,
        private readonly AccountCreator $accountCreator,
        private readonly AccountRemoval $accountRemoval,
        private readonly AccountRemovalState $removalState,
        private readonly UnifiedInboxes $unifiedInboxes,
        private readonly TranslatorInterface $translator,
        private readonly GmailCollection $gmailCollection,
        private readonly ManagedMailboxes $managed,
    ) {
    }

    #[Route('/new', name: 'new')]
    public function new(Request $request): Response
    {
        $account = $this->accountCreator->blank();

        $form = $this->createForm(AccountType::class, $account, ['action' => $this->generateUrl('app_account_new')]);
        $form->handleRequest($request);

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            try {
                $this->accountCreator->create($account, $this->getUser());
            } catch (MailboxRefused $refused) {
                $form->addError(new FormError($this->translator->trans($refused->messageKey, $refused->parameters)));
            }
        }

        if (true === $form->isSubmitted() && true === $form->isValid()) {

            // The groups ticked on the form (#783), when it showed them.
            $user = $this->getUser();

            if ($request->request->has('account_groups_shown') && $user instanceof User) {
                $this->unifiedInboxes->placeNew($user, $account, $request->request->all('account_groups'));
            }

            return $this->streamAccountList($request, 'account.added');
        }

        $user = $this->getUser();

        return $this->render('account/_form_modal.html.twig', [
            'title'      => 'New Account',
            'form'       => $form,
            'groups'     => $user instanceof User ? $this->unifiedInboxes->all($user) : [],
            'firstGroup' => $user instanceof User ? $this->unifiedInboxes->first($user) : null,
        ]);
    }

    #[Route('/{id}/edit', name: 'edit')]
    public function edit(Request $request, Account $account, IncomingProtocolSwitch $protocolSwitch, AccountServiceSwitch $serviceSwitch): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->refuseWhileRemoving($account);

        // OAuth accounts have no editable password/host — they are managed
        // through connect/disconnect, not this form.
        if ('password' !== $account->authType) {
            throw $this->createAccessDeniedException();
        }

        $this->refuseServerEditOfManaged($account);

        $existingPassword = $account->password;
        $existingProtocol = $account->incomingProtocol;
        $existingTarget   = StoredSecretTarget::of($account);

        $form = $this->createForm(AccountType::class, $account, [
            'action'           => $this->generateUrl('app_account_edit', ['id' => $account->id]),
            'require_password' => false,
            'address_locked'   => true,
        ]);
        $form->handleRequest($request);

        // A blank password keeps the stored one, but only for the servers it
        // was typed for (StoredSecretTarget): saving a new host with a blank
        // field would otherwise hand the stored password to that host on the
        // next sync. Checked before isValid() so the error lands on the field.
        if (true === $form->isSubmitted() && $existingTarget !== StoredSecretTarget::of($account)) {
            $this->refuseKeptSecret($form, 'password');

            if (true === $form->get('separateSmtpPassword')->getData()) {
                $this->refuseKeptSecret($form, 'smtpPassword');
            }
        }

        if (true === $form->isSubmitted() && true === $form->isValid()) {
            $submittedPassword = $form->get('password')->getData();

            // Blank password field means "keep the stored one".
            if (null === $submittedPassword || '' === $submittedPassword) {
                $account->password = $existingPassword;
            }

            // IMAP to POP3 or back keeps the mail and drops the server
            // addresses, so the next sync recognises what is already here.
            $protocolSwitch->switched($account, $existingProtocol);

            $this->entityManager->flush();

            // Receiving and sending as the form's switches say (#628) —
            // through the switch service, so the primary and push follow as
            // they do from Settings. A half that does not change is left
            // alone by set(). The form has already refused a half switched
            // on without its server.
            $serviceSwitch->set($account, AccountService::Mail, true === $form->get('receiving')->getData());
            $serviceSwitch->set($account, AccountService::Send, true === $form->get('sending')->getData());

            // Only there for somebody with a Gmail account it could be.
            if (true === $form->has('gmailCollectedBy')) {
                $this->gmailCollection->set($account, $form->get('gmailCollectedBy')->getData());
            }

            return $this->streamAccountList($request, 'account.updated');
        }

        return $this->render('account/_edit_modal.html.twig', [
            'form'    => $form,
            'account' => $account,
        ]);
    }

    /** The account's three service switches, in a modal (#575). */
    #[Route('/{id}/services', name: 'services', methods: ['GET'])]
    public function services(Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->refuseWhileRemoving($account);

        return $this->render('settings/accounts/_services_modal.html.twig', [
            'account' => $account,
        ]);
    }

    /**
     * Switch one of the account's services — receiving and sending mail,
     * calendar, contacts — on or off (#575, #628). It replaces the single
     * on/off toggle, which only ever governed mail whatever it looked like it
     * governed.
     *
     * The position asked for is posted rather than flipped from what is
     * stored, so two tabs pressing the same switch agree on where it ends up.
     * A service whose grant does not cover it is not switched on here: the
     * page offers the provider's consent screen in that case instead (see
     * AccountServiceSwitch::needsConsent()), and a post that arrives anyway is
     * refused rather than turning on something that can only fail. The same
     * goes for a service whose server the account was never given — receiving
     * on an account added to send through a relay: the page links to the
     * account form for that one.
     */
    #[Route('/{id}/service/{service}', name: 'service', requirements: ['service' => 'mail|send|calendar|contacts|tasks'], methods: ['POST'])]
    public function service(Request $request, Account $account, string $service, AccountServiceSwitch $switch): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->assertCsrf($request, 'account-service' . $account->id);

        $this->refuseWhileRemoving($account);

        $which   = AccountService::from($service);
        $enabled = true === $request->request->getBoolean('enabled');

        if (true === $enabled && false === $account->offers($which)) {
            throw new BadRequestHttpException('This account cannot be used for that service.');
        }

        if (true === $enabled && true === $switch->needsConsent($account, $which)) {
            throw new BadRequestHttpException('The account\'s grant does not cover this service; reconnect to allow it.');
        }

        if (true === $enabled && true === $account->lacksServerFor($which)) {
            throw new BadRequestHttpException('The account has no server for this service; add one in the account form first.');
        }

        $switch->set($account, $which, $enabled);

        return $this->streamServices(
            $request,
            $account,
            sprintf('account.service.%s.%s', $which->value, true === $enabled ? 'on' : 'off'),
        );
    }

    /**
     * Remove the mail plMail has synced for this account, from this database
     * only (#575). Queued: see PurgeLocalMailMessage.
     *
     * No check of the mail switch, and that is on purpose. The page offers this
     * only while mail is off, but nothing about the purge depends on it — it
     * sends nothing to the server in either position — so a stale page that
     * still shows the button cannot turn it into anything worse.
     */
    #[Route('/{id}/purge-mail', name: 'purge_mail', methods: ['POST'])]
    public function purgeMail(Request $request, Account $account, MessageBusInterface $bus): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->assertCsrf($request, 'account-purge-mail' . $account->id);

        $this->refuseWhileRemoving($account);

        $bus->dispatch(new PurgeLocalMailMessage((int) $account->id));

        return $this->streamServices($request, $account, 'account.mail_purge_queued');
    }

    /**
     * Remove an account — queued, never done here (#672).
     *
     * This used to remove the row in the request and let ON DELETE CASCADE take
     * the mail with it. On a mailbox of a few tens of thousands of messages
     * that outlasted PHP's thirty seconds, the request died, and the person was
     * told only that something had gone wrong. AccountRemoval switches the
     * account off and queues the rest; the row greys out with a progress line,
     * and the jobs indicator counts along.
     */
    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->assertCsrf($request, 'delete' . $account->id);

        $user = $this->getUser();

        if (false === $user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        // Set up by an administrator (#988): its owner hides it instead.
        if (false === $this->managed->mayRemove($account)) {
            throw $this->createAccessDeniedException('A managed mailbox is removed by an administrator.');
        }

        $this->accountRemoval->start($account, $user);

        return $this->streamAccountList($request, 'account.removal_started', jobsChanged: true);
    }

    /**
     * Hide a mailbox or show it again (#988). Hidden, it keeps syncing and
     * leaves everything its owner reads: the sidebar, the lists and their
     * counts, search, the senders in Compose, new-mail notifications. This
     * page keeps it, with this switch, so it can come back.
     *
     * The position asked for is posted rather than flipped, as service() does.
     */
    #[Route('/{id}/hidden', name: 'hidden', methods: ['POST'])]
    public function hidden(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->assertCsrf($request, 'account-hidden' . $account->id);

        $this->refuseWhileRemoving($account);

        $account->hidden = true === $request->request->getBoolean('hidden');
        $this->entityManager->flush();

        return $this->streamAccountList($request, true === $account->hidden ? 'account.hidden_on' : 'account.hidden_off');
    }

    /**
     * Both account lists as they stand now, for a page watching a removal
     * (settings--account-removal): the row that was greyed out goes when its
     * job finishes, or comes back when it fails. No toast and no modal: nothing
     * was pressed.
     */
    #[Route('/lists', name: 'lists', methods: ['GET'])]
    public function lists(Request $request): Response
    {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return $this->render('account/_lists.stream.html.twig', $this->accountLists());
    }

    /**
     * The display order of the account list, and nothing else.
     *
     * A collection route taking the whole arrangement as JSON, exactly like
     * MailRuleController::reorder. It replaces a per-account PATCH driven by
     * @stimulus-components/sortable, which built its own multipart body and
     * offered nowhere to put a token — so this was the one mutation on the page
     * with no CSRF check at all. The rules list had already solved that by
     * dropping the wrapper for sortablejs; the accounts list now does the same.
     *
     * Sending the whole order also makes the write idempotent: a duplicated
     * request lands on the same arrangement instead of shifting a row twice.
     *
     * What it deliberately does NOT do is touch isPrimary. That coupling — top
     * of the list means "sends your mail" — is the reported fault: dragging a
     * row to tidy a list silently changed which address Compose sent from, with
     * nothing on screen saying it would. Choosing the sender is makePrimary()
     * below, and it is a button that says what it does.
     */
    #[Route('/reorder', name: 'reorder', methods: ['POST'])]
    public function reorder(Request $request): JsonResponse
    {
        $this->assertCsrf($request, 'account_reorder');

        $ids = $request->toArray()['ids'] ?? null;

        if (false === is_array($ids)) {
            return $this->json(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        $ids      = array_values(array_filter(array_map('intval', $ids)));
        $accounts = $this->accountRepository->findForUserOrdered($this->getUser());

        // Indexed by id, so an id that is not this user's simply finds nothing
        // — the arrangement is built from rows we already fetched as theirs,
        // never from the ids the request asked for.
        $byId = [];

        foreach ($accounts as $account) {
            $byId[(int) $account->id] = $account;
        }

        $ordered = [];

        foreach ($ids as $id) {
            if (true === array_key_exists($id, $byId)) {
                $ordered[] = $byId[$id];

                unset($byId[$id]);
            }
        }

        // Anything the payload left out keeps its existing relative order at
        // the end, so a stale tab cannot delete rows from the list by omission.
        foreach ($byId as $account) {
            $ordered[] = $account;
        }

        $this->resequence($ordered);
        $this->entityManager->flush();

        return $this->json(['ok' => true]);
    }

    /**
     * Choose the account new messages are sent from.
     *
     * The explicit half of splitting order from identity. It used to be that
     * whatever sat at position 0 was primary, so this was reachable only by
     * dragging — and a person dragging a row is arranging a list, not changing
     * their return address. Now the list order says nothing about it and this
     * button is the only thing that does.
     */
    #[Route('/{id}/primary', name: 'primary', methods: ['POST'])]
    public function makePrimary(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->assertCsrf($request, 'account-primary' . $account->id);

        $this->refuseWhileRemoving($account);

        $this->accountCreator->makePrimary(
            $account,
            $this->accountRepository->findForUserOrdered($this->getUser()),
        );

        $this->entityManager->flush();

        return $this->streamAccountList($request, 'account.primary_set');
    }

    /**
     * Choose which entry of the palette this account's dot is painted with.
     *
     * `colorIndex` was handed out once, at creation, and nothing wrote it again.
     * This is the only thing that does, and it is a route of its own rather than
     * a field in edit() because edit() refuses an OAuth account outright — a
     * colour field there would have been missing on every Gmail and Outlook
     * account.
     *
     * The value is range-checked, not wrapped. SenderAvatarExtension::accountColor()
     * takes a modulo, which is right for a stored row it must never fail on and
     * wrong for input: 8 would be accepted and stored, and render as entry 0
     * while the picker marked nothing. Choosing a colour another account already
     * wears is allowed — it is the user's list, and "these two are a pair" is a
     * thing a person might want.
     *
     * Or a colour of the user's own, as `#rrggbb` (#638): see Account::$customColor.
     */
    #[Route('/{id}/colour', name: 'colour', methods: ['POST'])]
    public function colour(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->assertCsrf($request, 'account-colour' . $account->id);

        $this->refuseWhileRemoving($account);

        $value = $request->request->get('colour');

        // A colour of the user's own (#638): one field, two shapes, because the
        // palette and the custom swatch are one radio group in the menu and
        // mean the same thing — "wear this". A hex value sets the custom
        // colour; a palette index clears it again. Nothing in between: a short
        // form, a name or a stray character is refused, since the value is
        // printed into a style attribute on every list row.
        if (is_string($value) && 1 === preg_match(Account::CUSTOM_COLOR_PATTERN, $value)) {
            $account->customColor = strtolower($value);
            $this->entityManager->flush();

            return $this->streamAccountList($request, 'account.colour_set');
        }

        $index = filter_var($value, FILTER_VALIDATE_INT);

        if (false === $index || 0 > $index || SenderAvatarExtension::ACCOUNT_COLOURS <= $index) {
            throw new BadRequestHttpException('The colour is not one of the account palette, nor a #rrggbb colour.');
        }

        $account->colorIndex  = $index;
        $account->customColor = null;
        $this->entityManager->flush();

        return $this->streamAccountList($request, 'account.colour_set');
    }

    /**
     * What the interface calls this account (#673): Account::$nickname.
     *
     * A route of its own beside colour(), for colour()'s reason: edit() is
     * closed to OAuth accounts, and a Gmail account is as likely to want a
     * name as any. Trimmed, and blank clears it, so the account goes back to
     * showing its address. Too long is refused rather than cut, so what is
     * saved is what was typed.
     */
    #[Route('/{id}/nickname', name: 'nickname', methods: ['GET', 'POST'])]
    public function nickname(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        // The dialog the row's menu opens: a field does not belong in a menu.
        if ($request->isMethod('GET')) {
            $this->refuseWhileRemoving($account);

            return $this->render('settings/accounts/_nickname_modal.html.twig', ['account' => $account]);
        }

        $this->assertCsrf($request, 'account-nickname' . $account->id);

        $this->refuseWhileRemoving($account);

        $nickname = trim((string) $request->request->get('nickname', ''));

        if (mb_strlen($nickname) > Account::NICKNAME_MAX_LENGTH) {
            throw new BadRequestHttpException(sprintf('A nickname is at most %d characters.', Account::NICKNAME_MAX_LENGTH));
        }

        $account->nickname = '' === $nickname ? null : $nickname;
        $this->entityManager->flush();

        return $this->streamAccountList($request, null === $account->nickname ? 'account.nickname_cleared' : 'account.nickname_set');
    }

    /**
     * The picture this account's addresses wear (#707), in a dialog the row's
     * menu opens: a file to upload, or Remove to go back to the profile
     * picture.
     *
     * A route of its own for nickname()'s reason — edit() refuses OAuth
     * accounts, and a Gmail account is as likely to want a picture. Stored by
     * AvatarStorage, which scales it down and drops a photo's metadata, in a
     * folder of the account's own so that it never touches the owner's
     * profile picture.
     */
    #[Route('/{id}/picture', name: 'picture', methods: ['GET', 'POST'])]
    public function picture(Request $request, Account $account, AvatarStorage $avatars): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        if ($request->isMethod('GET')) {
            $this->refuseWhileRemoving($account);

            return $this->render('settings/accounts/_picture_modal.html.twig', [
                'account'   => $account,
                'reference' => null === $account->picture
                    ? null
                    : SenderPictureReference::for(SenderPictureReference::ACCOUNT, (int) $account->id, $account->picture),
            ]);
        }

        $this->assertCsrf($request, 'account-picture' . $account->id);

        $this->refuseWhileRemoving($account);

        $key = Account::pictureStorageKey((int) $account->id);

        if (true === $request->request->getBoolean('remove')) {
            $avatars->deleteAllFor($key);
            $account->picture = null;
            $this->entityManager->flush();

            return $this->streamAccountList($request, 'account.picture_removed');
        }

        $file = $request->files->get('picture');

        if (false === $file instanceof UploadedFile || false === $file->isValid() || false === $avatars->isAcceptable($file)) {
            throw new BadRequestHttpException('The picture is missing, too large, or not a PNG, JPEG, GIF or WebP image.');
        }

        $account->picture = $avatars->store($key, $file);
        $this->entityManager->flush();

        return $this->streamAccountList($request, 'account.picture_set');
    }

    /**
     * How often the scheduled poll syncs this account (#202).
     *
     * A route of its own beside colour(), for colour()'s reason: edit() refuses
     * OAuth accounts, and the interval is every account's. One of
     * Account::SYNC_INTERVALS and nothing else, refused rather than rounded, so
     * the menu always has the stored value to mark.
     *
     * The poll measures from $lastPolledAt, so a shorter interval applies at
     * the next tick that finds it run out, and a longer one simply waits.
     */
    #[Route('/{id}/sync-interval', name: 'sync_interval', methods: ['GET', 'POST'])]
    public function syncInterval(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        // The dialog the row's menu opens (#988), as for the nickname.
        if ($request->isMethod('GET')) {
            $this->refuseWhileRemoving($account);

            return $this->render('settings/accounts/_sync_interval_modal.html.twig', ['account' => $account]);
        }

        $this->assertCsrf($request, 'account-sync-interval' . $account->id);

        $this->refuseWhileRemoving($account);

        $minutes = filter_var($request->request->get('minutes'), FILTER_VALIDATE_INT);

        if (false === in_array($minutes, Account::SYNC_INTERVALS, true)) {
            throw new BadRequestHttpException('The interval is not one of the offered choices.');
        }

        $account->syncIntervalMinutes = $minutes;
        $this->entityManager->flush();

        return $this->streamAccountList($request, 'account.sync_interval_set');
    }

    #[Route('/test-connection', name: 'test_connection', methods: ['POST'])]
    public function testConnection(Request $request, ConnectionTester $tester, TranslatorInterface $translator): JsonResponse
    {
        // Not assertCsrf(): this one has always answered 400 rather than 403,
        // and moving it would change what its caller is handed.
        if (false === $this->isCsrfTokenValid('account_test', (string) $request->headers->get('X-CSRF-Token'))) {
            throw new BadRequestHttpException('Invalid CSRF token.');
        }

        $payload = json_decode($request->getContent(), true);

        if (false === is_array($payload)) {
            throw new BadRequestHttpException('Malformed payload.');
        }

        $account = new Account();
        $account->authType = 'password';
        $account->username = (string) ($payload['username'] ?? '');
        $account->password = (string) ($payload['password'] ?? '');
        $account->imapHost = (string) ($payload['imapHost'] ?? '');
        $account->imapPort = (int) ($payload['imapPort'] ?? 993);
        $account->imapEncryption = (string) ($payload['imapEncryption'] ?? 'ssl');
        $account->smtpHost = (string) ($payload['smtpHost'] ?? '');
        $account->smtpPort = (int) ($payload['smtpPort'] ?? 587);
        $account->smtpEncryption = (string) ($payload['smtpEncryption'] ?? 'starttls');

        // The protocol decides what is probed: without it every account is
        // tested as IMAP, and a JMAP host on 443 reads as unreachable with
        // sending "disabled". Missing or unknown is IMAP, as on the form.
        $account->incomingProtocol = IncomingProtocol::tryFrom((string) ($payload['incomingProtocol'] ?? '')) ?? IncomingProtocol::Imap;
        $account->jmapSessionUrl   = (string) ($payload['jmapSessionUrl'] ?? '');
        $account->jmapTokenAuth    = true === ($payload['jmapTokenAuth'] ?? false);

        // A second sign-in for sending, only when the form says it wants one
        // — the same flag-then-values the form itself submits. See
        // AccountType. A blank username is the account's own; that rule lives
        // in Account::$sendingUsername, so it is not repeated here.
        $separateSmtp = true === ($payload['separateSmtpPassword'] ?? false);

        if (true === $separateSmtp) {
            $account->smtpUsername = (string) ($payload['smtpUsername'] ?? '');
            $account->smtpPassword = (string) ($payload['smtpPassword'] ?? '');
        }

        // Blank on the edit form means "keep the stored one", for either.
        $needsStored = '' === $account->password || (true === $separateSmtp && '' === $account->smtpPassword);

        if (true === $needsStored && null !== ($payload['accountId'] ?? null)) {
            $existing = $this->accountRepository->find((int) $payload['accountId']);

            if (null === $existing) {
                throw $this->createNotFoundException();
            }

            // An administrator testing a managed mailbox from the person's
            // page (#988), or its owner where the policy lets them.
            if (false === (true === $existing->managed && true === $this->isGranted('ROLE_ADMIN'))) {
                $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $existing);

                $this->refuseServerEditOfManaged($existing);
            }

            // The stored password only goes to the servers it was typed for.
            // Without this a session alone could aim the test at a server of
            // its own and read the mailbox password off the wire. See
            // StoredSecretTarget.
            if (false === StoredSecretTarget::same($existing, $account)) {
                return $this->json(new ConnectionTestResult(
                    false,
                    $translator->trans('account.test.result.password_for_new_server'),
                    '',
                    null,
                    '',
                    '',
                )->toArray());
            }

            if ('' === $account->password) {
                $account->password = $existing->password;
            }

            if (true === $separateSmtp && '' === $account->smtpPassword) {
                $account->smtpPassword = $existing->smtpPassword;
            }
        }

        // One server is enough: an account may only send, through a relay,
        // or only receive (#628). Neither leaves nothing to test.
        if ('' === $account->username || ('' === $account->imapHost && '' === $account->smtpHost)) {
            return $this->json(new ConnectionTestResult(
                false,
                $translator->trans('account.test.result.missing_fields'),
                '',
                null,
                '',
                '',
            )->toArray());
        }

        if (('' !== $account->imapHost && false === MailServerHost::isValid($account->imapHost))
            || ('' !== $account->smtpHost && false === MailServerHost::isValid($account->smtpHost))) {
            return $this->json(new ConnectionTestResult(
                false,
                $translator->trans('account.test.result.host_invalid'),
                '',
                null,
                '',
                '',
            )->toArray());
        }

        if ('' === $account->password) {
            return $this->json(new ConnectionTestResult(
                false,
                $translator->trans('account.test.result.missing_password'),
                '',
                null,
                '',
                '',
            )->toArray());
        }

        return $this->json($tester->test($account)->toArray());
    }

    /**
     * Writes sequential sortOrder and re-derives the single primary (first row).
     * Caller is responsible for flushing.
     *
     * @param Account[] $orderedAccounts
     */
    /**
     * @param iterable<Account> $orderedAccounts
     */
    private function resequence(iterable $orderedAccounts): void
    {
        $this->accountCreator->resequence($orderedAccounts);
    }

    /**
     * @param bool $jobsChanged also redraw the jobs indicator, for a mutation
     *                          that has just queued one — see delete()
     */
    private function streamAccountList(Request $request, string $toastMessage, bool $jobsChanged = false): Response
    {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        // The list this streams back replaces the one on screen, so it has to
        // come back in the arrangement the user made — re-sorting it by name
        // here would silently undo a drag on the next toggle or delete.
        return $this->render('account/_mutation.stream.html.twig', [
            'toastMessage' => $toastMessage,
            'jobsChanged'  => $jobsChanged,
            ...$this->accountLists(),
        ]);
    }

    /**
     * What streamAccountList() sends, except that the services modal is
     * redrawn rather than emptied (#1065): the switches and the purge are
     * pressed inside it, and several of them belong together, so it stays open
     * until its own Close button closes it.
     */
    private function streamServices(Request $request, Account $account, string $toastMessage): Response
    {
        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return $this->render('settings/accounts/_service.stream.html.twig', [
            'account'      => $account,
            'toastMessage' => $toastMessage,
            ...$this->accountLists(),
        ]);
    }

    /**
     * The accounts, and which of them are being removed — in that order of
     * asking, removals FIRST, and the order is the point (#672).
     *
     * An account with little mail is removed by the worker in milliseconds,
     * often while the response to pressing Remove is still being rendered.
     * Asked the other way round, the list could be read with the account still
     * in it and the job read after it had finished: the row came back as an
     * ordinary one, with every control on it and nothing watching for it to go.
     * Asked this way, a job seen running means the row is greyed out and
     * watched, and a job already finished means the account was gone before the
     * list was read — the worker removes the account before it ends the job.
     *
     * @return array{removals: array<int, BackgroundJob>, manageableAccounts: iterable<Account>}
     */
    private function accountLists(): array
    {
        $user     = $this->getUser();
        $removals = null === $user ? [] : $this->removalState->activeFor($user);

        return [
            'removals'           => $removals,
            // Same ordering as the page this replaces and as reorder()'s own
            // stream — three renders of one list that used to disagree.
            'manageableAccounts' => $this->accountRepository->findForUserOrdered($user),
        ];
    }

    /**
     * Nothing changes on an account that is being removed. The page greys the
     * row out and offers nothing; this is for a tab that was open before, whose
     * buttons still work — switching a service back on would start the sync
     * the removal is racing to empty.
     */
    /**
     * Puts "type the password again" on a password field left blank while the
     * servers changed. See StoredSecretTarget.
     *
     * @param FormInterface<mixed> $form
     */
    private function refuseKeptSecret(FormInterface $form, string $field): void
    {
        $submitted = $form->get($field)->getData();

        if (null !== $submitted && '' !== $submitted) {
            return;
        }

        $form->get($field)->addError(new FormError($this->translator->trans('account.test.result.password_for_new_server')));
    }

    private function refuseWhileRemoving(Account $account): void
    {
        if (true === $this->removalState->isRemoving($account)) {
            throw new ConflictHttpException('The account is being removed.');
        }
    }

    /**
     * The server settings of a managed mailbox (#988) are its owner's to change
     * only where the policy "Users may change the server settings of a managed
     * mailbox" says so.
     */
    private function refuseServerEditOfManaged(Account $account): void
    {
        $user = $this->getUser();

        if (false === $user instanceof User || false === $this->managed->mayEditServer($user, $account)) {
            throw $this->createAccessDeniedException('The server settings of this mailbox are managed by an administrator.');
        }
    }
}

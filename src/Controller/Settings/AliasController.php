<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Account\EmailAliasSource;
use App\Domain\Enum\Account\EmailAliasStatus;
use App\Entity\Mail\Account;
use App\Entity\Mail\EmailAlias;
use App\Form\EmailAliasType;
use App\Form\Factory\AliasAddFormFactory;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\EmailAlias\EmailAliasRepository;
use App\Security\Voter\OwnershipVoter;
use App\Service\Gmail\GmailCollection;
use App\Service\Mail\AliasSeeder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Turbo\TurboBundle;

#[Route('/account/{id}/alias', name: 'app_alias_')]
#[IsGranted('ROLE_USER')]
final class AliasController extends AbstractController
{
    use ChecksCsrf;
    use FindsOwnedAlias;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccountRepository      $accountRepository,
        private readonly EmailAliasRepository   $aliasRepository,
        private readonly AliasSeeder            $aliasSeeder,
        private readonly AliasAddFormFactory    $aliasAddForms,
        private readonly GmailCollection        $gmailCollection,
    ) {}

    #[Route('/add', name: 'add', methods: ['POST'])]
    public function add(Request $request, Account $account): Response
    {
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $form = $this->createForm(EmailAliasType::class);
        $form->handleRequest($request);

        // Covers a missing or stale CSRF token as well as a malformed address:
        // both mean "do not write", and the toast says the same thing either way.
        if (false === $form->isSubmitted() || false === $form->isValid()) {
            return $this->streamResponse($request, $account, 'alias.invalid');
        }

        $address = EmailAlias::normalize((string) $form->get('address')->getData());

        if ('' === $address) {
            return $this->streamResponse($request, $account, 'alias.invalid');
        }

        if (null !== $this->aliasRepository->findOneByAccountAndAddress($account, $address)) {
            return $this->streamResponse($request, $account, 'alias.duplicate');
        }

        $alias = new EmailAlias(
            account: $account,
            address: $address,
            source: EmailAliasSource::Manual,
            status: EmailAliasStatus::Active,
        );

        $account->addAlias($alias);
        $this->em->persist($alias);
        $this->em->flush();

        return $this->streamResponse($request, $account, 'alias.added');
    }

    #[Route('/{aliasId}/primary', name: 'primary', methods: ['POST'])]
    public function makePrimary(Request $request, Account $account, int $aliasId): Response
    {
        $this->assertCsrf($request, 'alias-primary' . $aliasId);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);
        $target = $this->ownedAlias($account, $aliasId);

        foreach ($account->aliases as $alias) {
            if (EmailAliasStatus::Primary === $alias->status) {
                $alias->status = EmailAliasStatus::Active;
            }
        }

        $target->status = EmailAliasStatus::Primary;
        $this->em->flush();

        return $this->streamResponse($request, $account, 'alias.primary_set');
    }

    #[Route('/{aliasId}/status', name: 'status', methods: ['POST'])]
    public function setStatus(Request $request, Account $account, int $aliasId): Response
    {
        $this->assertCsrf($request, 'alias-status' . $aliasId);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);
        $target = $this->ownedAlias($account, $aliasId);

        $status = EmailAliasStatus::tryFrom((string) $request->request->get('status', ''));

        // A primary can't be disabled — demote it only via makePrimary on another.
        if (null === $status || EmailAliasStatus::Primary === $target->status) {
            return $this->streamResponse($request, $account, 'alias.status_blocked');
        }

        $target->status = $status;
        $this->em->flush();

        return $this->streamResponse($request, $account, 'alias.status_set');
    }

    #[Route('/{aliasId}/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request, Account $account, int $aliasId): Response
    {
        $this->assertCsrf($request, 'alias-delete' . $aliasId);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);
        $target = $this->ownedAlias($account, $aliasId);

        if (EmailAliasStatus::Primary === $target->status) {
            return $this->streamResponse($request, $account, 'alias.status_blocked');
        }

        $account->removeAlias($target);
        $this->em->remove($target);
        $this->em->flush();

        return $this->streamResponse($request, $account, 'alias.deleted');
    }

    /**
     * The name mail from this address goes out under.
     *
     * Empty clears it, and that is an answer rather than an error: the address
     * goes back to sending under the account's name, which is what every alias
     * does until somebody says otherwise (Account::senderNameFor()).
     *
     * Control characters are dropped on the way in. The name ends up in a
     * header, and although the mailer encodes it, a line break stored here
     * would also be shown in the From selector and published to JMAP clients,
     * none of which expect one.
     */
    #[Route('/{aliasId}/name', name: 'name', methods: ['POST'])]
    public function setName(Request $request, Account $account, int $aliasId): Response
    {
        $this->assertCsrf($request, 'alias-name' . $aliasId);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);
        $target = $this->ownedAlias($account, $aliasId);

        $name = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $request->request->get('name', ''));

        $target->displayName = mb_substr(trim($name), 0, 255);

        // A name that becomes the main one is no longer another one: listed
        // twice, it would be two lines in the From menu saying the same thing.
        if (null !== $target->displayName) {
            $target->removeOtherName($target->displayName);
        }

        $this->em->flush();

        return $this->streamResponse(
            $request,
            $account,
            null === $target->displayName ? 'alias.name_cleared' : 'alias.name_set',
        );
    }

    /**
     * Whether replies open on the account's default address instead of the
     * one the mail was sent to (#700). See Account::SETTING_REPLY_FROM_DEFAULT.
     *
     * Posted by a switch that submits itself, so an absent field is "off":
     * an unticked checkbox sends nothing at all.
     */
    #[Route('/reply-from-default', name: 'reply_from_default', methods: ['POST'])]
    public function replyFromDefault(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'alias-reply-from' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $account->repliesFromDefault = '1' === $request->request->get('replyFromDefault');
        $this->em->flush();

        return $this->streamResponse(
            $request,
            $account,
            true === $account->repliesFromDefault ? 'alias.reply_from_default_on' : 'alias.reply_from_default_off',
        );
    }

    /**
     * Another name this address sends under (#764): added, renamed or
     * removed, by what the form posts.
     *
     * One action for the three because they share every guard and the same
     * answer, and because a rename has to be one write — a remove and an add
     * would move the name to the end of the From menu.
     */
    #[Route('/{aliasId}/other-name', name: 'other_name', methods: ['POST'])]
    public function otherName(Request $request, Account $account, int $aliasId): Response
    {
        $this->assertCsrf($request, 'alias-other-name' . $aliasId);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);
        $target = $this->ownedAlias($account, $aliasId);

        $existing = (string) $request->request->get('existing', '');
        $name     = (string) $request->request->get('name', '');

        if ('' === $existing) {
            $toast = true === $target->addOtherName($name) ? 'alias.other_name_added' : 'alias.other_name_refused';
        } elseif (null === EmailAlias::cleanName($name)) {
            $target->removeOtherName($existing);
            $toast = 'alias.other_name_removed';
        } else {
            $toast = true === $target->renameOtherName($existing, $name) ? 'alias.other_name_saved' : 'alias.other_name_refused';
        }

        $this->em->flush();

        return $this->streamResponse($request, $account, $toast);
    }

    /**
     * Declare a domain a catch-all: every address at it reaches this mailbox.
     *
     * What that buys is answering as the address a mail was sent to
     * (ReplyFromResolver) without adding each one as an alias first. Refused
     * for Gmail and Microsoft accounts, where it could not work: both send as
     * the addresses the provider knows about and rewrite or reject any other
     * From, so the setting would promise something the first reply would break.
     */
    #[Route('/catch-all/add', name: 'catch_all_add', methods: ['POST'])]
    public function addCatchAll(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'alias-catch-all' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        if (true === $account->isGmail() || true === $account->isMicrosoft()) {
            return $this->streamResponse($request, $account, 'alias.catch_all_unsupported');
        }

        $domain = $this->domainFrom((string) $request->request->get('domain', ''));

        if (null === $domain) {
            return $this->streamResponse($request, $account, 'alias.catch_all_invalid');
        }

        $domains = $account->catchAllDomains;

        if (true === in_array($domain, $domains, true)) {
            return $this->streamResponse($request, $account, 'alias.catch_all_duplicate');
        }

        $domains[]                = $domain;
        $account->catchAllDomains = $domains;
        $this->em->flush();

        return $this->streamResponse($request, $account, 'alias.catch_all_added');
    }

    #[Route('/catch-all/remove', name: 'catch_all_remove', methods: ['POST'])]
    public function removeCatchAll(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'alias-catch-all' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $domain = strtolower(trim((string) $request->request->get('domain', '')));

        $account->catchAllDomains = array_values(array_filter(
            $account->catchAllDomains,
            static fn (string $existing): bool => $existing !== $domain,
        ));
        $this->em->flush();

        return $this->streamResponse($request, $account, 'alias.catch_all_removed');
    }

    /**
     * Say which Gmail account collects this account's mail, or that none does
     * (#842). See GmailCollection for what follows from it.
     */
    #[Route('/gmailify', name: 'gmailify', methods: ['POST'])]
    public function gmailify(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'alias-gmailify' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $carrierId = $request->request->getInt('carrier');
        $carrier   = 0 === $carrierId ? null : $this->accountRepository->find($carrierId);

        if ((0 !== $carrierId && null === $carrier) || false === $this->gmailCollection->set($account, $carrier)) {
            return $this->streamResponse($request, $account, 'alias.gmailify_unsupported');
        }

        return $this->streamResponse($request, $account, null === $carrier ? 'alias.gmailify_off' : 'alias.gmailify_on');
    }

    /** Merge the mail this account and its Gmail account both list already. */
    #[Route('/gmailify/merge', name: 'gmailify_merge', methods: ['POST'])]
    public function mergeGmailify(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'alias-gmailify-merge' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $queued = $this->gmailCollection->queueMerge($account);

        return $this->streamResponse($request, $account, $queued ? 'alias.gmailify_merge_started' : 'alias.gmailify_merge_refused', jobsChanged: $queued);
    }

    /** Give the mail Gmail filed under this account back to the Gmail account. */
    #[Route('/gmailify/return', name: 'gmailify_return', methods: ['POST'])]
    public function returnGmailMail(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'alias-gmailify-return' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $queued = $this->gmailCollection->queueReturn($account);

        return $this->streamResponse($request, $account, $queued ? 'alias.gmailify_return_started' : 'alias.gmailify_return_refused', jobsChanged: $queued);
    }

    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'alias-refresh' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $this->aliasSeeder->seed($account);

        return $this->streamResponse($request, $account, 'alias.refreshed');
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * A domain name out of whatever was typed, or null when it is not one.
     *
     * Forgiving about the spellings people reach for — `@example.com`,
     * `*@example.com`, a pasted address — because all of them mean the same
     * domain, and strict about the result: letters, digits and hyphens in
     * dot-separated labels with a top-level one, which is what a domain mail
     * is delivered to looks like. An internationalised name goes in as its
     * punycode form, the way it appears in an address on the wire.
     */
    private function domainFrom(string $typed): ?string
    {
        $domain = strtolower(trim($typed));
        $at     = strrpos($domain, '@');

        if (false !== $at) {
            $domain = substr($domain, $at + 1);
        }

        $domain = trim($domain, " .\t");

        if (strlen($domain) > 253 || 1 !== preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domain)) {
            return null;
        }

        return $domain;
    }

    private function streamResponse(Request $request, Account $account, string $toastMessage, bool $jobsChanged = false): Response
    {
        $manageableAccounts = $this->accountRepository->findForUserOrdered($this->getUser());

        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('alias/_mutation.stream.html.twig', [
                'account'            => $account,
                'manageableAccounts' => $manageableAccounts,
                'toastMessage'       => $toastMessage,
                'jobsChanged'        => $jobsChanged,
                // Fresh, unsubmitted forms: the stream replaces the whole list,
                // and the add field should come back empty.
                'aliasForms'         => $this->aliasAddForms->forAccounts($manageableAccounts),
            ]);
        }

        // The Aliases page. This used to be bare /settings, which opened
        // Profile — the no-script fallback lost the list just changed.
        return $this->redirectToRoute('app_settings_page', ['page' => 'aliases']);
    }
}

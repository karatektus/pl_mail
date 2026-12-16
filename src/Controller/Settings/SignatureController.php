<?php

declare(strict_types=1);

namespace App\Controller\Settings;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Mail\Account;
use App\Repository\Mail\Account\AccountRepository;
use App\Security\Policy\RequiresFeature;
use App\Security\Voter\OwnershipVoter;
use App\Service\Mail\SignatureImporter;
use App\Service\Mail\SignatureProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Turbo\TurboBundle;

/**
 * The Signatures section.
 *
 * Its own section and its own controller, split out of ComposeDefaultsController
 * — which keeps the read-receipt defaults. A signature is a paragraph of HTML
 * that needs an editor and a Save button; a read-receipt default is a
 * three-item dropdown that submits itself. Sharing a panel meant the paragraph
 * was pushed below a list of aliases and the dropdown was pushed below four
 * editors, and neither control was where anyone looked for it.
 *
 * Shaped after AliasController: same per-action CSRF, same ownership check,
 * same stream-or-redirect response, so the panel still works with JavaScript
 * off.
 *
 * THREE STATES PER ADDRESS, TWO OF THEM WRITES
 * ────────────────────────────────────────────
 * An alias either has no key (inherits the account signature), or has a key
 * holding HTML, or has a key holding the empty string (signs with nothing,
 * deliberately, on an account that does have one). SignatureProvider reads the
 * difference by the key's PRESENCE — see its class docblock — so "inherit"
 * must unsetSetting() and must never store ''.
 *
 * One alias route carries all three, keyed on which button posted:
 *
 *   inherit=1   → unsetSetting(): back to the account signature.
 *   override=1  → seed the key with the account's current signature, so the
 *                 editor appears with what this address is already sending
 *                 rather than empty. Nothing about the outgoing mail changes
 *                 at that moment, which is what makes the button safe to
 *                 press out of curiosity.
 *   otherwise   → store the posted signature, sanitised. An empty post here
 *                 is the deliberate "signs with nothing".
 *
 * One route rather than three because all three are the same sentence about
 * the same key, and splitting them would give the panel three CSRF ids for
 * one row.
 *
 * NO MIGRATION. Everything lives in Account::$settings, the existing jsonb bag.
 *
 * SANITISED, ALWAYS. What arrives is the innerHTML of a contenteditable, which
 * is to say whatever the clipboard held when the user last pasted into it, and
 * it is about to be injected verbatim into every message this account sends.
 * SignatureProvider::sanitize() runs it through the same allow-list as inbound
 * mail — never mind that this endpoint is CSRF-protected and owner-checked,
 * because the threat is not only someone else's post.
 */
#[Route('/account/{id}/signature', name: 'app_signature_')]
#[IsGranted('ROLE_USER')]
#[RequiresFeature(PolicyKey::Signature)]
final class SignatureController extends AbstractController
{
    use ChecksCsrf;
    use FindsOwnedAlias;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AccountRepository      $accountRepository,
        private readonly SignatureProvider      $signatures,
        private readonly SignatureImporter      $importer,
    ) {
    }

    /**
     * What a signature would be stored as, without storing it.
     *
     * This is the editor's "Rendered" view of HTML typed as source: the same
     * import a save runs (SignatureImporter), returned instead of written, so
     * what the user is shown before saving is what the save will keep — not
     * the browser's own rendering of markup the server is about to cut down.
     * The report beside the HTML names what was removed.
     *
     * Its own token, per account, sent the way a form would send it. Nothing
     * is written here, but the import fetches the images the HTML names, and a
     * request that makes the server fetch something is not one to accept from
     * another site's page.
     */
    #[Route('/preview', name: 'preview', methods: ['POST'])]
    public function preview(Request $request, Account $account): JsonResponse
    {
        $this->assertCsrf($request, 'signature-preview' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        return new JsonResponse(
            $this->importer->import((string) $request->request->get('signature', ''))->toArray(),
        );
    }

    /**
     * The account-wide signature, used by every address that has none of its own.
     */
    #[Route('', name: 'default', methods: ['POST'])]
    public function setDefault(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'settings-signature' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $account->setSetting(
            Account::SETTING_SIGNATURE,
            $this->importer->import((string) $request->request->get('signature', ''))->html,
        );
        $this->em->flush();

        return $this->streamResponse($request, 'settings.signature.saved');
    }

    /**
     * Set, seed or clear the account's signature for replies (#695) — the same
     * three posts as an address's own, for the same three states.
     */
    #[Route('/reply', name: 'reply', methods: ['POST'])]
    public function setForReplies(Request $request, Account $account): Response
    {
        $this->assertCsrf($request, 'settings-signature-reply' . $account->id);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        if (true === $request->request->getBoolean('inherit')) {
            $account->unsetSetting(Account::SETTING_REPLY_SIGNATURE);
            $this->em->flush();

            return $this->streamResponse($request, 'settings.signature.replies.reverted');
        }

        if (true === $request->request->getBoolean('override')) {
            // Seeded with the account's, so the editor opens on something to
            // shorten rather than on nothing. Not twice: see setForAlias().
            if (null === $account->getSetting(Account::SETTING_REPLY_SIGNATURE)) {
                $account->setSetting(
                    Account::SETTING_REPLY_SIGNATURE,
                    $this->signatures->sanitize((string) $account->getSetting(Account::SETTING_SIGNATURE, '')),
                );
                $this->em->flush();
            }

            return $this->streamResponse($request, 'settings.signature.replies.overriding');
        }

        $account->setSetting(
            Account::SETTING_REPLY_SIGNATURE,
            $this->importer->import((string) $request->request->get('signature', ''))->html,
        );
        $this->em->flush();

        return $this->streamResponse($request, 'settings.signature.saved');
    }

    /**
     * Set, seed or clear one address's own signature. See the class docblock
     * for why all three share a route.
     */
    #[Route('/{aliasId}', name: 'alias', requirements: ['aliasId' => '\\d+'], methods: ['POST'])]
    public function setForAlias(Request $request, Account $account, int $aliasId): Response
    {
        $this->assertCsrf($request, 'settings-signature-alias' . $aliasId);
        $this->denyAccessUnlessGranted(OwnershipVoter::OWN, $account);

        $alias = $this->ownedAlias($account, $aliasId);
        $key   = Account::signatureAliasSetting((int) $alias->id);

        if (true === $request->request->getBoolean('inherit')) {
            $account->unsetSetting($key);
            $this->em->flush();

            return $this->streamResponse($request, 'settings.signature.reverted');
        }

        if (true === $request->request->getBoolean('override')) {
            // Already overriding: pressing it again must not overwrite what is
            // stored with the account's copy. The button is not drawn in that
            // state, but a second POST of a stale panel would arrive here.
            if (null === $account->getSetting($key)) {
                $account->setSetting(
                    $key,
                    $this->signatures->sanitize((string) $account->getSetting(Account::SETTING_SIGNATURE, '')),
                );
                $this->em->flush();
            }

            return $this->streamResponse($request, 'settings.signature.overriding');
        }

        $account->setSetting(
            $key,
            $this->importer->import((string) $request->request->get('signature', ''))->html,
        );
        $this->em->flush();

        return $this->streamResponse($request, 'settings.signature.saved');
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * Replaces the whole panel, not the row that changed.
     *
     * Every alias row is captioned by the account signature above it ("uses
     * the account signature"), and the disclosure's own open/closed state and
     * its count of overrides both follow from the set of rows — so a partial
     * swap could leave a badge saying "1" over a list with none.
     */
    private function streamResponse(Request $request, string $toastMessage): Response
    {
        if (TurboBundle::STREAM_FORMAT === $request->getPreferredFormat()) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return $this->render('settings/_signature.stream.html.twig', [
                'manageableAccounts' => $this->accountRepository->findForUserOrdered($this->getUser()),
                'toastMessage'       => $toastMessage,
            ]);
        }

        return $this->redirectToRoute('app_settings_page', ['page' => 'signature']);
    }
}

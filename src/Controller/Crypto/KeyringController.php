<?php

declare(strict_types=1);

namespace App\Controller\Crypto;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Crypto\UserKeyCopyKind;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\ContactKeyRefused;
use App\Domain\Exception\KeyringRefused;
use App\Entity\User\User;
use App\Security\Policy\RequiresFeature;
use App\Repository\Mail\Account\AccountRepository;
use App\Service\Crypto\KeyPublishing;
use App\Service\Crypto\Keyring;
use App\Service\Crypto\KeyringView;
use App\Service\Crypto\MailboxKeys;
use App\Service\Crypto\SmimeCertificates;
use App\Service\Demo\DemoMode;
use Closure;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Where a browser keeps the keyring it made, and fetches it back.
 *
 * Thin over App\Service\Crypto\Keyring, which holds every rule; this turns
 * JSON into calls and refusals into a 422 the page can log. Each write answers
 * with the whole keyring as it now stands (KeyringView), so the browser never
 * has to guess what a write did to rows it did not name — a key deleted
 * because another was imported for its address, say.
 *
 * Writes carry the `keyring` CSRF token in X-CSRF-Token; see ChecksCsrf.
 *
 * Publishing an address key to a public key server (KeyPublishing) answers
 * the same way, with the publication rows inside the keyring; its refusals
 * are the person's to act on — the server could not be reached, too many in
 * a row — so they come back as a 422 with the sentence to show.
 */
#[Route('/keyring', name: 'app_keyring_')]
#[IsGranted('ROLE_USER')]
final class KeyringController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly Keyring           $keyring,
        private readonly KeyringView       $view,
        private readonly SmimeCertificates $smime,
        private readonly DemoMode          $demoMode,
        private readonly LoggerInterface   $logger,
        private readonly KeyPublishing     $publishing,
        private readonly TranslatorInterface $translator,
        private readonly MailboxKeys       $mailboxKeys,
        private readonly AccountRepository $accounts,
    ) {
    }

    #[Route('', name: 'state', methods: ['GET'])]
    public function state(#[CurrentUser] User $user): JsonResponse
    {
        return $this->keyringResponse($user);
    }

    #[RequiresFeature(PolicyKey::Encryption)]

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $this->keyring->create(
                $user,
                (string) ($body['userKey'] ?? ''),
                $this->list($body['addressKeys'] ?? null),
                isset($body['deviceCopy']) ? (string) $body['deviceCopy'] : null,
                isset($body['deviceLabel']) ? (string) $body['deviceLabel'] : null,
                isset($body['passphrase']) && is_array($body['passphrase']) ? $body['passphrase'] : null,
            );
        });
    }

    /**
     * A new encryption passphrase for a keyring that hangs off one: its salt
     * and iteration count, and every active user key re-wrapped under it. The
     * passphrase itself never comes here. See Keyring::changePassphrase().
     */
    #[RequiresFeature(PolicyKey::Encryption)]
    #[Route('/passphrase', name: 'passphrase_change', methods: ['POST'])]
    public function changePassphrase(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $this->keyring->changePassphrase(
                $user,
                is_array($body['passphrase'] ?? null) ? $body['passphrase'] : [],
                is_array($body['rewrapped'] ?? null) ? $body['rewrapped'] : [],
            );
        });
    }

    #[RequiresFeature(PolicyKey::Encryption)]

    #[Route('/address-keys', name: 'address_keys_add', methods: ['POST'])]
    public function addAddressKeys(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $this->keyring->addAddressKeys($user, (int) ($body['userKeyId'] ?? 0), $this->list($body['addressKeys'] ?? null));
        });
    }

    /** The key this person receives shared mailbox keys with (#1032). */
    #[Route('/receiving-key', name: 'receiving_key_add', methods: ['POST'])]
    public function addReceivingKey(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $this->keyring->addReceivingKey($user, $body);
        });
    }

    /**
     * The owner hands their key for a shared mailbox over to it (#1032): the
     * keys re-locked under a fresh token, and that token wrapped for every
     * holder who has a receiving key. See MailboxKeys::adopt().
     */
    #[Route('/mailbox-keys/adopt', name: 'mailbox_key_adopt', methods: ['POST'])]
    public function adoptMailboxKey(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $account = $this->accounts->find((int) ($body['accountId'] ?? 0));

            if (null === $account) {
                throw new KeyringRefused('No such mailbox.');
            }

            $this->mailboxKeys->adopt($user, $account, $this->list($body['keys'] ?? null), $this->list($body['copies'] ?? null));
        });
    }

    #[Route('/address-keys/used', name: 'address_keys_used', methods: ['POST'])]
    public function markUsed(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $this->keyring->markUsed($user, $this->list($body['ids'] ?? null));
        });
    }

    #[RequiresFeature(PolicyKey::Encryption)]

    #[Route('/address-keys/{id}/primary', name: 'address_key_primary', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function makePrimary(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user, $id): void {
            $this->keyring->makePrimary($user, $id, (string) ($body['email'] ?? ''));
        });
    }

    /**
     * With the key's revocation when the browser could make one (`revokedKey`,
     * the public key with its revocation signature): a key server the key was
     * published to is handed it, so it stops vouching for the key. Marking
     * the key does not wait on that — a revocation that is refused or does
     * not get through is logged, and KeyPublishing sends it again on refresh.
     */
    #[Route('/address-keys/{id}/compromised', name: 'address_key_compromised', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function markCompromised(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user, $id): void {
            $this->keyring->markCompromised($user, $id);

            if (is_string($body['revokedKey'] ?? null) && '' !== $body['revokedKey']) {
                try {
                    $this->publishing->revoke($user, $id, $body['revokedKey']);
                } catch (ContactKeyRefused $refused) {
                    $this->logger->warning('The revocation sent for address key {id} was refused: {reason}', ['id' => $id, 'reason' => $refused->translationKey, 'user' => $user->id]);
                }
            }
        });
    }

    /**
     * Publishes the key to a key server: the upload, then the server asked to
     * mail every address not yet confirmed a link. The page asked the person
     * first; this is what they agreed to.
     */
    #[RequiresFeature(PolicyKey::Encryption)]
    #[Route('/address-keys/{id}/publish', name: 'address_key_publish', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function publish(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($request, $user, $id): void {
            $this->publishing->publish($user, $id, (string) ($body['host'] ?? ''), $request->getLocale());
        });
    }

    /** What the key server holds now, for a key already published there. */
    #[RequiresFeature(PolicyKey::Encryption)]
    #[Route('/address-keys/{id}/publication', name: 'address_key_publication', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function refreshPublication(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user, $id): void {
            $this->publishing->refresh($user, $id, (string) ($body['host'] ?? ''));
        });
    }

    #[Route('/user-keys/{id}/rewrap', name: 'user_key_rewrap', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function rewrap(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user, $id): void {
            $this->keyring->rewrap($user, $id, (string) ($body['wrapped'] ?? ''));
        });
    }

    #[RequiresFeature(PolicyKey::Encryption)]

    #[Route('/copies', name: 'copy_add', methods: ['POST'])]
    public function addCopy(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $kind = UserKeyCopyKind::tryFrom((string) ($body['kind'] ?? ''))
                ?? throw new KeyringRefused('Unknown kind of recovery copy.');

            $this->keyring->addCopy(
                $user,
                (int) ($body['userKeyId'] ?? 0),
                $kind,
                (string) ($body['wrapped'] ?? ''),
                isset($body['label']) ? (string) $body['label'] : null,
            );
        });
    }

    #[Route('/copies/{id}/used', name: 'copy_used', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function copyUsed(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function () use ($user, $id): void {
            $this->keyring->touchCopy($user, $id);
        });
    }

    #[Route('/copies/{id}/remove', name: 'copy_remove', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function removeCopy(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function () use ($user, $id): void {
            $this->keyring->removeCopy($user, $id);
        });
    }

    /**
     * An S/MIME certificate from a PKCS#12 file the browser opened: the
     * certificate and its chain as PEM, the private key wrapped under the
     * user key named. See SmimeCertificates for what is refused.
     */
    #[RequiresFeature(PolicyKey::Encryption)]
    #[Route('/smime', name: 'smime_import', methods: ['POST'])]
    public function importSmime(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        return $this->write($request, $user, function (array $body) use ($user): void {
            $this->smime->import(
                $user,
                (int) ($body['userKeyId'] ?? 0),
                (string) ($body['certificate'] ?? ''),
                (string) ($body['chain'] ?? ''),
                $body['privateKey'] ?? null,
            );
        });
    }

    #[Route('/smime/{id}/remove', name: 'smime_remove', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function removeSmime(Request $request, #[CurrentUser] User $user, int $id): JsonResponse
    {
        return $this->write($request, $user, function () use ($user, $id): void {
            $this->smime->remove($user, $id);
        });
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /**
     * @param Closure(array<string, mixed>): void $write
     */
    private function write(Request $request, User $user, Closure $write): JsonResponse
    {
        $this->assertCsrf($request, 'keyring');

        if (true === $this->demoMode->isEnabled()) {
            throw $this->createAccessDeniedException('A demo mailbox has no keyring.');
        }

        $body = json_decode($request->getContent(), true);

        try {
            $write(is_array($body) ? $body : []);
        } catch (ContactKeyRefused $refused) {
            // Publishing's, and the person's to act on: said in their words.
            return new JsonResponse(['error' => $this->translator->trans($refused->translationKey)], 422);
        } catch (KeyringRefused $refused) {
            // Logged, because the person cannot do anything about it and the
            // only witness of a browser sending something broken is here.
            $this->logger->warning('Keyring write refused: {reason}', ['reason' => $refused->getMessage(), 'user' => $user->id]);

            return new JsonResponse(['error' => $refused->getMessage()], 422);
        }

        return $this->keyringResponse($user);
    }

    private function keyringResponse(User $user): JsonResponse
    {
        // Wrapped key material for one person: never to be kept by anything
        // between the browser and here.
        return new JsonResponse($this->view->build($user), headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * @return list<mixed>
     */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}

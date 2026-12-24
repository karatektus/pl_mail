<?php

declare(strict_types=1);

namespace App\Controller\Admin\Mailbox;

use App\Controller\ChecksCsrf;
use App\Domain\Enum\Crypto\MailboxKeyOrigin;
use App\Domain\Enum\Crypto\MailboxKeyStatus;
use App\Domain\Exception\KeyringRefused;
use App\Entity\Mail\Account;
use App\Entity\User\User;
use App\Service\Crypto\KeyPublishing;
use App\Service\Crypto\MailboxKeys;
use App\Service\Crypto\SendingKey;
use App\Service\System\InstanceSwitches;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * A shared mailbox's key, from its page in Admin → Mailboxes (#1032).
 *
 * The admin's browser does the cryptography (assets/crypto/keyring.js) and
 * posts the result here, with the keyring's CSRF token like every keyring
 * write. A new key only where the owner had none to hand over; copies only for
 * holders, to their current receiving keys, from an admin who holds the key.
 * MailboxKeys holds those rules.
 */
#[Route('/admin', name: 'app_admin_mailbox_key_')]
#[IsGranted('ROLE_ADMIN')]
final class MailboxKeyController extends AbstractController
{
    use ChecksCsrf;

    public function __construct(
        private readonly MailboxKeys      $mailboxKeys,
        private readonly InstanceSwitches $switches,
        private readonly LoggerInterface  $logger,
        private readonly SendingKey       $sendingKeys,
        private readonly KeyPublishing    $publishing,
    ) {
    }

    /**
     * What the admin's browser needs, read after it has unlocked — the unlock
     * may have made the admin's own receiving key: the mailbox's addresses,
     * every holder with a receiving key, and the copies this admin can hand
     * over now.
     */
    #[Route('/mailboxes/{id}/key', name: 'state', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function state(Account $account, #[CurrentUser] User $admin): JsonResponse
    {
        $this->assertShared($account);

        $overview = $this->mailboxKeys->overview($account);
        $holders  = [];

        foreach ($overview['holders'] as $holder) {
            if (null !== $holder['receivingKey']) {
                $holders[] = [
                    'userId'         => $holder['user']->id,
                    'receivingKeyId' => $holder['receivingKey']->id,
                    'publicKey'      => $holder['receivingKey']->publicKey,
                ];
            }
        }

        return new JsonResponse([
            'addresses' => $overview['addresses'],
            'waiting'   => $overview['waiting'],
            'holders'   => $holders,
            'pending'   => $this->pendingFor($admin, $account),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/mailboxes/{id}/key', name: 'create', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function create(Request $request, Account $account, #[CurrentUser] User $admin): JsonResponse
    {
        $this->assertShared($account);

        $locale = $request->getLocale();

        return $this->write($request, $admin, function (array $body) use ($account, $admin, $locale): void {
            $origin = MailboxKeyOrigin::tryFrom((string) ($body['origin'] ?? ''));

            if (null === $origin) {
                throw new KeyringRefused('Expected generated or imported.');
            }

            $previous = $this->sendingKeys->mailbox($account);

            $this->mailboxKeys->create(
                $admin,
                $account,
                $origin,
                is_array($body['key'] ?? null) ? $body['key'] : [],
                is_array($body['copies'] ?? null) ? array_values($body['copies']) : [],
            );

            // Replaced: the new key goes wherever the old one was published
            // (#1035). The Web Key Directory serves the active key already.
            if (null !== $previous) {
                $this->publishing->republishMailbox($admin, $account, $previous, $locale);
            }
        });
    }

    /**
     * The copies this admin can hand over in every mailbox — for the user and
     * group editors, whose changes can leave people waiting in several.
     */
    #[Route('/mailbox-keys/pending', name: 'pending', methods: ['GET'])]
    public function pending(#[CurrentUser] User $admin): JsonResponse
    {
        $this->assertTeamFeatures();

        return new JsonResponse(['pending' => $this->pendingFor($admin, null)], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/mailbox-keys/hand-over', name: 'hand_over', methods: ['POST'])]
    public function handOver(Request $request, #[CurrentUser] User $admin): JsonResponse
    {
        $this->assertTeamFeatures();

        return $this->write($request, $admin, function (array $body) use ($admin): void {
            $this->mailboxKeys->handOver($admin, is_array($body['copies'] ?? null) ? array_values($body['copies']) : []);
        });
    }

    /** The mailbox's public key, for anybody an admin wants to give it to. */
    #[Route('/mailboxes/{id}/key.asc', name: 'export', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function export(Account $account): Response
    {
        $this->assertShared($account);

        foreach ($this->mailboxKeys->overview($account)['keys'] as $key) {
            if (MailboxKeyStatus::Active === $key->status) {
                return new Response($key->publicKey, headers: [
                    'Content-Type'        => 'application/pgp-keys',
                    'Content-Disposition' => sprintf('attachment; filename="%s.asc"', preg_replace('/[^a-z0-9@._-]+/i', '_', (string) $account->displayAddress)),
                ]);
            }
        }

        throw $this->createNotFoundException('This mailbox has no key.');
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /** @return list<array{mailboxKeyId: ?int, userId: ?int, receivingKeyId: ?int, publicKey: string}> */
    private function pendingFor(User $admin, ?Account $account): array
    {
        return array_map(static fn (array $item): array => [
            'mailboxKeyId'   => $item['mailboxKey']->id,
            'userId'         => $item['user']->id,
            'receivingKeyId' => $item['receivingKey']->id,
            'publicKey'      => $item['receivingKey']->publicKey,
        ], $this->mailboxKeys->pendingFor($admin, $account));
    }

    private function write(Request $request, User $admin, callable $write): JsonResponse
    {
        $this->assertCsrf($request, 'keyring');

        $body = json_decode($request->getContent(), true);

        try {
            $write(is_array($body) ? $body : []);
        } catch (KeyringRefused $refused) {
            $this->logger->warning('Mailbox key write refused: {reason}', ['reason' => $refused->getMessage(), 'user' => $admin->id]);

            return new JsonResponse(['error' => $refused->getMessage()], 422);
        }

        return new JsonResponse(['ok' => true], headers: ['Cache-Control' => 'no-store']);
    }

    private function assertTeamFeatures(): void
    {
        if (false === $this->switches->teamFeatures()) {
            throw $this->createNotFoundException('Team features are off.');
        }
    }

    private function assertShared(Account $account): void
    {
        $this->assertTeamFeatures();

        if (false === $account->managed || null === $account->usr || null !== $account->usr->deletedAt) {
            throw $this->createNotFoundException('Only a managed mailbox can be shared.');
        }
    }
}

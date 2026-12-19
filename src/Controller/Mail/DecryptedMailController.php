<?php

declare(strict_types=1);

namespace App\Controller\Mail;

use App\Controller\ChecksCsrf;
use App\Domain\Exception\DecryptedMailRefused;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\User\User;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageDecryptedRepository;
use App\Security\Voter\MailboxVoter;
use App\Service\Crypto\DecryptedMail;
use App\Service\Crypto\DecryptedMailPolicy;
use App\Service\Crypto\MailboxKeys;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Where a browser hands over decrypted mail for an account that keeps it on
 * the server, and finds out which messages are still waiting.
 *
 * The browser does the decrypting — it is the only thing with the key — in
 * the background, whenever the keyring is open
 * (assets/controllers/crypto/decrypted_mail_controller.js), and straight away
 * when a message is read (mail--encrypted-message). See DecryptedMail for what
 * the server does with it.
 */
#[IsGranted('ROLE_USER')]
final class DecryptedMailController extends AbstractController
{
    use ChecksCsrf;

    /** Enough to keep a tab busy for a while; it asks again when done. */
    private const int PENDING_BATCH = 25;

    public function __construct(
        private readonly DecryptedMail          $decryptedMail,
        private readonly DecryptedMailPolicy    $policy,
        private readonly LoggerInterface        $logger,
        private readonly AccountRepository $accountRepository,
        private readonly MessageDecryptedRepository $messageDecryptedRepository,
        private readonly MailboxKeys $mailboxKeys,
    ) {
    }

    /** Encrypted mail still without its decrypted body, newest first. */
    #[Route('/mail/decrypted/pending', name: 'app_mail_decrypted_pending', methods: ['GET'])]
    public function pending(#[CurrentUser] User $user): JsonResponse
    {
        $accounts = array_values(array_filter(
            $this->accountRepository->findActiveForUserOrdered($user),
            fn (Account $account): bool => $this->policy->keeps($account),
        ));

        // And the shared mailboxes whose key this person holds (#1033): any
        // holder whose keys are open does the catch-up, not only the owner.
        foreach ($this->mailboxKeys->copiesFor($user) as $copy) {
            $account = $copy->mailboxKey->account;

            if (true === $this->policy->keeps($account) && false === in_array($account, $accounts, true)) {
                $accounts[] = $account;
            }
        }

        $keyed = $this->mailboxKeys->keyedAccountIds();

        if ([] === $accounts) {
            return new JsonResponse(['messages' => []], headers: ['Cache-Control' => 'private, no-store']);
        }

        $messages = $this->messageDecryptedRepository->findAwaitingDecryption($accounts, self::PENDING_BATCH);

        return new JsonResponse(['messages' => array_map(fn (Message $message): array => [
            'id'     => $message->id,
            'raw'    => $this->generateUrl('app_mail_message_raw', ['id' => $message->id]),
            'upload' => $this->generateUrl('app_mail_decrypted_upload', ['id' => $message->id]),
            // Opened with the mailbox's own keys (#1033).
            'mailbox' => in_array((int) $message->account->id, $keyed, true) ? $message->account->id : null,
        ], $messages)], headers: ['Cache-Control' => 'private, no-store']);
    }

    /**
     * One decrypted message: the inner MIME message, as the request body.
     * 204 when it is kept (or already was), 422 when it may not or cannot be.
     */
    #[Route('/mail/message/{id}/plaintext', name: 'app_mail_decrypted_upload', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function upload(Request $request, Message $message): Response
    {
        // The owner, for their own mail; in a mailbox with a key of its own,
        // anybody who may read it and holds a copy of that key (#1033) —
        // nobody else could have opened it, so nobody else hands it in.
        $this->denyAccessUnlessGranted(MailboxVoter::READ, $message);

        $user    = $this->getUser();
        $account = $message->account;
        $keyed   = in_array((int) $account->id, $this->mailboxKeys->keyedAccountIds(), true);
        $holds   = $user instanceof User && [] !== array_filter(
            $this->mailboxKeys->copiesFor($user),
            static fn ($copy): bool => $copy->mailboxKey->account === $account,
        );

        if (true === $keyed ? false === $holds : $account->usr !== $user) {
            throw $this->createAccessDeniedException('Only somebody holding the key hands in what it opened.');
        }
        $this->assertCsrf($request, 'ajax');

        try {
            $this->decryptedMail->accept($message, $request->getContent());
        } catch (DecryptedMailRefused $refused) {
            $this->logger->info('Decrypted mail refused: {reason}', ['reason' => $refused->getMessage(), 'message' => $message->id]);

            return new Response('', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}

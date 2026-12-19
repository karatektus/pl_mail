<?php

declare(strict_types=1);

namespace App\Command\Test;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Entity\Mail\Account;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Entity\Mail\MessageThread;
use App\Jmap\State\JmapObjectType;
use App\Jmap\State\StateManager;
use App\Repository\Mail\Account\AccountRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\MessageThread\MessageThreadRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Label\LabelResolver;
use App\Service\Mail\MailBodySanitizer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Seeds one inbox thread whose body shows an image embedded by `cid:`, for the
 * spec that forwards and answers it (#1206).
 *
 * The mail as an importer leaves it: the body references the image as
 * `cid:…`, the image is a stored part with that Content-ID and isInline set,
 * and the mail has no attachments to speak of. bodyHtmlSafe is built by the
 * real sanitiser, so the reading pane shows the picture the way it shows a
 * received one.
 *
 * Its own command rather than a part on app:test:seed-attachment's message:
 * that one is the attachment specs' fixture, and a picture in its body would
 * change what they see. Into the same account, for the reason that command
 * gives — seed-mail rebuilds that account, and an extra account would leave
 * this thread in every inbox the mail specs count. Only its own thread is
 * replaced on a re-run.
 *
 * Refuses to run in prod.
 */
#[AsCommand(
    name: 'app:test:seed-inline-image',
    description: 'Seed an inbox thread whose body shows a cid: image, for the quoted-image E2E tests',
)]
final class SeedInlineImageCommand extends Command
{
    use TargetsTestUser;

    /** Shared with app:test:seed-mail — see SeedTestAttachmentCommand. */
    private const string SEED_ACCOUNT_USERNAME = 'mailbox@e2e.test';
    private const string SUBJECT = 'E2E Inline Image';
    private const string FILENAME = 'e2e-screenshot.png';
    private const string CONTENT_ID = 'e2e-screenshot@e2e.test';

    /** 1×1 opaque PNG — enough for an <img> to report a natural size. */
    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function __construct(
        private readonly EntityManagerInterface  $entityManager,
        private readonly UserRepository          $userRepository,
        private readonly AccountRepository       $accountRepository,
        private readonly MessageRepository       $messageRepository,
        private readonly MessageThreadRepository $threadRepository,
        private readonly LabelResolver           $labelResolver,
        private readonly AttachmentStorageHelper $attachmentStorage,
        private readonly MailBodySanitizer       $sanitizer,
        private readonly StateManager            $stateManager,
        #[Autowire('%kernel.environment%')]
        private readonly string                  $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->configureUserOption();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ('prod' === $this->environment) {
            $io->error('app:test:seed-inline-image must not run in the prod environment.');

            return Command::FAILURE;
        }

        $userEmail = $this->resolveUserEmail($input);
        $user      = $this->userRepository->findOneBy(['email' => $userEmail]);

        if (null === $user) {
            $io->error(sprintf('E2E user "%s" not found — run app:test:seed-user first.', $userEmail));

            return Command::FAILURE;
        }

        $account = $this->account($user);
        $this->removePreviousSeed($account);

        $inboxLabel = $this->labelResolver->systemLabel(LabelRole::Inbox, $account);
        $now        = new DateTimeImmutable();

        $message                 = new Message();
        $message->account        = $account;
        $message->subject        = self::SUBJECT;
        $message->fromName       = 'E2E Sender';
        $message->fromAddress    = 'sender@e2e.test';
        $message->toAddresses    = [['name' => 'E2E Tester', 'address' => (string) $user->email]];
        $message->bodyHtml       = sprintf('<p>This is what I see:</p><p><img src="cid:%s" alt="E2E screenshot"></p>', self::CONTENT_ID);
        $message->bodyText       = 'This is what I see: [E2E screenshot]';
        $message->receivedAt     = $now;
        $message->sentAt         = $now;
        $message->hasAttachments = false;
        $message->flags          = [];
        $message->syncedAt       = $now;
        $message->addLabel($inboxLabel);

        $this->entityManager->persist($message);

        $thread                    = new MessageThread();
        $thread->account           = $account;
        $thread->subject           = self::SUBJECT;
        $thread->normalizedSubject = mb_strtolower(self::SUBJECT);
        $thread->threadingMethod   = ThreadingMethod::SubjectFallback;
        $thread->messageCount      = 1;
        $thread->unreadCount       = 1;
        $thread->category          = MessageCategory::Primary;
        $thread->attachmentCount   = 0;
        $thread->lastMessageAt     = $now;
        $thread->addLabel($inboxLabel);

        $this->entityManager->persist($thread);
        $message->thread = $thread;

        // The message id is part of the storage path, so the row has to exist
        // before the file can be written.
        $this->entityManager->flush();

        $accountId = (int) $account->id;

        $this->stateManager->recordCreated($accountId, JmapObjectType::Email, (string) $message->id);
        $this->stateManager->recordThreadsTouched($accountId, [(int) $thread->id]);

        $bytes = (string) base64_decode(self::PNG, true);

        $part              = new MessagePart();
        $part->message     = $message;
        $part->contentType = 'image/png';
        $part->filename    = self::FILENAME;
        $part->disposition = 'inline';
        $part->contentId   = self::CONTENT_ID;
        $part->size        = strlen($bytes);
        $part->isInline    = true;
        $part->storagePath = $this->attachmentStorage->store($accountId, 0, (int) $message->id, self::FILENAME, $bytes);

        $message->addMessagePart($part);
        $this->entityManager->persist($part);
        $this->entityManager->flush();

        // After the part has an id: sanitize() points the body's cid: image at
        // the part's route, and a part without an id has none.
        $this->sanitizer->sanitize($message);
        $this->entityManager->flush();

        $io->success(sprintf('Seeded 1 thread showing inline image "%s".', self::FILENAME));

        return Command::SUCCESS;
    }

    private function account(object $user): Account
    {
        $account = $this->accountRepository->findOneBy([
            'usr'      => $user,
            'username' => self::SEED_ACCOUNT_USERNAME,
        ]);

        if (null !== $account) {
            return $account;
        }

        // Normally seed-mail has already made this; creating it here only
        // matters when this command runs on its own.
        $account                 = new Account();
        $account->usr            = $user;
        $account->name           = 'E2E Mailbox';
        $account->email          = 'E2E Mailbox';
        $account->username       = self::SEED_ACCOUNT_USERNAME;
        $account->imapHost       = 'imap.e2e.test';
        $account->imapPort       = 993;
        $account->imapEncryption = 'ssl';
        $account->authType       = 'password';
        $account->mailEnabled    = true;

        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    /**
     * Drop only this command's own thread, by subject — the account is shared
     * with seed-mail. Ids recorded as destroyed first, as
     * SeedTestAttachmentCommand::removePreviousSeed() does and for its reasons.
     */
    private function removePreviousSeed(Account $account): void
    {
        $threads = $this->threadRepository->findBy([
            'account' => $account,
            'subject' => self::SUBJECT,
        ]);

        if ([] === $threads) {
            return;
        }

        $accountId = (int) $account->id;
        $threadIds = array_map(
            static fn (MessageThread $thread): int => (int) $thread->id,
            $threads,
        );

        foreach ($this->messageRepository->findIdsForThreads($threadIds) as $messageId) {
            $this->stateManager->recordDestroyed($accountId, JmapObjectType::Email, (string) $messageId);
        }

        foreach ($threads as $thread) {
            $this->stateManager->recordDestroyed($accountId, JmapObjectType::Thread, (string) $thread->id);

            $this->entityManager->remove($thread);
        }

        $this->entityManager->flush();
    }
}

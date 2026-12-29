<?php

declare(strict_types=1);

namespace App\Command\Test;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Enum\Mail\MessageCategory;
use App\Domain\Enum\Mail\ThreadingMethod;
use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\SampleDocuments;
use App\Domain\Helper\SamplePdf;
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
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Seeds one inbox thread carrying a real attachment, for the specs that act on
 * attachment chips.
 *
 * Separate from app:test:seed-mail rather than a fifth entry in its table:
 * that seeder's thread count is asserted on by other specs, so growing it
 * would break them for a reason that has nothing to do with what they test.
 *
 * It does however seed into the *same* account, which is what keeps the two
 * from colliding. seed-mail wipes that account and rebuilds its four threads,
 * so whichever spec file runs second gets the inbox it expects — an extra
 * account would instead leave this thread in the inbox permanently and break
 * every spec that counts rows. This command only ever adds its own thread, and
 * removes a previous copy of it first so re-running is a no-op.
 *
 * The file is written to disk through AttachmentStorageHelper rather than
 * faked, so download and save-to both exercise the real storage path.
 *
 * Refuses to run in prod.
 */
#[AsCommand(
    name: 'app:test:seed-attachment',
    description: 'Seed an inbox thread with a real attachment for the attachment-UI E2E tests',
)]
final class SeedTestAttachmentCommand extends Command
{
    use TargetsTestUser;

    /** Shared with app:test:seed-mail — see the class docblock. */
    private const string SEED_ACCOUNT_USERNAME = 'mailbox@e2e.test';
    private const string SUBJECT = 'E2E Attachment';
    private const string FILENAME = 'e2e-attachment.txt';
    private const string CONTENTS = "Seeded attachment body.\n";

    /** The PDF the viewer specs open. See pdfBytes() for what is in it. */
    private const string PDF_FILENAME = 'e2e-document.pdf';

    /**
     * A PDF that opens only with a password, for the reader's unlock form
     * (#1054). pdf-preview.spec.ts types this password, so the two change
     * together.
     */
    private const string LOCKED_PDF_FILENAME = 'e2e-locked.pdf';
    private const string LOCKED_PDF_PASSWORD = 'e2e-pdf-password';

    /**
     * A PDF that opens without a password and forbids printing and copying
     * (#1195), for "Download unlocked" on a document no password opened.
     */
    private const string RESTRICTED_PDF_FILENAME = 'e2e-restricted.pdf';

    /** The picture and the video the media viewer specs open (#295). */
    private const string IMAGE_FILENAME = 'e2e-photo.png';
    private const string VIDEO_FILENAME = 'e2e-clip.webm';

    /**
     * One of each format the document viewer reads, by name and declared
     * type. document-preview.spec opens them; what is inside each is
     * SampleDocuments' list. The CSV goes out as vnd.ms-excel, which is how
     * Windows labels every CSV, so the spec covers the name deciding too.
     */
    private const array DOCUMENTS = [
        'e2e-report.docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'e2e-budget.xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'e2e-minutes.odt' => 'application/vnd.oasis.opendocument.text',
        'e2e-stock.ods'   => 'application/vnd.oasis.opendocument.spreadsheet',
        'e2e-letter.rtf'  => 'application/rtf',
        'e2e-export.csv'  => 'application/vnd.ms-excel',
        'e2e-deck.pptx'   => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'e2e-deck.odp'    => 'application/vnd.oasis.opendocument.presentation',
        'e2e-files.zip'   => 'application/zip',
        'e2e-site.tar.gz' => 'application/gzip',
        'e2e-photos.rar'  => 'application/vnd.rar',
    ];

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
            $io->error('app:test:seed-attachment must not run in the prod environment.');

            return Command::FAILURE;
        }

        $userEmail = $this->resolveUserEmail($input);
        $user = $this->userRepository->findOneBy(['email' => $userEmail]);

        if (null === $user) {
            $io->error(sprintf('E2E user "%s" not found — run app:test:seed-user first.', $userEmail));

            return Command::FAILURE;
        }

        $account = $this->account($user);
        $this->removePreviousSeed($account);

        $inboxLabel = $this->labelResolver->systemLabel(LabelRole::Inbox, $account);
        $now = new DateTimeImmutable();

        $message = new Message();
        $message->account = $account;
        $message->subject = self::SUBJECT;
        $message->fromName = 'E2E Sender';
        $message->fromAddress = 'sender@e2e.test';
        $message->toAddresses = [['name' => 'E2E Tester', 'address' => (string) $user->email]];
        $message->bodyText = 'Seeded message with one attachment.';
        $message->receivedAt = $now;
        $message->sentAt = $now;
        $message->hasAttachments = true;
        $message->flags = [];
        $message->syncedAt = $now;
        $message->addLabel($inboxLabel);

        $this->entityManager->persist($message);

        $thread = new MessageThread();
        $thread->account = $account;
        $thread->subject = self::SUBJECT;
        $thread->normalizedSubject = mb_strtolower(self::SUBJECT);
        $thread->threadingMethod = ThreadingMethod::SubjectFallback;
        $thread->messageCount = 1;
        $thread->unreadCount = 1;
        $thread->category = MessageCategory::Primary;
        $thread->attachmentCount = 1;
        $thread->lastMessageAt = $now;
        $thread->addLabel($inboxLabel);

        $this->entityManager->persist($thread);
        $message->thread = $thread;

        // The message id is part of the storage path, so the row has to exist
        // before the file can be written.
        $this->entityManager->flush();

        // Ids exist now, which is record()'s precondition — it only persists, so
        // these rows ride out on the flush that stores the part below. One
        // "created" covers the attachment as well: a client answers it by
        // fetching the Email, and by then the part is there.
        $accountId = (int) $account->id;

        $this->stateManager->recordCreated(
            $accountId,
            JmapObjectType::Email,
            (string) $message->id,
        );
        $this->stateManager->recordThreadsTouched($accountId, [(int) $thread->id]);

        $storagePath = $this->attachmentStorage->store(
            (int) $account->id,
            0,
            (int) $message->id,
            self::FILENAME,
            self::CONTENTS,
        );

        $part = new MessagePart();
        $part->message     = $message;
        $part->contentType = 'text/plain';
        $part->filename    = self::FILENAME;
        $part->disposition = 'attachment';
        $part->size        = strlen(self::CONTENTS);
        $part->storagePath = $storagePath;
        $part->isInline    = false;

        $message->addMessagePart($part);

        // A second part: a real PDF, for the reader specs.
        //
        // Built rather than committed as a binary — see SamplePdf, and note
        // that awkward() is the deliberately difficult one: a rotated page with
        // an offset MediaBox, which is what signature placement gets wrong.
        $pdf = SamplePdf::awkward();

        $pdfPath = $this->attachmentStorage->store(
            (int) $account->id,
            0,
            (int) $message->id,
            self::PDF_FILENAME,
            $pdf,
        );

        $pdfPart = new MessagePart();
        $pdfPart->message     = $message;
        $pdfPart->contentType = 'application/pdf';
        $pdfPart->filename    = self::PDF_FILENAME;
        $pdfPart->disposition = 'attachment';
        $pdfPart->size        = strlen($pdf);
        $pdfPart->storagePath = $pdfPath;
        $pdfPart->isInline    = false;

        $message->addMessagePart($pdfPart);
        $this->entityManager->persist($pdfPart);
        $this->entityManager->persist($part);

        $this->addPart($message, self::LOCKED_PDF_FILENAME, 'application/pdf', SamplePdf::locked(self::LOCKED_PDF_PASSWORD));
        $this->addPart($message, self::RESTRICTED_PDF_FILENAME, 'application/pdf', SamplePdf::restricted());
        $this->addPart($message, self::IMAGE_FILENAME, 'image/png', (string) base64_decode(self::PNG, true));

        // Not a playable WebM, and on purpose: the spec for it is about what
        // the viewer does when the browser will not play a file — which is
        // also all a codec-less test Chromium could check of a real one. The
        // route's headers and Range answers are AttachmentVideoRouteTest's.
        $this->addPart($message, self::VIDEO_FILENAME, 'video/webm', 'not really a video');

        foreach (self::DOCUMENTS as $filename => $type) {
            $bytes = match (pathinfo($filename, PATHINFO_EXTENSION)) {
                'docx'  => SampleDocuments::docx(),
                'xlsx'  => SampleDocuments::xlsx(),
                'odt'   => SampleDocuments::odt(),
                'ods'   => SampleDocuments::ods(),
                'rtf'   => SampleDocuments::rtf(),
                'pptx'  => SampleDocuments::pptx(),
                'odp'   => SampleDocuments::odp(),
                'zip'   => SampleDocuments::archive(),
                'gz'    => SampleDocuments::tar(true),
                'rar'   => SampleDocuments::rar5(),
                default => SampleDocuments::csv(),
            };

            $this->addPart($message, $filename, $type, $bytes);
        }

        $this->entityManager->flush();

        $io->success(sprintf('Seeded 1 thread with attachment "%s".', self::FILENAME));

        return Command::SUCCESS;
    }

    /** One more stored attachment on the seeded message; flushed by the caller. */
    private function addPart(Message $message, string $filename, string $contentType, string $bytes): void
    {
        $part = new MessagePart();
        $part->message     = $message;
        $part->contentType = $contentType;
        $part->filename    = $filename;
        $part->disposition = 'attachment';
        $part->size        = strlen($bytes);
        $part->storagePath = $this->attachmentStorage->store(
            (int) $message->account->id,
            0,
            (int) $message->id,
            $filename,
            $bytes,
        );
        $part->isInline    = false;

        $message->addMessagePart($part);
        $this->entityManager->persist($part);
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
        $account = new Account();
        $account->usr = $user;
        $account->name = 'E2E Mailbox';
        $account->email = 'E2E Mailbox';
        $account->username = self::SEED_ACCOUNT_USERNAME;
        $account->imapHost = 'imap.e2e.test';
        $account->imapPort = 993;
        $account->imapEncryption = 'ssl';
        $account->authType = 'password';
        $account->mailEnabled = true;

        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    /**
     * Drop only this command's own thread, by subject. The account is shared
     * with seed-mail, so wiping it wholesale would delete the four threads the
     * mail specs are built on.
     */
    private function removePreviousSeed(Account $account): void
    {
        $threads = $this->threadRepository->findBy([
            'account' => $account,
            'subject' => self::SUBJECT,
        ]);

        if (0 === count($threads)) {
            return;
        }

        $accountId = (int) $account->id;
        $threadIds = array_map(
            static fn (MessageThread $thread): int => (int) $thread->id,
            $threads,
        );

        // Ids read before the delete, as scalars, for both of the reasons
        // SeedTestEmailCommand::wipeThreads() gives: a client that is not told
        // keeps asking for rows that no longer exist, and hydrating the
        // messages to find them out breaks the reseed's own flush.
        $messageIds = $this->messageRepository->findIdsForThreads($threadIds);

        foreach ($messageIds as $messageId) {
            $this->stateManager->recordDestroyed($accountId, JmapObjectType::Email, (string) $messageId);
        }

        foreach ($threads as $thread) {
            $this->stateManager->recordDestroyed($accountId, JmapObjectType::Thread, (string) $thread->id);

            $this->entityManager->remove($thread);
        }

        $this->entityManager->flush();
    }

}

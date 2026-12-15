<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Domain\Helper\AttachmentStorageHelper;
use App\Domain\Helper\EmailReaction;
use App\Domain\Interface\UpgradeTaskInterface;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Repository\Mail\Message\MessageBackfillRepository;
use App\Service\Mail\AttachmentResolver;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Recognises the Gmail reactions that arrived before plMail knew them (#1151).
 *
 * They were stored as mail with an attachment: the fallback text, and the
 * reaction's own part as a chip called "attachment". MessageParser takes that
 * part out now and the message carries its emoji; this does the same for the
 * rows already here — reads the part, marks the message, and removes the part
 * and its file, so the chip goes and the conversation draws the reaction on
 * its message.
 *
 * Read from the stored part rather than from the original: every provider
 * stored the part, and not every one stores the original. A Gmail-API row
 * never had the part (Gmail hands a small one over inline, and the builder
 * kept only invites that way), so it is not found here and stays mail — a
 * new sync of it would mark it.
 *
 * Idempotent: a marked message is not selected again, and a part that is not
 * a valid reaction is left as it was, as the parser leaves it.
 */
final readonly class ReactionBackfillTask implements CountableBackfillTaskInterface, UpgradeTaskInterface
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private MessageBackfillRepository $messages,
        private AttachmentResolver        $attachments,
        private AttachmentStorageHelper   $storage,
        private EntityManagerInterface    $em,
        private LoggerInterface           $logger,
    ) {}

    public function getName(): string
    {
        return 'reactions';
    }

    public function getDescription(): string
    {
        return 'Show Gmail reactions received before this update on the message they react to, instead of as mail with an attachment.';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-15');
    }

    public function isSafeToRunAgain(): bool
    {
        return true;
    }

    /** A table repair walks everything, so it has no window to count within. */
    public function countCandidates(?DateTimeImmutable $since): int
    {
        return $this->messages->countWithReactionPart()
            + count($this->messages->findThreadsWithReactionAndStaleAttachmentCount());
    }

    public function run(SymfonyStyle $io): int
    {
        $recounted = $this->recountThreads();
        $total     = $this->messages->countWithReactionPart();

        if (0 === $total) {
            if ($recounted > 0) {
                $io->success(sprintf('%d conversation(s) no longer say they have an attachment.', $recounted));

                return Command::SUCCESS;
            }

            $io->success('Nothing to do - no stored message carries a reaction part.');

            return Command::SUCCESS;
        }

        $io->progressStart($total);

        $lastId = 0;
        $marked = 0;

        while (true) {
            $batch = $this->messages->findWithReactionPart($lastId, self::BATCH_SIZE);

            if ([] === $batch) {
                break;
            }

            foreach ($batch as $message) {
                $lastId  = (int) $message->id;
                $marked += $this->mark($message) ? 1 : 0;

                $io->progressAdvance();
            }

            $this->em->flush();
            $this->em->clear();
        }

        $io->progressFinish();
        $io->success(sprintf('%d of %d message(s) recognised as reactions.', $marked, $total));

        return Command::SUCCESS;
    }

    /**
     * The conversations an earlier run left saying "Has attachment" (its first
     * version recounted the message and not the conversation). Few: only
     * conversations with a reaction in them, and only those whose count is off.
     */
    private function recountThreads(): int
    {
        $threads = $this->messages->findThreadsWithReactionAndStaleAttachmentCount();

        foreach ($threads as $thread) {
            $thread->attachmentCount = $thread->messages->filter(
                static fn (Message $other): bool => true === $other->hasAttachments,
            )->count();
        }

        $this->em->flush();

        return count($threads);
    }

    private function mark(Message $message): bool
    {
        foreach ($message->messageParts as $part) {
            if (EmailReaction::MIME_TYPE !== strtolower((string) $part->contentType) || true === $part->sealed) {
                continue;
            }

            $emoji = $this->emojiIn($message, $part);

            if (null === $emoji) {
                continue;
            }

            $message->reaction = $emoji;
            $message->removeMessagePart($part);
            $this->em->remove($part);
            $this->storage->delete($part->storagePath);

            // The chip was the reaction's part; whatever else is listed is
            // still an attachment.
            $message->hasAttachments = $message->messageParts->exists(
                static fn (int $key, MessagePart $other): bool => $other->isListed(),
            );

            // And the conversation's count, which the list row's "Has
            // attachment" reads: recounted from its messages, as
            // MessageEraser does, rather than decremented — a count that was
            // already off would otherwise stay off by the same amount.
            if (null !== $message->thread) {
                $message->thread->attachmentCount = $message->thread->messages->filter(
                    static fn (Message $other): bool => true === $other->hasAttachments,
                )->count();
            }

            return true;
        }

        return false;
    }

    private function emojiIn(Message $message, MessagePart $part): ?string
    {
        try {
            $path = $this->attachments->absolutePathFor($part);

            return true === is_file($path) ? EmailReaction::emojiOf((string) file_get_contents($path)) : null;
        } catch (Throwable $e) {
            // One unreadable part is one reaction left as mail; stopping here
            // would leave every later one as mail too.
            $this->logger->warning('Could not read a stored reaction part', [
                'messageId' => $message->id,
                'error'     => $e->getMessage(),
            ]);

            return null;
        }
    }
}

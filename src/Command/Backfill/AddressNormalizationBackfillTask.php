<?php

declare(strict_types=1);

namespace App\Command\Backfill;

use App\Domain\Helper\AddressHelper;
use App\Entity\Mail\Message;
use App\Repository\Mail\Contact\ContactRepository;
use App\Repository\Mail\Message\MessageRepository;
use App\Repository\Mail\Message\MessageBackfillRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Rewrites stored display names and addresses into canonical form.
 *
 * Rows synced before AddressHelper existed kept whatever the backend handed
 * over: a quoted-string display name arrived as `"Doe, John"` from php-imap and
 * from Graph, and the Gmail path split an address list on every comma, so one
 * quoted name could become two "addresses" — the first of them a bare `"Doe`.
 * Those spellings are what the quotes in the message list and in contact names
 * come from.
 *
 * Idempotent: normalising an already-normalised value is the identity.
 *
 * Contact *emails* are reported, not rewritten. Rewriting one can collide with
 * the (usr_id, email) unique constraint, and merging two contacts means picking
 * a winner for frequency, display name and the correspondent flag — a decision
 * this task should not make silently. The counts tell you whether there is
 * anything to merge.
 */
final readonly class AddressNormalizationBackfillTask implements BackfillTaskInterface
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private MessageRepository      $messageRepository,
        private MessageBackfillRepository $messageBackfillRepository,
        private ContactRepository      $contactRepository,
        private EntityManagerInterface $em,
    ) {}

    public function getName(): string
    {
        return 'addresses';
    }

    public function getDescription(): string
    {
        return 'Strip RFC 5322 quoting from stored sender/recipient names and canonicalise addresses';
    }

    public function getAddedOn(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-07-30');
    }

    public function isSafeToRunAgain(): bool
    {
        return true;
    }

    public function run(SymfonyStyle $io): int
    {
        $this->normalizeMessages($io);
        $this->normalizeContacts($io);

        return 0;
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function normalizeMessages(SymfonyStyle $io): void
    {
        $afterId = 0;
        $seen    = 0;
        $changed = 0;

        while (true) {
            $ids = $this->messageBackfillRepository->findIdsAfter($afterId, self::BATCH_SIZE);

            if (0 === count($ids)) {
                break;
            }

            foreach ($this->messageRepository->findByIds($ids) as $message) {
                if (true === $this->normalizeMessage($message)) {
                    $changed++;
                }
            }

            $seen   += count($ids);
            $afterId = $ids[count($ids) - 1];

            $this->em->flush();
            $this->em->clear();

            $io->writeln(sprintf('  … %d messages scanned, %d rewritten', $seen, $changed));
        }

        $io->success(sprintf('%d messages scanned, %d rewritten.', $seen, $changed));
    }

    private function normalizeMessage(Message $message): bool
    {
        $changed = false;

        // A null stays null: it means "no such header", which is not the same
        // claim as an empty string, and rewriting it would dirty every row.
        if (null !== $message->fromName) {
            $fromName = AddressHelper::name($message->fromName);

            if ($fromName !== $message->fromName) {
                $message->fromName = $fromName;
                $changed = true;
            }
        }

        if (null !== $message->fromAddress) {
            $fromAddress = AddressHelper::email($message->fromAddress);

            if ($fromAddress !== $message->fromAddress) {
                $message->fromAddress = $fromAddress;
                $changed = true;
            }
        }

        // Each pair is a recipient list and the write that puts it back. The
        // three lists are plain properties, so there is no setter to reference
        // and a closure carries the assignment instead.
        $groups = [
            [$message->toAddresses, static fn (array $addresses): array => $message->toAddresses = $addresses],
            [$message->ccAddresses, static fn (array $addresses): array => $message->ccAddresses = $addresses],
            [$message->bccAddresses, static fn (array $addresses): array => $message->bccAddresses = $addresses],
        ];

        foreach ($groups as [$group, $setter]) {
            if (null === $group || 0 === count($group)) {
                continue;
            }

            $normalized = $this->normalizeGroup($group);

            if ($normalized !== $group) {
                $setter($normalized);
                $changed = true;
            }
        }

        return $changed;
    }

    /**
     * @param array<array{name?: string|null, address?: string|null}> $group
     *
     * @return list<array{name: string, address: string}>
     */
    private function normalizeGroup(array $group): array
    {
        $normalized = [];

        foreach ($group as $entry) {
            $address = AddressHelper::email($entry['address'] ?? null);

            // A fragment left behind by the old comma split ("Doe) is not an
            // address and never was — dropping it is the whole point.
            if (false === AddressHelper::isValidEmail($address)) {
                continue;
            }

            $normalized[] = [
                'name'    => AddressHelper::name($entry['name'] ?? null),
                'address' => $address,
            ];
        }

        return $normalized;
    }

    private function normalizeContacts(SymfonyStyle $io): void
    {
        $afterId  = 0;
        $seen     = 0;
        $changed  = 0;
        $suspect  = [];

        while (true) {
            $ids = $this->contactRepository->findIdsAfter($afterId, self::BATCH_SIZE);

            if (0 === count($ids)) {
                break;
            }

            foreach ($this->contactRepository->findByIds($ids) as $contact) {
                $name = AddressHelper::name($contact->displayName);

                if ($name !== ($contact->displayName ?? '')) {
                    $contact->displayName = '' !== $name ? $name : null;
                    $changed++;
                }

                $email = (string) $contact->email;

                if (false === AddressHelper::isValidEmail($email) || $email !== AddressHelper::email($email)) {
                    $suspect[] = $email;
                }
            }

            $seen   += count($ids);
            $afterId = $ids[count($ids) - 1];

            $this->em->flush();
            $this->em->clear();

            $io->writeln(sprintf('  … %d contacts scanned, %d names rewritten', $seen, $changed));
        }

        $io->success(sprintf('%d contacts scanned, %d display names rewritten.', $seen, $changed));

        if (0 === count($suspect)) {
            return;
        }

        $io->warning(sprintf(
            '%d contact(s) have an email that is not a canonical valid address. They are left alone: '
            . 'rewriting one can collide with the (usr_id, email) unique constraint, so removing or '
            . 'merging them is a call to make by hand.',
            count($suspect),
        ));
        $io->listing(array_slice($suspect, 0, 20));
    }
}

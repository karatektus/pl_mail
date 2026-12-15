<?php

declare(strict_types=1);

namespace App\Infrastructure\Messaging\Message;

/**
 * Outgoing IMAP state propagation for messages on plain-IMAP accounts.
 *
 * $copies names each server copy the job is for, with the address it had when
 * the job was queued: [message id, folder id, UID]. Taken then because that is
 * the only moment it is known to be true — a move gives the copy a new
 * address, which ApplyImapFlagsHandler writes back once the server has said
 * it. A flag change names every copy the server keeps of each email (IMAP
 * keeps flags per copy, #415); a move, a copy or a delete names the one copy
 * it acts on.
 *
 * $destinationPath is set for 'move' and 'copy', resolved by the caller.
 * 'archive', 'trash' and 'restore' resolve their destination inside the
 * handler.
 */
readonly class ApplyImapFlagsMessage
{
    /**
     * @param list<array{int,int,int}> $copies [messageId, mailboxId, UID] for each copy
     */
    public function __construct(
        public string  $action,
        public array   $copies,
        public ?string $destinationPath = null,
    ) {}

    /**
     * Every copy this job is for, grouped by folder.
     *
     * @return array<int, list<array{int,int}>> mailboxId => [messageId, UID]
     */
    public function addressesByMailbox(): array
    {
        $byMailbox = [];

        foreach ($this->copies as [$messageId, $mailboxId, $uid]) {
            $byMailbox[$mailboxId][] = [$messageId, $uid];
        }

        return $byMailbox;
    }

    /**
     * A job queued before #434 named its copies differently: one per message
     * in $messageIds (message id => folder id) with the UID in $sourceUids,
     * and $copies only for flag changes. Read into today's shape, so the jobs
     * waiting on the transport across an upgrade still run. A copy queued
     * without its UID — older still — is left out: nothing says where it was.
     *
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $copies = is_array($data['copies'] ?? null) ? $data['copies'] : [];

        if ([] === $copies && is_array($data['messageIds'] ?? null)) {
            $uids = is_array($data['sourceUids'] ?? null) ? $data['sourceUids'] : [];

            foreach ($data['messageIds'] as $messageId => $mailboxId) {
                $uid = $uids[$messageId] ?? null;

                if (is_int($uid) && 0 < $uid) {
                    $copies[] = [(int) $messageId, (int) $mailboxId, $uid];
                }
            }
        }

        /** @var list<array{int,int,int}> $copies */
        $this->copies          = array_values($copies);
        $this->action          = (string) ($data['action'] ?? '');
        $this->destinationPath = is_string($data['destinationPath'] ?? null) ? $data['destinationPath'] : null;
    }
}

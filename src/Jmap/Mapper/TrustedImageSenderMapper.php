<?php

declare(strict_types=1);

namespace App\Jmap\Mapper;

use App\Entity\Mail\SenderException;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Repository\Mail\SenderException\SenderExceptionRepository;

/**
 * A trusted image sender as a JMAP object (pl_mail_android#57): `{id, address,
 * kind}`, where `address` is the entry as stored — an address, a pattern with a
 * `*` in its local part, or `*@domain` — and `kind` says which, so a client
 * matches a sender the way SenderExceptionRepository::findTrustedAmong()
 * does without parsing the entry.
 */
final readonly class TrustedImageSenderMapper
{
    public function __construct(private SenderExceptionRepository $repository)
    {
    }

    /**
     * @return array{id: string, address: string, kind: string}
     */
    public function toJmap(SenderException $entry): array
    {
        return [
            'id'      => (string) $entry->id,
            'address' => $entry->address,
            'kind'    => $entry->isDomain ? 'domain' : ($entry->isPattern ? 'pattern' : 'address'),
        ];
    }

    /**
     * @return list<array{id: string, address: string, kind: string}>
     */
    public function all(User $user): array
    {
        return array_map($this->toJmap(...), $this->repository->findForUser($user, SenderExceptionPurpose::Images));
    }

    /**
     * A hash of the list, as NotificationSettingsMapper::state() is: the list
     * is the user's, the change log is per mail account, so there is no
     * sequence to read a state from. A client that finds it moved reads the
     * list again.
     */
    public function state(User $user): string
    {
        return substr(hash('xxh128', json_encode($this->all($user), JSON_THROW_ON_ERROR)), 0, 16);
    }
}

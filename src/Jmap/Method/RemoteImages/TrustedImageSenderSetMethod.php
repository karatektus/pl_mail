<?php

declare(strict_types=1);

namespace App\Jmap\Method\RemoteImages;

use App\Entity\Mail\SenderException;
use App\Entity\Mail\SenderExceptionPurpose;
use App\Entity\User\User;
use App\Jmap\Mapper\TrustedImageSenderMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Mail\SenderException\SenderExceptionRepository;

/**
 * "TrustedImageSender/set" (pl_mail_android#57): trust a sender, a pattern or a
 * domain, and stop trusting one, through the same repository as the web's
 * reader and settings card.
 *
 *   create   {"address": …}   read as the settings card reads what is typed:
 *                             an address, `a*@x.org`, or a domain in any of
 *                             `*@x.org`, `@x.org`, `x.org`. Trusting what is
 *                             already trusted answers with the entry there.
 *   destroy  [id, …]          one entry each, as the settings card removes it.
 *   distrust [address, …]     plMail's: the reader's "Stop showing" for a
 *                             sender — every entry trusting it goes, its own,
 *                             its domain's and the patterns matching it, and
 *                             their ids are in `destroyed`.
 *
 * Nothing to update: an entry is its address.
 */
final class TrustedImageSenderSetMethod implements JmapMethod
{
    public function __construct(
        private readonly SenderExceptionRepository $repository,
        private readonly TrustedImageSenderMapper $mapper,
    ) {
    }

    public function name(): string
    {
        return 'TrustedImageSender/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        if (true === array_key_exists('accountId', $arguments) && null !== $arguments['accountId']) {
            throw new MethodException(
                'invalidArguments',
                'Trusted image senders are per user, not per account; "accountId" is not accepted.',
            );
        }

        $user      = $context->user;
        $oldState  = $this->mapper->state($user);
        $ifInState = $arguments['ifInState'] ?? null;

        if (null !== $ifInState && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The trusted senders have changed since ifInState was issued.');
        }

        foreach (['create', 'destroy', 'distrust'] as $argument) {
            if (null !== ($arguments[$argument] ?? null) && false === is_array($arguments[$argument])) {
                throw new MethodException('invalidArguments', sprintf('"%s" must be %s.', $argument, 'create' === $argument ? 'an object' : 'an array'));
            }
        }

        $created      = [];
        $notCreated   = [];
        $destroyed    = [];
        $notDestroyed = [];

        foreach ($arguments['create'] ?? [] as $creationId => $properties) {
            $creationId = (string) $creationId;
            $input      = is_array($properties) ? ($properties['address'] ?? null) : null;
            $entry      = is_string($input) ? SenderException::entryFor($input) : null;

            if (null === $entry || array_diff(array_keys((array) $properties), ['address', 'kind']) !== []) {
                $notCreated[$creationId] = [
                    'type'        => 'invalidProperties',
                    'description' => sprintf(
                        '"%s" is neither an email address, a pattern like news*@example.org, nor a domain.',
                        is_string($input) ? $input : json_encode($input),
                    ),
                    'properties'  => ['address'],
                ];
                continue;
            }

            $this->repository->add($user, SenderExceptionPurpose::Images, $entry);

            foreach ($this->repository->findForUser($user, SenderExceptionPurpose::Images) as $stored) {
                if ($stored->address === $entry) {
                    $created[$creationId] = $this->mapper->toJmap($stored);
                    $context->recordCreatedId($creationId, (string) $stored->id);
                }
            }
        }

        $before = $this->idsByAddress($user);

        foreach ($arguments['destroy'] ?? [] as $id) {
            $id = $context->resolveId((string) $id) ?? (string) $id;

            if (false === in_array($id, $before, true)) {
                $notDestroyed[$id] = ['type' => 'notFound', 'description' => 'No such trusted sender.'];
                continue;
            }

            $this->repository->removeEntry($user, SenderExceptionPurpose::Images, (int) $id);
            $destroyed[] = $id;
        }

        foreach ($arguments['distrust'] ?? [] as $address) {
            if (false === is_string($address)) {
                throw new MethodException('invalidArguments', '"distrust" must be a list of addresses.');
            }

            $this->repository->distrust($user, SenderExceptionPurpose::Images, $address);
        }

        if ([] !== ($arguments['distrust'] ?? [])) {
            $after     = $this->idsByAddress($user);
            $destroyed = array_values(array_unique([...$destroyed, ...array_diff($before, $after)]));
        }

        return [
            'oldState'     => $oldState,
            'newState'     => $this->mapper->state($user),
            'created'      => [] === $created ? new \stdClass() : $created,
            'notCreated'   => [] === $notCreated ? new \stdClass() : $notCreated,
            'updated'      => new \stdClass(),
            'notUpdated'   => $this->refuseUpdates($arguments['update'] ?? null),
            'destroyed'    => $destroyed,
            'notDestroyed' => [] === $notDestroyed ? new \stdClass() : $notDestroyed,
        ];
    }

    /**
     * @return array<string, string> entry => id
     */
    private function idsByAddress(User $user): array
    {
        $ids = [];

        foreach ($this->repository->findForUser($user, SenderExceptionPurpose::Images) as $entry) {
            $ids[$entry->address] = (string) $entry->id;
        }

        return $ids;
    }

    private function refuseUpdates(mixed $update): object|array
    {
        if (false === is_array($update) || [] === $update) {
            return new \stdClass();
        }

        $refused = [];

        foreach (array_keys($update) as $id) {
            $refused[(string) $id] = [
                'type'        => 'invalidPatch',
                'description' => 'A trusted sender is its address; destroy it and create the new one.',
            ];
        }

        return $refused;
    }
}

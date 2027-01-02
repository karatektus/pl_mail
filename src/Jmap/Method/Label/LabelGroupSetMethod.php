<?php

declare(strict_types=1);

namespace App\Jmap\Method\Label;

use App\Domain\Enum\Mail\LabelColor;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Mapper\LabelGroupMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Service\Label\LabelGroups;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "LabelGroup/set" — plMail extension, `urn:plmail:params:jmap:labelgroups`.
 *
 * Update only, and only the reader's own look for a row: `myColor` (a label
 * colour, or null for the labels' own) and `isHidden`, as the row dialog on
 * the web sets them (User::labelRow()). A row is not made or destroyed: it is
 * the labels with its path, which are made, renamed and deleted as Mailboxes.
 */
final class LabelGroupSetMethod implements JmapMethod
{
    private const array SETTABLE = ['myColor', 'isHidden'];

    public function __construct(
        private readonly AccountResolver        $accountResolver,
        private readonly LabelGroupMapper       $mapper,
        private readonly LabelGroups            $groups,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function name(): string
    {
        return 'LabelGroup/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Read);
        $user    = $context->user;

        $oldState = $this->mapper->state($this->mapper->all($user));

        if (null !== ($arguments['ifInState'] ?? null) && $arguments['ifInState'] !== $oldState) {
            throw new MethodException('stateMismatch', 'The rows have changed since that state.');
        }

        $notCreated = [];

        foreach (array_keys(is_array($arguments['create'] ?? null) ? $arguments['create'] : []) as $id) {
            $notCreated[(string) $id] = ['type' => 'forbidden', 'description' => 'A row is the labels with its path; make a Mailbox instead.'];
        }

        $notDestroyed = [];

        foreach (is_array($arguments['destroy'] ?? null) ? $arguments['destroy'] : [] as $id) {
            $notDestroyed[(string) $id] = ['type' => 'forbidden', 'description' => 'A row is the labels with its path; destroy its Mailboxes instead.'];
        }

        $updated = $notUpdated = [];

        foreach (is_array($arguments['update'] ?? null) ? $arguments['update'] : [] as $id => $patch) {
            $id  = (string) $id;
            $row = $this->mapper->row($user, $id);

            if (null === $row) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => 'No such LabelGroup.'];

                continue;
            }

            $error = $this->invalid($patch);

            if (null !== $error) {
                $notUpdated[$id] = ['type' => 'invalidProperties', 'description' => $error];

                continue;
            }

            /** @var array{myColor?: ?string, isHidden?: bool} $patch */
            $look = $user->labelRow($row->pathKey);

            $user->setLabelRow(
                $row->pathKey,
                array_key_exists('myColor', $patch) ? $patch['myColor'] : $look['color'],
                $patch['isHidden'] ?? $look['hidden'],
            );

            $updated[$id] = null;
        }

        if ([] !== $updated) {
            $this->em->flush();
            $this->groups->reset();
        }

        return [
            'accountId'    => (string) $account->id,
            'oldState'     => $oldState,
            'newState'     => $this->mapper->state($this->mapper->all($user)),
            'created'      => new \stdClass(),
            'notCreated'   => $this->object($notCreated),
            'updated'      => $this->object($updated),
            'notUpdated'   => $this->object($notUpdated),
            'destroyed'    => [],
            'notDestroyed' => $this->object($notDestroyed),
        ];
    }

    private function invalid(mixed $patch): ?string
    {
        if (false === is_array($patch)) {
            return 'Each update must be an object.';
        }

        $unknown = array_diff(array_keys($patch), self::SETTABLE);

        if ([] !== $unknown) {
            return sprintf('Not settable: %s. Settable: %s.', implode(', ', $unknown), implode(', ', self::SETTABLE));
        }

        if (array_key_exists('myColor', $patch) && null !== $patch['myColor'] && null === LabelColor::tryFrom((string) $patch['myColor'])) {
            return sprintf('"myColor" must be null or one of: %s.', implode(', ', array_map(static fn (LabelColor $color): string => $color->value, LabelColor::cases())));
        }

        if (array_key_exists('isHidden', $patch) && false === is_bool($patch['isHidden'])) {
            return '"isHidden" must be true or false.';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>|\stdClass
     */
    private function object(array $map): array|\stdClass
    {
        return [] === $map ? new \stdClass() : $map;
    }
}

<?php

declare(strict_types=1);

namespace App\Jmap\Method\Settings;

use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Service\Calendar\FloatingEventAnchor;
use App\Service\Settings\Catalogue\SettingsCatalogue;
use Doctrine\ORM\EntityManagerInterface;

/**
 * UserSettings/set (#1030): `update: {"<setting id>": {"value": …}}`.
 *
 * Each setting stands on its own, as each row of the web's cards saves on its
 * own: a refused value is that setting's notUpdated, with a sentence in the
 * person's language for the row, and the others are still written.
 * `updated` carries the stored value where the server changed what was sent
 * (a trimmed name).
 */
final class UserSettingsSetMethod implements JmapMethod
{
    public function __construct(
        private readonly SettingsCatalogue $catalogue,
        private readonly FloatingEventAnchor $floating,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function name(): string
    {
        return 'UserSettings/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        if (true === array_key_exists('accountId', $arguments) && null !== $arguments['accountId']) {
            throw new MethodException('invalidArguments', 'UserSettings are per user, not per account; "accountId" is not accepted.');
        }

        $user     = $context->user;
        $oldState = $this->catalogue->state($user);
        $ifInState = $arguments['ifInState'] ?? null;

        if (null !== $ifInState && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The settings have changed since ifInState was issued.');
        }

        $update = $arguments['update'] ?? [];

        if (false === is_array($update) || ([] !== $update && true === array_is_list($update))) {
            throw new MethodException('invalidArguments', '"update" must be an object of setting ids.');
        }

        $updated    = [];
        $notUpdated = [];

        foreach ($update as $id => $patch) {
            $id      = (string) $id;
            $setting = $this->catalogue->find($id);

            if (null === $setting) {
                $notUpdated[$id] = ['type' => 'notFound', 'description' => sprintf('There is no setting "%s".', $id)];
                continue;
            }

            if (false === is_array($patch) || false === array_key_exists('value', $patch) || [] !== array_diff(array_keys($patch), ['value'])) {
                $notUpdated[$id] = ['type' => 'invalidProperties', 'properties' => ['value'], 'description' => 'Only "value" can be set.'];
                continue;
            }

            $refusal = $this->catalogue->refusal($user, $setting, $patch['value']);

            if (null !== $refusal) {
                $notUpdated[$id] = ['type' => 'invalidProperties', 'properties' => ['value'], 'description' => $refusal];
                continue;
            }

            $this->catalogue->write($user, $setting, $patch['value']);
            $stored = $this->catalogue->read($user, $setting);

            $updated[$id] = $stored === $patch['value'] ? null : ['value' => $stored];
        }

        // An event with a time and no zone keeps its hour on the new clock.
        $this->floating->follow($user);

        $this->entityManager->flush();

        return [
            'oldState'     => $oldState,
            'newState'     => $this->catalogue->state($user),
            'created'      => new \stdClass(),
            'notCreated'   => $this->refuse($arguments['create'] ?? null, 'Settings are not created; update one by its id.'),
            'updated'      => [] === $updated ? new \stdClass() : $updated,
            'notUpdated'   => [] === $notUpdated ? new \stdClass() : $notUpdated,
            'destroyed'    => [],
            'notDestroyed' => $this->refuse($arguments['destroy'] ?? null, 'Settings cannot be destroyed; set one back to its default.'),
        ];
    }

    /**
     * @return array<string, array{type: string, description: string}>|\stdClass
     */
    private function refuse(mixed $ids, string $description): array|\stdClass
    {
        if (false === is_array($ids) || [] === $ids) {
            return new \stdClass();
        }

        $refused = [];

        foreach (array_keys(true === array_is_list($ids) ? array_flip(array_map('strval', $ids)) : $ids) as $id) {
            $refused[(string) $id] = ['type' => 'forbidden', 'description' => $description];
        }

        return $refused;
    }
}

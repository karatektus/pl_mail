<?php

declare(strict_types=1);

namespace App\Jmap\Method\Settings;

use App\Jmap\Mapper\PreferencesMapper;
use App\Service\Calendar\FloatingEventAnchor;
use App\Service\Mail\CategorySortingSettings;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Preferences/set" — plMail extension, `urn:plmail:params:jmap:preferences`
 * (#1119).
 *
 * Update only: there is one object per user, id "singleton", and it cannot be
 * created or destroyed. A patch is checked whole before anything is written,
 * so one refused property leaves the rest of that patch unapplied as well.
 */
final class PreferencesSetMethod implements JmapMethod
{
    public function __construct(
        private readonly PreferencesMapper $mapper,
        private readonly FloatingEventAnchor $floating,
        private readonly EntityManagerInterface $entityManager,
        private readonly CategorySortingSettings $sorting,
    ) {
    }

    public function name(): string
    {
        return 'Preferences/set';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        if (true === array_key_exists('accountId', $arguments) && null !== $arguments['accountId']) {
            throw new MethodException(
                'invalidArguments',
                'Preferences are per user, not per account; "accountId" is not accepted.',
            );
        }

        $user      = $context->user;
        $sortingBefore = null;
        $oldState  = $this->mapper->state($user);
        $ifInState = $arguments['ifInState'] ?? null;

        if (null !== $ifInState && $ifInState !== $oldState) {
            throw new MethodException('stateMismatch', 'The preferences have changed since ifInState was issued.');
        }

        $updated    = [];
        $notUpdated = [];
        $update     = $arguments['update'] ?? null;

        if (null !== $update && false === is_array($update)) {
            throw new MethodException('invalidArguments', '"update" must be an object.');
        }

        foreach ($update ?? [] as $id => $patch) {
            $id = (string) $id;

            if (PreferencesMapper::SINGLETON_ID !== $id) {
                $notUpdated[$id] = [
                    'type'        => 'notFound',
                    'description' => sprintf('Preferences has one object, id "%s".', PreferencesMapper::SINGLETON_ID),
                ];
                continue;
            }

            if (false === is_array($patch)) {
                $notUpdated[$id] = ['type' => 'invalidPatch', 'description' => 'Each update must be an object.'];
                continue;
            }

            try {
                $this->mapper->validate($patch);
            } catch (MethodException $exception) {
                $notUpdated[$id] = $exception->toError();
                continue;
            }

            $sortingBefore = $this->sorting->before($user);
            $this->mapper->apply($user, $patch);

            // What the server changed (RFC 8620 §5.3): trimmed names and an
            // emptied optional field read back differently from what was sent.
            $stored  = $this->mapper->toJmap($user);
            $changed = [];

            foreach ($patch as $property => $value) {
                $now = $stored[$property] ?? null;

                // An object patch (assistantFeatures) names only the keys it
                // changes; the rest of the stored object was not sent.
                if (is_array($value) && is_array($now)) {
                    $now = array_intersect_key($now, $value);
                }

                if ('id' !== $property && $now !== $value) {
                    $changed[$property] = $now;
                }
            }

            $updated[$id] = [] === $changed ? null : $changed;
        }

        // An event with a time and no zone keeps its hour on the new clock.
        $this->floating->follow($user);

        $this->entityManager->flush();

        // A new sorting source or precedence re-files the mailbox, as the
        // sorting card does (#1124); after the flush, for the worker.
        if (null !== $sortingBefore) {
            $this->sorting->afterFlush($user, $sortingBefore);
        }

        return [
            'oldState'     => $oldState,
            'newState'     => $this->mapper->state($user),
            'created'      => new \stdClass(),
            'notCreated'   => $this->refuse($arguments['create'] ?? null, 'create', 'A user has exactly one Preferences; update "singleton" instead.'),
            'updated'      => [] === $updated ? new \stdClass() : $updated,
            'notUpdated'   => [] === $notUpdated ? new \stdClass() : $notUpdated,
            'destroyed'    => [],
            'notDestroyed' => $this->refuse($arguments['destroy'] ?? null, 'destroy', 'Preferences cannot be destroyed; update "singleton" instead.'),
        ];
    }

    private function refuse(mixed $ids, string $argument, string $description): \stdClass|array
    {
        if (null === $ids) {
            return new \stdClass();
        }

        if (false === is_array($ids)) {
            throw new MethodException('invalidArguments', sprintf('"%s" has the wrong shape.', $argument));
        }

        $refused = [];

        foreach ('create' === $argument ? array_keys($ids) : $ids as $id) {
            $refused[(string) $id] = ['type' => 'singleton', 'description' => $description];
        }

        return [] === $refused ? new \stdClass() : $refused;
    }
}

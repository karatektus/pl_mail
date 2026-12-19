<?php

declare(strict_types=1);

namespace App\Jmap\Method\Settings;

use App\Jmap\Mapper\PreferencesMapper;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;

/**
 * "Preferences/get" — plMail extension, `urn:plmail:params:jmap:preferences`
 * (#1119).
 *
 * The rest of Settings for the apps: profile, reading, list, sidebar, pins,
 * notification content, encryption and Libravatar, as PreferencesMapper
 * names them. A singleton with no accountId, like NotificationSettings/get:
 * the choices belong to the person, not to one of their mail accounts.
 */
final class PreferencesGetMethod implements JmapMethod
{
    public function __construct(
        private readonly PreferencesMapper $mapper,
    ) {
    }

    public function name(): string
    {
        return 'Preferences/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        if (true === array_key_exists('accountId', $arguments) && null !== $arguments['accountId']) {
            throw new MethodException(
                'invalidArguments',
                'Preferences are per user, not per account; "accountId" is not accepted.',
            );
        }

        $object     = $this->mapper->toJmap($context->user);
        $properties = $arguments['properties'] ?? null;

        if (null !== $properties) {
            if (false === is_array($properties)) {
                throw new MethodException('invalidArguments', '"properties" must be an array or null.');
            }

            foreach ($properties as $property) {
                // Named rather than dropped, as Appearance/get does.
                if ('id' !== $property && false === in_array($property, PreferencesMapper::PROPERTIES, true)) {
                    throw new MethodException('invalidArguments', sprintf(
                        '"%s" is not a Preferences property. Use one of: %s.',
                        is_scalar($property) ? (string) $property : gettype($property),
                        implode(', ', PreferencesMapper::PROPERTIES),
                    ));
                }
            }

            $object = array_intersect_key($object, array_flip([...array_map('strval', $properties), 'id']));
        }

        $ids = $arguments['ids'] ?? null;

        if (null !== $ids && false === is_array($ids)) {
            throw new MethodException('invalidArguments', '"ids" must be an array or null.');
        }

        $list     = [];
        $notFound = [];

        foreach ($ids ?? [PreferencesMapper::SINGLETON_ID] as $id) {
            $id = $context->resolveId((string) $id) ?? (string) $id;

            if (PreferencesMapper::SINGLETON_ID === $id) {
                $list[] = $object;
                continue;
            }

            $notFound[] = $id;
        }

        return [
            'state'    => $this->mapper->state($context->user),
            'list'     => $list,
            'notFound' => $notFound,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Jmap\Method\Integration;

use App\Controller\Integration\FilePickerController;
use App\Domain\Enum\Integration\Capability as IntegrationCapability;
use App\Entity\Integration\Integration;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Integration\Integration\IntegrationRepository;

/**
 * "Integration/get" (`urn:plmail:params:jmap:integrations`): the connections an
 * attachment can be saved to, as the web reader's "Save to…" lists them
 * (pl_mail_android#24).
 *
 * Exactly the web's list — active, and able to take an upload — for every
 * provider at once: a Paperless-ngx archive, a Nextcloud or WebDAV store, a
 * photo library. Nothing provider-specific reaches the client. `acceptedTypes`
 * carries the one rule that varies, the web's acceptsMime(): a photo library
 * takes images and videos, so a client does not offer a PDF to it; null is
 * "anything".
 *
 * Per user, like the connections themselves; `accountId` is not accepted. No
 * credentials, hosts or tokens leave the server: a client names a connection
 * by id and Integration/upload does the rest there.
 */
final class IntegrationGetMethod implements JmapMethod
{
    public function __construct(private readonly IntegrationRepository $integrations)
    {
    }

    public function name(): string
    {
        return 'Integration/get';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        if (true === array_key_exists('accountId', $arguments) && null !== $arguments['accountId']) {
            throw new MethodException(
                'invalidArguments',
                'Integrations are per user, not per account; "accountId" is not accepted.',
            );
        }

        $ids = $arguments['ids'] ?? null;

        if (null !== $ids && false === is_array($ids)) {
            throw new MethodException('invalidArguments', '"ids" must be an array or null.');
        }

        $byId = [];

        foreach ($this->integrations->findSupportingForUser($context->user, IntegrationCapability::Upload) as $integration) {
            $byId[(string) $integration->id] = self::toJmap($integration);
        }

        if (null === $ids) {
            return ['state' => self::state($byId), 'list' => array_values($byId), 'notFound' => []];
        }

        $list     = [];
        $notFound = [];

        foreach ($ids as $id) {
            $id = (string) $id;

            if (true === isset($byId[$id])) {
                $list[] = $byId[$id];
            } else {
                $notFound[] = $id;
            }
        }

        return ['state' => self::state($byId), 'list' => $list, 'notFound' => $notFound];
    }

    /** @return array<string,mixed> */
    public static function toJmap(Integration $integration): array
    {
        $provider = $integration->provider;

        return [
            'id'                 => (string) $integration->id,
            'name'               => $integration->name,
            'provider'           => $provider->value,
            'providerName'       => $provider->label(),
            // What a destination is on this service: a folder, an album, a tag.
            'destinationKind'    => $provider->destinationKind()->value,
            'acceptedTypes'      => true === $provider->isMediaLibrary() ? ['image/*', 'video/*'] : null,
            'defaultDestination' => self::destination($integration->getSetting(FilePickerController::UPLOAD_FOLDER_SETTING)),
            'lastDestination'    => self::destination($integration->getSetting(FilePickerController::LAST_DESTINATION_SETTING)),
            'isHealthy'          => $integration->isHealthy(),
            'lastError'          => $integration->lastError,
        ];
    }

    private static function destination(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** @param array<string,array<string,mixed>> $byId */
    private static function state(array $byId): string
    {
        return substr(hash('sha256', (string) json_encode($byId)), 0, 16);
    }
}

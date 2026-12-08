<?php

declare(strict_types=1);

namespace App\Jmap\Method\Integration;

use App\Controller\Integration\FilePickerController;
use App\Domain\Enum\Integration\Capability as IntegrationCapability;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Integration\Integration;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Security\Policy\RequiresFeature;

/**
 * "Integration/get" (`urn:plmail:params:jmap:integrations`): the connections an
 * attachment can be saved to, as the web reader's "Save to…" lists them
 * (pl_mail_android#24), and those a file can be attached from, as the web
 * composer's picker lists them (pl_mail_android#176).
 *
 * Exactly the web's lists — active, and able to take an upload or to hand a
 * file over, as `canUpload` and `canAttach` say — for every provider at once: a Paperless-ngx archive, a Nextcloud or WebDAV store, a
 * photo library. Nothing provider-specific reaches the client. `acceptedTypes`
 * carries the one rule that varies, the web's acceptsMime(): a photo library
 * takes images and videos, so a client does not offer a PDF to it; null is
 * "anything".
 *
 * Per user, like the connections themselves; `accountId` is not accepted. No
 * credentials, hosts or tokens leave the server: a client names a connection
 * by id and Integration/upload does the rest there.
 */
#[RequiresFeature(PolicyKey::Integrations)]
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

        foreach ($this->integrations->findActiveForUser($context->user) as $integration) {
            if (true === self::canUpload($integration) || true === self::canAttach($integration)) {
                $byId[(string) $integration->id] = self::toJmap($integration);
            }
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
            'canUpload'          => self::canUpload($integration),
            'canAttach'          => self::canAttach($integration),
            // Previews through the session's `thumbnailUrl` (#943), and a
            // photo library the picker draws as a grid rather than a list,
            // as the web's picker does.
            'canThumbnail'       => $integration->supports(IntegrationCapability::Thumbnail),
            'isMediaLibrary'     => $provider->isMediaLibrary(),
        ];
    }

    /** Offered by the reader's "Save to…": Integration/upload accepts it. */
    public static function canUpload(Integration $integration): bool
    {
        return $integration->supports(IntegrationCapability::Upload);
    }

    /** Offered by the composer's picker: Integration/browse and /fetch accept it. */
    public static function canAttach(Integration $integration): bool
    {
        return $integration->supports(IntegrationCapability::Browse)
            && $integration->supports(IntegrationCapability::Download);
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

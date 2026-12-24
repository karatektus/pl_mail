<?php

declare(strict_types=1);

namespace App\Jmap\Method\Integration;

use App\Domain\DTO\Integration\Entry;
use App\Domain\DTO\Integration\TimelineBucket;
use App\Domain\Enum\Policy\PolicyKey;
use App\Entity\Integration\Integration;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Integration\IntegrationFilePicker;

/**
 * "Integration/browse" (`urn:plmail:params:jmap:integrations`): one folder of a
 * connection, or one search in it, for a client's "Attach from…" picker
 * (pl_mail_android#176).
 *
 *   integrationId  a connection from Integration/get with `canAttach`
 *   folderId       optional: a folder's `id` from an earlier answer; absent
 *                  is the connection's root
 *   cursor         optional: the previous answer's `nextCursor`
 *   query          optional: search within the folder, where `canSearch`
 *
 * A file's preview is at the session capability's `thumbnailUrl`, where the
 * connection has `canThumbnail` (#943).
 *
 * The web picker's IntegrationFilePicker::browse(), the same call: the listing
 * comes from the server's driver, so every provider the web can attach from is
 * browsable here, and no credential or host reaches the client. Entries carry
 * opaque ids; a file's goes to Integration/fetch.
 *
 * A service that cannot be reached is a `serverFail` with its own reason, and
 * the connection records the failure as it does on the web.
 */
#[RequiresFeature(PolicyKey::Integrations)]
final class IntegrationBrowseMethod implements JmapMethod
{
    public function __construct(
        private readonly IntegrationRepository $integrations,
        private readonly IntegrationFilePicker $picker,
    ) {
    }

    public function name(): string
    {
        return 'Integration/browse';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $integration = self::attachable($this->integrations, $context, $arguments['integrationId'] ?? null);

        $folderId = self::optionalString($arguments, 'folderId');
        $cursor   = self::optionalString($arguments, 'cursor');
        $query    = self::optionalString($arguments, 'query');

        $view = $this->picker->browse($integration, $folderId, $cursor, $query);

        if (null === $view->listing) {
            throw new MethodException('serverFail', $view->error ?? 'The service could not be reached.');
        }

        $listing = $view->listing;

        return [
            'integrationId' => (string) $integration->id,
            'folderId'      => $folderId,
            'query'         => $query,
            'canSearch'     => $view->canSearch,
            // People in a photo library are folders too: opening one lists
            // their photos, as on the web.
            'entries'       => array_map(self::entry(...), $listing->entries),
            'breadcrumb'    => array_map(self::entry(...), $listing->breadcrumb),
            'shortcuts'     => array_map(self::entry(...), $listing->shortcuts),
            'nextCursor'    => $listing->nextCursor,
            // The web's date bar (#943): a photo library's months, newest
            // first, each with the cursor that opens the timeline there.
            // Empty everywhere a date bar means nothing — a folder, an album,
            // a person, a search.
            'buckets'       => array_map(static fn (TimelineBucket $bucket): array => [
                'cursor' => $bucket->cursor,
                'label'  => $bucket->label,
                'count'  => $bucket->count,
                'title'  => $bucket->title,
                'month'  => $bucket->month,
            ], $view->buckets),
        ];
    }

    /**
     * The caller's connection named by [$id], if it is on and can hand files
     * over — shared with Integration/fetch so both refuse the same ones.
     */
    public static function attachable(IntegrationRepository $integrations, JmapContext $context, mixed $id): Integration
    {
        if (false === is_string($id) || 1 !== preg_match('/^[1-9][0-9]*$/', $id)) {
            throw new MethodException('invalidArguments', 'A string "integrationId" from Integration/get is required.');
        }

        $integration = $integrations->findOneForUser($context->user, (int) $id);

        if (null === $integration || false === $integration->isActive || false === IntegrationGetMethod::canAttach($integration)) {
            throw new MethodException('invalidArguments', 'No such integration, or files cannot be attached from it.');
        }

        return $integration;
    }

    /** @param array<string,mixed> $arguments */
    private static function optionalString(array $arguments, string $key): ?string
    {
        $value = $arguments[$key] ?? null;

        if (null !== $value && false === is_string($value)) {
            throw new MethodException('invalidArguments', sprintf('"%s" must be a string or null.', $key));
        }

        return '' === $value ? null : $value;
    }

    /** @return array<string,mixed> */
    private static function entry(Entry $entry): array
    {
        return [
            'id'         => $entry->id,
            'name'       => $entry->name,
            'kind'       => $entry->kind()->value,
            'isFolder'   => $entry->isFolder,
            'size'       => $entry->size,
            'type'       => $entry->mime,
            'modifiedAt' => $entry->modifiedAt?->format(\DateTimeInterface::ATOM),
        ];
    }
}

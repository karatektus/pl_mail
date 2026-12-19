<?php

declare(strict_types=1);

namespace App\Jmap\Method\Integration;

use App\Controller\Mail\ComposeAttachmentController;
use App\Domain\Enum\Policy\PolicyKey;
use App\Domain\Exception\IntegrationException;
use App\Domain\Helper\UploadStorage;
use App\Entity\Mail\UploadedBlob;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Blob\BlobId;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Integration\IntegrationDriverRegistry;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Integration/fetch" (`urn:plmail:params:jmap:integrations`): copy files from
 * a connection into an account as uploaded blobs, for a client to attach
 * (pl_mail_android#176).
 *
 *   accountId      the mail account the blobs are stored under
 *   integrationId  a connection from Integration/get with `canAttach`
 *   fileIds        files' `id`s from Integration/browse
 *
 * The server downloads; the client never does. Each file becomes exactly what
 * POST /jmap/upload would have made of it, so its `blobId` goes into an
 * Email/set attachment like any other upload and the draft path needs nothing
 * new. The size ceiling is the web composer's, the one a local attachment
 * obeys.
 *
 * Answers `created` with `{ blobId, type, size, name }` per file id and
 * `notCreated` with a SetError per one that did not come: `tooLarge`, or
 * `serverFail` with the service's reason. One bad file never stops the rest.
 */
#[RequiresFeature(PolicyKey::Integrations)]
final class IntegrationFetchMethod implements JmapMethod
{
    public function __construct(
        private readonly IntegrationRepository $integrations,
        private readonly AccountResolver $accountResolver,
        private readonly IntegrationDriverRegistry $drivers,
        private readonly UploadStorage $storage,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function name(): string
    {
        return 'Integration/fetch';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account     = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Draft);
        $integration = IntegrationBrowseMethod::attachable($this->integrations, $context, $arguments['integrationId'] ?? null);

        $fileIds = $arguments['fileIds'] ?? null;

        if (false === is_array($fileIds) || [] === $fileIds) {
            throw new MethodException('invalidArguments', '"fileIds" must be a non-empty array.');
        }

        $driver     = $this->drivers->forIntegration($integration);
        $created    = [];
        $notCreated = [];
        $failed     = null;

        foreach ($fileIds as $fileId) {
            $fileId = (string) $fileId;

            try {
                $file = $driver->download($integration, $fileId);
            } catch (IntegrationException $e) {
                $failed                = $e->getMessage();
                $notCreated[$fileId]   = ['type' => 'serverFail', 'description' => $failed];
                continue;
            }

            if ($file->size() > ComposeAttachmentController::MAX_ATTACHMENT_BYTES) {
                $notCreated[$fileId] = [
                    'type'        => 'tooLarge',
                    'description' => sprintf('Attachments are limited to %d bytes.', ComposeAttachmentController::MAX_ATTACHMENT_BYTES),
                ];
                continue;
            }

            $type = self::bareType($file->mime);
            $blob = new UploadedBlob($account, $this->storage->store((int) $account->id, $file->contents), $type, $file->size());
            $this->em->persist($blob);
            $this->em->flush();

            $created[$fileId] = [
                'blobId' => (string) BlobId::forUpload((int) $blob->id),
                'type'   => $type,
                'size'   => $file->size(),
                'name'   => $file->filename,
            ];
        }

        // Health as the web keeps it: the settings list says a connection is
        // failing when it is, and stops saying so when a transfer works.
        if (null !== $failed && [] === $created) {
            $integration->recordFailure($failed);
            $this->em->flush();
        } elseif ([] !== $created) {
            $integration->recordSuccess();
            $this->em->flush();
        }

        return [
            'accountId'     => (string) $account->id,
            'integrationId' => (string) $integration->id,
            'created'       => [] === $created ? new \stdClass() : $created,
            'notCreated'    => [] === $notCreated ? new \stdClass() : $notCreated,
        ];
    }

    /** A bare media type, as an upload stores it, whatever the service sent. */
    private static function bareType(string $mime): string
    {
        $type = strtolower(trim(explode(';', $mime)[0]));

        return 1 === preg_match('#^[\w.+-]+/[\w.+-]+$#', $type) ? $type : 'application/octet-stream';
    }
}

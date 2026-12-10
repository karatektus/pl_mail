<?php

declare(strict_types=1);

namespace App\Jmap\Method\Integration;

use App\Controller\Integration\FilePickerController;
use App\Domain\Enum\Integration\Capability as IntegrationCapability;
use App\Domain\Enum\Policy\PolicyKey;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Blob\BlobId;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Mail\MessagePart\MessagePartRepository;
use App\Security\Policy\RequiresFeature;
use App\Service\Integration\IntegrationFilePicker;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Integration/upload" (`urn:plmail:params:jmap:integrations`): save an
 * email's attachments to a connection, from the server (pl_mail_android#24).
 *
 *   accountId      the mail account the attachments belong to
 *   integrationId  a connection from Integration/get
 *   blobIds        the attachments, as Email/get's `attachments[].blobId`
 *   destination    optional: a folder, album or tag id; absent is the
 *                  connection's default, exactly as on the web
 *
 * The bytes never pass through the client. This is the web's "Save to…" —
 * IntegrationFilePicker::pushAttachment(), the same call, the same ownership
 * rule, the same destination check and the same health bookkeeping — reached
 * over JMAP instead of a form post, so a phone on a metered link uploads
 * nothing and every provider the web can save to works here the day it works
 * there.
 *
 * Answers `uploaded` with the blobIds that landed and `notUploaded` with a
 * SetError per one that did not: `notFound` for an attachment that is not this
 * account's, `unsupportedType` for a type the service refuses (a PDF to a photo
 * library), `serverFail` with the service's own reason for the rest.
 */
#[RequiresFeature(PolicyKey::Integrations)]
final class IntegrationUploadMethod implements JmapMethod
{
    public function __construct(
        private readonly IntegrationRepository $integrations,
        private readonly AccountResolver $accountResolver,
        private readonly MessagePartRepository $parts,
        private readonly IntegrationFilePicker $picker,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function name(): string
    {
        return 'Integration/upload';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $account = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Draft);

        $integrationId = $arguments['integrationId'] ?? null;

        if (false === is_string($integrationId) || 1 !== preg_match('/^[1-9][0-9]*$/', $integrationId)) {
            throw new MethodException('invalidArguments', 'A string "integrationId" from Integration/get is required.');
        }

        $blobIds = $arguments['blobIds'] ?? null;

        if (false === is_array($blobIds) || [] === $blobIds) {
            throw new MethodException('invalidArguments', '"blobIds" must be a non-empty array.');
        }

        $destination = $arguments['destination'] ?? null;

        if (null !== $destination && false === is_string($destination)) {
            throw new MethodException('invalidArguments', '"destination" must be a string or null.');
        }

        // Scoped to the owner, and to a connection that is on and can upload:
        // a paused one or another user's is not offered by Integration/get and
        // is not reachable here either.
        $integration = $this->integrations->findOneForUser($context->user, (int) $integrationId);

        if (null === $integration
            || false === $integration->isActive
            || false === $integration->supports(IntegrationCapability::Upload)
        ) {
            throw new MethodException('invalidArguments', 'No such integration, or it cannot be uploaded to.');
        }

        // An explicit destination is checked against the service before a
        // byte moves, as the web's picker is; the default the user configured
        // is trusted, as the web trusts it.
        $isChosen = null !== $destination;
        $target   = $destination ?? $integration->getSetting(FilePickerController::UPLOAD_FOLDER_SETTING);

        $uploaded    = [];
        $notUploaded = [];

        foreach ($blobIds as $blobId) {
            $blobId = (string) $blobId;
            $parsed = BlobId::parse($blobId);
            $part   = null !== $parsed && true === $parsed->isPart() ? $this->parts->find($parsed->id) : null;

            if (null === $part || $part->message?->account->id !== $account->id) {
                $notUploaded[$blobId] = ['type' => 'notFound', 'description' => 'No such attachment in this account.'];
                continue;
            }

            if (false === $integration->provider->acceptsMime($part->contentType)) {
                $notUploaded[$blobId] = [
                    'type'        => 'unsupportedType',
                    'description' => sprintf(
                        '%s does not take %s.',
                        $integration->provider->label(),
                        $part->contentType ?: 'this type',
                    ),
                ];
                continue;
            }

            $error = $this->picker->pushAttachment(
                $integration,
                $part,
                is_string($target) ? $target : null,
                $isChosen,
            );

            if (null === $error) {
                $uploaded[] = $blobId;
            } else {
                $notUploaded[$blobId] = ['type' => 'serverFail', 'description' => $error];
            }
        }

        // Remembered as the web remembers it, so the next save — here or in
        // the browser — offers where this one landed.
        if (true === $isChosen && [] !== $uploaded) {
            $integration->setSetting(FilePickerController::LAST_DESTINATION_SETTING, $destination);
            $this->em->flush();
        }

        return [
            'accountId'     => (string) $account->id,
            'integrationId' => $integrationId,
            'uploaded'      => $uploaded,
            'notUploaded'   => [] === $notUploaded ? new \stdClass() : $notUploaded,
        ];
    }
}

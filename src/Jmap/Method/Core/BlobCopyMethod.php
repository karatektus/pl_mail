<?php

declare(strict_types=1);

namespace App\Jmap\Method\Core;

use App\Domain\Helper\UploadStorage;
use App\Entity\Mail\UploadedBlob;
use App\Jmap\Account\AccountNeed;
use App\Jmap\Account\AccountResolver;
use App\Jmap\Blob\BlobId;
use App\Jmap\Blob\BlobResolver;
use App\Jmap\Method\JmapMethod;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Protocol\JmapContext;
use Doctrine\ORM\EntityManagerInterface;

/**
 * "Blob/copy" (RFC 8620 §6.3): copy blobs from one of the user's accounts into
 * another, so a draft whose From moves to another account keeps its
 * attachments (pl_mail_android#178).
 *
 *   fromAccountId  where the blobs are
 *   accountId      where the copies go
 *   blobIds        any blob of the source account: an upload, an attachment
 *                  of a message, a message itself
 *
 * Each copy is an upload of the target account, exactly what POST /jmap/upload
 * would make of the same bytes, so it attaches there like any other. Both
 * accounts are resolved for the caller, and the source blob through
 * BlobResolver, which filters by account: another user's blob, or one of an
 * account that is not the source, is `blobNotFound`, as the RFC names it.
 */
final class BlobCopyMethod implements JmapMethod
{
    public function __construct(
        private readonly AccountResolver $accountResolver,
        private readonly BlobResolver $blobs,
        private readonly UploadStorage $storage,
        private readonly EntityManagerInterface $em,
    ) {
    }

    public function name(): string
    {
        return 'Blob/copy';
    }

    public function handle(array $arguments, JmapContext $context): array
    {
        $from = $this->accountResolver->resolve($context->user, $arguments['fromAccountId'] ?? null, AccountNeed::Read);
        $to   = $this->accountResolver->resolve($context->user, $arguments['accountId'] ?? null, AccountNeed::Draft);

        $blobIds = $arguments['blobIds'] ?? null;

        if (false === is_array($blobIds) || [] === $blobIds) {
            throw new MethodException('invalidArguments', '"blobIds" must be a non-empty array.');
        }

        $copied    = [];
        $notCopied = [];

        foreach ($blobIds as $blobId) {
            $blobId   = (string) $blobId;
            $parsed   = BlobId::parse($blobId);
            $resolved = null !== $parsed ? $this->blobs->resolve($from, $parsed) : null;
            $content  = null;

            if (null !== $resolved) {
                $content = true === $resolved->isFile()
                    ? @file_get_contents((string) $resolved->path)
                    : $resolved->content;
            }

            if (null === $resolved || false === is_string($content)) {
                $notCopied[$blobId] = ['type' => 'blobNotFound', 'description' => 'No such blob in the source account.'];
                continue;
            }

            $blob = new UploadedBlob($to, $this->storage->store((int) $to->id, $content), $resolved->contentType, strlen($content));
            $this->em->persist($blob);
            $this->em->flush();

            $copied[$blobId] = (string) BlobId::forUpload((int) $blob->id);
        }

        return [
            'fromAccountId' => (string) $from->id,
            'accountId'     => (string) $to->id,
            'copied'        => [] === $copied ? null : $copied,
            'notCopied'     => [] === $notCopied ? null : $notCopied,
        ];
    }
}

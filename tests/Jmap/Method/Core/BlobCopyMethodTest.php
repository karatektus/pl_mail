<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Core;

use App\Domain\Helper\UploadStorage;
use App\Entity\Mail\UploadedBlob;
use App\Jmap\Blob\BlobId;
use App\Jmap\Blob\BlobResolver;
use App\Jmap\Method\Core\BlobCopyMethod;
use App\Tests\Jmap\JmapTestCase;

/**
 * Blob/copy (RFC 8620 §6.3): a draft moved to another account takes its
 * attachments with it (pl_mail_android#178).
 */
final class BlobCopyMethodTest extends JmapTestCase
{
    private BlobCopyMethod $copy;
    private UploadStorage $storage;
    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->copy    = self::getContainer()->get(BlobCopyMethod::class);
        $this->storage = self::getContainer()->get(UploadStorage::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            if (true === $this->storage->exists($path)) {
                $this->storage->delete($path);
            }
        }

        parent::tearDown();
    }

    public function testAnUploadIsCopiedIntoTheOtherAccount(): void
    {
        $other  = $this->secondAccount();
        $source = $this->upload('%PDF-1.4', 'application/pdf');

        $result = $this->copy->handle([
            'fromAccountId' => $this->accountId(),
            'accountId'     => (string) $other->id,
            'blobIds'       => [$source],
        ], $this->context());

        self::assertNull($result['notCopied']);
        $copy = BlobId::parse($result['copied'][$source]);
        self::assertNotNull($copy);
        self::assertNotSame($source, $result['copied'][$source]);

        $resolver = self::getContainer()->get(BlobResolver::class);
        $resolved = $resolver->resolve($other, $copy);
        self::assertNotNull($resolved, 'the copy is the target account\'s');
        self::assertSame('application/pdf', $resolved->contentType);
        self::assertSame('%PDF-1.4', file_get_contents((string) $resolved->path));
        self::assertNull($resolver->resolve($this->account, $copy), 'and not the source\'s');

        $stored = $this->em->find(UploadedBlob::class, $copy->id);
        self::assertNotNull($stored);
        $this->paths[] = $stored->path;
    }

    public function testABlobOfAnotherAccountIsNotFound(): void
    {
        $other  = $this->secondAccount();
        $source = $this->upload('x', 'text/plain');

        // Asked to copy from the wrong account: the blob is not there.
        $result = $this->copy->handle([
            'fromAccountId' => (string) $other->id,
            'accountId'     => $this->accountId(),
            'blobIds'       => [$source, 'garbage'],
        ], $this->context());

        self::assertNull($result['copied']);
        self::assertSame('blobNotFound', $result['notCopied'][$source]['type']);
        self::assertSame('blobNotFound', $result['notCopied']['garbage']['type']);
    }

    private function upload(string $content, string $type): string
    {
        $path = $this->storage->store((int) $this->account->id, $content);
        $this->paths[] = $path;

        $blob = new UploadedBlob($this->account, $path, $type, strlen($content));
        $this->em->persist($blob);
        $this->em->flush();

        return (string) BlobId::forUpload((int) $blob->id);
    }
}

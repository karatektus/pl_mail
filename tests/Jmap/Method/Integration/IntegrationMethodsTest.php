<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Integration;

use App\Controller\Integration\FilePickerController;
use App\Controller\Mail\ComposeAttachmentController;
use App\Domain\DTO\Integration\Entry;
use App\Domain\DTO\Integration\Listing;
use App\Domain\DTO\Integration\RemoteFile;
use App\Domain\Enum\Integration\Provider;
use App\Domain\Exception\IntegrationException;
use App\Domain\Interface\IntegrationDriverInterface;
use App\Entity\Integration\Integration;
use App\Entity\Mail\MessagePart;
use App\Entity\User\User;
use App\Jmap\Account\AccountResolver;
use App\Domain\Helper\UploadStorage;
use App\Entity\Mail\UploadedBlob;
use App\Jmap\Blob\BlobId;
use App\Jmap\Controller\JmapIntegrationThumbnailController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use App\Jmap\Method\Integration\IntegrationBrowseMethod;
use App\Jmap\Method\Integration\IntegrationFetchMethod;
use App\Jmap\Method\Integration\IntegrationGetMethod;
use App\Jmap\Method\Integration\IntegrationUploadMethod;
use App\Jmap\Protocol\Capability;
use App\Jmap\Protocol\Exception\MethodException;
use App\Jmap\Session\SessionBuilder;
use App\Repository\Integration\Integration\IntegrationRepository;
use App\Repository\Mail\MessagePart\MessagePartRepository;
use App\Service\Integration\IntegrationDriverRegistry;
use App\Service\Integration\IntegrationFilePicker;
use App\Service\Mail\AttachmentResolver;
use App\Service\Mail\DraftAttachmentService;
use App\Tests\Jmap\JmapTestCase;

/**
 * The web's "Save to…" over JMAP (pl_mail_android#24): the phone names a
 * connection and an attachment, and the server uploads it.
 */
final class IntegrationMethodsTest extends JmapTestCase
{
    private IntegrationGetMethod $get;
    private IntegrationUploadMethod $upload;
    private IntegrationBrowseMethod $browse;
    private IntegrationFetchMethod $fetch;
    private RecordingDriver $driver;
    private IntegrationFilePicker $picker;

    protected function setUp(): void
    {
        parent::setUp();

        $container    = self::getContainer();
        $this->get    = $container->get(IntegrationGetMethod::class);
        $this->driver = new RecordingDriver();

        // The real method over a picker whose driver records instead of
        // reaching a service: everything else is the production path.
        $registry = new IntegrationDriverRegistry([$this->driver]);
        $picker   = $this->picker = new IntegrationFilePicker(
            $registry,
            $container->get(DraftAttachmentService::class),
            $container->get(AttachmentResolver::class),
            $this->em,
        );

        $this->upload = new IntegrationUploadMethod(
            $container->get(IntegrationRepository::class),
            $container->get(AccountResolver::class),
            $container->get(MessagePartRepository::class),
            $picker,
            $this->em,
        );
        $this->browse = new IntegrationBrowseMethod($container->get(IntegrationRepository::class), $picker);
        $this->fetch  = new IntegrationFetchMethod(
            $container->get(IntegrationRepository::class),
            $container->get(AccountResolver::class),
            $registry,
            $container->get(UploadStorage::class),
            $this->em,
        );
    }

    public function testTheSessionAdvertisesIt(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertArrayHasKey(Capability::INTEGRATIONS, $session['capabilities']);
        self::assertContains(Capability::INTEGRATIONS, Capability::SUPPORTED);
        self::assertStringEndsWith(
            '/jmap/integrations/{integrationId}/thumbnail?file={fileId}',
            $session['capabilities'][Capability::INTEGRATIONS]['thumbnailUrl'],
        );
    }

    public function testGetSaysWhichHavePreviewsAndWhichAreAPhotoLibrary(): void
    {
        $this->integration(Provider::Immich, 'Photos');
        $this->integration(Provider::Paperless, 'Archive');
        $this->em->flush();

        $list = array_column($this->get->handle([], $this->context())['list'], null, 'name');

        self::assertTrue($list['Photos']['isMediaLibrary']);
        self::assertTrue($list['Photos']['canThumbnail']);
        self::assertFalse($list['Archive']['isMediaLibrary']);
    }

    public function testBrowseCarriesTheDateBar(): void
    {
        $integration = $this->integration(Provider::Nextcloud, 'Cloud');

        $result = $this->browse->handle(['integrationId' => (string) $integration->id], $this->context());

        // A folder service has no timeline: an empty list, never a missing key.
        self::assertSame([], $result['buckets']);
    }

    public function testAPreviewComesFromTheServiceOverTheJmapCredential(): void
    {
        $integration                        = $this->integration(Provider::Nextcloud, 'Cloud');
        $this->driver->thumbnails['/a.jpg'] = new RemoteFile('a.jpg', 'image/jpeg', 'JPEGBYTES');

        $response = $this->thumbnails()->thumbnail((string) $integration->id, new Request(['file' => '/a.jpg']), $this->user);

        self::assertSame('JPEGBYTES', $response->getContent());
        self::assertSame('image/jpeg', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));
    }

    public function testNoPreviewIsNotFoundRatherThanAPlaceholder(): void
    {
        $integration = $this->integration(Provider::Nextcloud, 'Cloud');

        $this->expectException(NotFoundHttpException::class);
        $this->thumbnails()->thumbnail((string) $integration->id, new Request(['file' => '/none.zip']), $this->user);
    }

    public function testAPreviewOfATypeTheWebWouldNotShowIsNotPassedOn(): void
    {
        $integration                          = $this->integration(Provider::Nextcloud, 'Cloud');
        $this->driver->thumbnails['/evil.svg'] = new RemoteFile('evil.svg', 'image/svg+xml', '<svg onload="x()"/>');

        $this->expectException(NotFoundHttpException::class);
        $this->thumbnails()->thumbnail((string) $integration->id, new Request(['file' => '/evil.svg']), $this->user);
    }

    public function testAnotherUsersConnectionHasNoPreviews(): void
    {
        $integration                        = $this->integration(Provider::Nextcloud, 'Cloud');
        $this->driver->thumbnails['/a.jpg'] = new RemoteFile('a.jpg', 'image/jpeg', 'JPEGBYTES');
        $stranger                           = new User();
        $stranger->email                    = 'stranger-'.uniqid('', true).'@example.test';
        $stranger->nameFirst                = 'Some';
        $stranger->nameLast                 = 'One';
        $stranger->roles                    = ['ROLE_USER'];
        $stranger->password                 = 'x';
        $this->em->persist($stranger);
        $this->em->flush();

        $this->expectException(NotFoundHttpException::class);
        $this->thumbnails()->thumbnail((string) $integration->id, new Request(['file' => '/a.jpg']), $stranger);
    }

    public function testGetListsWhatTheWebOffersAndNothingElse(): void
    {
        $paperless = $this->integration(Provider::Paperless, 'Archive');
        $paperless->setSetting(FilePickerController::UPLOAD_FOLDER_SETTING, '7');
        $immich = $this->integration(Provider::Immich, 'Photos');
        $paused = $this->integration(Provider::Nextcloud, 'Paused');
        $paused->isActive = false;
        $this->em->flush();

        $list = array_column($this->get->handle([], $this->context())['list'], null, 'name');

        self::assertEqualsCanonicalizing(['Archive', 'Photos'], array_keys($list));
        self::assertSame('paperless', $list['Archive']['provider']);
        self::assertSame('tag', $list['Archive']['destinationKind']);
        self::assertSame('7', $list['Archive']['defaultDestination']);
        self::assertNull($list['Archive']['acceptedTypes'], 'a document store takes anything');
        self::assertSame(['image/*', 'video/*'], $list['Photos']['acceptedTypes']);
        self::assertSame((string) $immich->id, $list['Photos']['id']);
        self::assertTrue($list['Archive']['canUpload']);
    }

    public function testGetSaysWhichCanBeAttachedFrom(): void
    {
        $this->integration(Provider::Nextcloud, 'Cloud');
        $this->em->flush();

        $list = array_column($this->get->handle([], $this->context())['list'], null, 'name');

        self::assertTrue($list['Cloud']['canAttach']);
        self::assertTrue($list['Cloud']['canUpload']);
    }

    public function testBrowseListsAFolderFromTheServer(): void
    {
        $integration           = $this->integration(Provider::Nextcloud, 'Cloud');
        $this->driver->listing = new Listing(
            [Entry::folder('/Scans', 'Scans'), new Entry('/a.pdf', 'a.pdf', false, 12, 'application/pdf')],
            [Entry::folder('', 'Cloud')],
            'next',
        );

        $result = $this->browse->handle(['integrationId' => (string) $integration->id], $this->context());

        self::assertSame(['Scans', 'a.pdf'], array_column($result['entries'], 'name'));
        self::assertTrue($result['entries'][0]['isFolder']);
        self::assertSame('application/pdf', $result['entries'][1]['type']);
        self::assertSame(12, $result['entries'][1]['size']);
        self::assertSame('next', $result['nextCursor']);
        self::assertSame([null], $this->driver->listed);
    }

    public function testBrowseFailsWithTheServicesReason(): void
    {
        $integration         = $this->integration(Provider::Nextcloud, 'Cloud');
        $this->driver->error = 'Connection refused';

        try {
            $this->browse->handle(['integrationId' => (string) $integration->id, 'folderId' => '/x'], $this->context());
            self::fail('expected a method error');
        } catch (MethodException $e) {
            self::assertSame('serverFail', $e->errorType);
            self::assertStringContainsString('Connection refused', $e->getMessage());
        }
    }

    public function testFetchStoresTheFileAsAnUploadOfTheAccount(): void
    {
        $integration         = $this->integration(Provider::Nextcloud, 'Cloud');
        $this->driver->files = ['/a.pdf' => ['a.pdf', 'application/pdf; name=a.pdf', '%PDF-1.4']];

        $result = $this->fetch->handle([
            'accountId'     => $this->accountId(),
            'integrationId' => (string) $integration->id,
            'fileIds'       => ['/a.pdf', '/missing'],
        ], $this->context());

        $created = $result['created']['/a.pdf'];
        self::assertSame(['application/pdf', 8, 'a.pdf'], [$created['type'], $created['size'], $created['name']]);

        $blobId = BlobId::parse($created['blobId']);
        self::assertNotNull($blobId);
        self::assertTrue($blobId->isUpload());

        $blob = $this->em->find(UploadedBlob::class, $blobId->id);
        self::assertSame($this->account->id, $blob?->account->id);
        $path = self::getContainer()->get(UploadStorage::class)->getAbsolutePath($blob->path);
        self::assertSame('%PDF-1.4', file_get_contents($path));
        unlink($path);

        self::assertSame('serverFail', $result['notCreated']['/missing']['type']);
    }

    public function testFetchRefusesWhatALocalAttachmentCouldNotBe(): void
    {
        $integration         = $this->integration(Provider::Nextcloud, 'Cloud');
        $this->driver->files = ['/big' => ['big.bin', 'application/octet-stream', str_repeat('x', ComposeAttachmentController::MAX_ATTACHMENT_BYTES + 1)]];

        $result = $this->fetch->handle([
            'accountId'     => $this->accountId(),
            'integrationId' => (string) $integration->id,
            'fileIds'       => ['/big'],
        ], $this->context());

        self::assertSame('tooLarge', $result['notCreated']['/big']['type']);
    }

    public function testUploadSendsTheAttachmentFromTheServerToTheDefault(): void
    {
        $integration = $this->integration(Provider::Nextcloud, 'Cloud');
        $integration->setSetting(FilePickerController::UPLOAD_FOLDER_SETTING, '/Mail');
        $this->em->flush();

        $part = $this->attachment('invoice.pdf', 'application/pdf');

        $result = $this->upload->handle([
            'accountId'     => $this->accountId(),
            'integrationId' => (string) $integration->id,
            'blobIds'       => ['p-'.$part->id],
        ], $this->context());

        self::assertSame(['p-'.$part->id], $result['uploaded']);
        self::assertSame([['invoice.pdf', 'application/pdf', '/Mail']], $this->driver->uploads);
        self::assertNull($integration->getSetting(FilePickerController::LAST_DESTINATION_SETTING), 'a default is not a choice');
    }

    public function testAChosenDestinationIsRememberedAsOnTheWeb(): void
    {
        $integration = $this->integration(Provider::Nextcloud, 'Cloud');
        $part        = $this->attachment('photo.jpg', 'image/jpeg');

        $this->upload->handle([
            'accountId'     => $this->accountId(),
            'integrationId' => (string) $integration->id,
            'blobIds'       => ['p-'.$part->id],
            'destination'   => '/Pictures',
        ], $this->context());

        self::assertSame('/Pictures', $this->driver->uploads[0][2]);
        self::assertSame('/Pictures', $integration->getSetting(FilePickerController::LAST_DESTINATION_SETTING));
    }

    public function testATypeTheServiceRefusesIsNotSent(): void
    {
        $integration = $this->integration(Provider::Immich, 'Photos');
        $part        = $this->attachment('contract.pdf', 'application/pdf');

        $result = $this->upload->handle([
            'accountId'     => $this->accountId(),
            'integrationId' => (string) $integration->id,
            'blobIds'       => ['p-'.$part->id],
        ], $this->context());

        self::assertSame([], $result['uploaded']);
        self::assertSame('unsupportedType', $result['notUploaded']['p-'.$part->id]['type']);
        self::assertSame([], $this->driver->uploads);
    }

    public function testAnotherAccountsAttachmentIsNotFound(): void
    {
        $integration = $this->integration(Provider::Nextcloud, 'Cloud');
        $part        = $this->attachment('invoice.pdf', 'application/pdf');
        $other       = $this->secondAccount();

        $result = $this->upload->handle([
            'accountId'     => (string) $other->id,
            'integrationId' => (string) $integration->id,
            'blobIds'       => ['p-'.$part->id, 'm-1', 'garbage'],
        ], $this->context());

        self::assertSame([], $result['uploaded']);
        self::assertSame(['p-'.$part->id, 'm-1', 'garbage'], array_keys($result['notUploaded']));
        self::assertSame([], $this->driver->uploads);
    }

    public function testTheServicesReasonComesBack(): void
    {
        $integration         = $this->integration(Provider::Nextcloud, 'Cloud');
        $part                = $this->attachment('invoice.pdf', 'application/pdf');
        $this->driver->error = 'Quota exceeded';

        $result = $this->upload->handle([
            'accountId'     => $this->accountId(),
            'integrationId' => (string) $integration->id,
            'blobIds'       => ['p-'.$part->id],
        ], $this->context());

        self::assertSame(
            ['type' => 'serverFail', 'description' => 'Quota exceeded'],
            $result['notUploaded']['p-'.$part->id],
        );
        self::assertSame('Quota exceeded', $integration->lastError);
    }

    public function testAPausedConnectionCannotBeUploadedTo(): void
    {
        $integration           = $this->integration(Provider::Nextcloud, 'Cloud');
        $integration->isActive = false;
        $this->em->flush();

        $this->expectException(MethodException::class);

        $this->upload->handle([
            'accountId'     => $this->accountId(),
            'integrationId' => (string) $integration->id,
            'blobIds'       => ['p-1'],
        ], $this->context());
    }

    private function thumbnails(): JmapIntegrationThumbnailController
    {
        return new JmapIntegrationThumbnailController(
            self::getContainer()->get(IntegrationRepository::class),
            $this->picker,
        );
    }

    private function integration(Provider $provider, string $name): Integration
    {
        $integration = new Integration($this->user, $provider, $name);
        $this->em->persist($integration);
        $this->em->flush();

        return $integration;
    }

    private function attachment(string $filename, string $contentType): MessagePart
    {
        $part              = new MessagePart();
        $part->message     = $this->receivedMessage();
        $part->contentType = $contentType;
        $part->filename    = $filename;
        $part->disposition = 'attachment';
        $part->isInline    = false;
        $part->size        = 42;
        $part->storagePath = 'fixtures/'.$filename;

        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }
}

/** Records what would have been uploaded, or fails as the service would. */
final class RecordingDriver implements IntegrationDriverInterface
{
    /** @var list<array{string,string,?string}> */
    public array $uploads = [];
    public ?string $error = null;
    public ?Listing $listing = null;
    /** @var list<?string> */
    public array $listed = [];
    /** @var array<string,array{string,string,string}> id => [name, mime, contents] */
    public array $files = [];
    /** @var array<string,RemoteFile> */
    public array $thumbnails = [];

    public function supports(Provider $provider): bool
    {
        return true;
    }

    public function verify(Integration $integration): void
    {
    }

    public function list(Integration $integration, ?string $folderId = null, ?string $cursor = null): Listing
    {
        if (null !== $this->error) {
            throw new IntegrationException($this->error);
        }

        $this->listed[] = $folderId;

        return $this->listing ?? new Listing([]);
    }

    public function download(Integration $integration, string $fileId): RemoteFile
    {
        if (false === isset($this->files[$fileId])) {
            throw new IntegrationException('No such file.');
        }

        [$name, $mime, $contents] = $this->files[$fileId];

        return new RemoteFile($name, $mime, $contents);
    }

    public function upload(
        Integration $integration,
        string $absolutePath,
        string $filename,
        string $mime,
        ?string $folderId = null,
    ): string {
        if (null !== $this->error) {
            throw new IntegrationException($this->error);
        }

        $this->uploads[] = [$filename, $mime, $folderId];

        return 'remote-'.count($this->uploads);
    }

    public function shareLink(Integration $integration, string $fileId): ?string
    {
        return null;
    }

    public function thumbnail(Integration $integration, string $fileId): ?RemoteFile
    {
        return $this->thumbnails[$fileId] ?? null;
    }
}

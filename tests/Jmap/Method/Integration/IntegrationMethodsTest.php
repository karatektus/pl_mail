<?php

declare(strict_types=1);

namespace App\Tests\Jmap\Method\Integration;

use App\Controller\Integration\FilePickerController;
use App\Domain\DTO\Integration\Listing;
use App\Domain\DTO\Integration\RemoteFile;
use App\Domain\Enum\Integration\Provider;
use App\Domain\Exception\IntegrationException;
use App\Domain\Interface\IntegrationDriverInterface;
use App\Entity\Integration\Integration;
use App\Entity\Mail\MessagePart;
use App\Jmap\Account\AccountResolver;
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
    private RecordingDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $container    = self::getContainer();
        $this->get    = $container->get(IntegrationGetMethod::class);
        $this->driver = new RecordingDriver();

        // The real method over a picker whose driver records instead of
        // reaching a service: everything else is the production path.
        $this->upload = new IntegrationUploadMethod(
            $container->get(IntegrationRepository::class),
            $container->get(AccountResolver::class),
            $container->get(MessagePartRepository::class),
            new IntegrationFilePicker(
                new IntegrationDriverRegistry([$this->driver]),
                $container->get(DraftAttachmentService::class),
                $container->get(AttachmentResolver::class),
                $this->em,
            ),
            $this->em,
        );
    }

    public function testTheSessionAdvertisesIt(): void
    {
        $session = self::getContainer()->get(SessionBuilder::class)->build($this->user);

        self::assertArrayHasKey(Capability::INTEGRATIONS, $session['capabilities']);
        self::assertContains(Capability::INTEGRATIONS, Capability::SUPPORTED);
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

    public function supports(Provider $provider): bool
    {
        return true;
    }

    public function verify(Integration $integration): void
    {
    }

    public function list(Integration $integration, ?string $folderId = null, ?string $cursor = null): Listing
    {
        return new Listing([]);
    }

    public function download(Integration $integration, string $fileId): RemoteFile
    {
        throw new IntegrationException('not used');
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
        return null;
    }
}

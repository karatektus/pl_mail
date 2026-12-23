<?php

declare(strict_types=1);

namespace App\Tests\Service\Integration;

use App\Domain\Enum\Integration\Provider;
use App\Domain\Exception\IntegrationException;
use App\Entity\Integration\Integration;
use App\Entity\User\User;
use App\Repository\Integration\IntegrationProviderConfig\IntegrationProviderConfigRepository;
use App\Service\Integration\Driver\NextcloudDriver;
use App\Service\Integration\IntegrationUrlValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The WebDAV half of the driver, which is where the risk is: a multistatus
 * body is XML with namespaces, the folder itself comes back as the first
 * entry, and hrefs are percent-encoded and may be absolute or root-relative.
 * All four have to be got right or the picker silently shows the wrong thing.
 */
final class NextcloudDriverTest extends TestCase
{
    use AssertsHttpLimits;

    /** @var list<array{method:string,url:string,options:array<string,mixed>}> */
    private array $requests = [];

    protected function setUp(): void
    {
        $this->requests = [];
    }

    public function testListParsesMultistatusAndSkipsTheFolderItself(): void
    {
        $driver = $this->driver([$this->multistatus()]);

        $listing = $driver->list($this->integration(), 'Documents');

        // Four <d:response> elements, the first being /Documents itself.
        self::assertCount(3, $listing->entries);

        // Folders first, then files, each run sorted naturally.
        self::assertSame(['Holiday Photos', 'notes.txt', 'report.pdf'], array_map(
            static fn ($entry) => $entry->name,
            $listing->entries,
        ));

        $folder = $listing->entries[0];
        self::assertTrue($folder->isFolder);
        self::assertSame('Documents/Holiday Photos', $folder->id, 'ids are paths relative to the files root, percent-decoded');

        $report = $listing->entries[2];
        self::assertFalse($report->isFolder);
        self::assertSame(24019, $report->size);
        self::assertSame('application/pdf', $report->mime);
        self::assertSame('2026-07-20', $report->modifiedAt?->format('Y-m-d'));

        self::assertEveryRequestIsACall($this->requests);
    }

    public function testListBuildsABreadcrumbFromTheFolderPath(): void
    {
        $driver = $this->driver([$this->multistatus()]);

        $listing = $driver->list($this->integration(), 'Documents/Trips');

        self::assertSame(['Nextcloud', 'Documents', 'Trips'], array_map(
            static fn ($crumb) => $crumb->name,
            $listing->breadcrumb,
        ));
        self::assertSame(['', 'Documents', 'Documents/Trips'], array_map(
            static fn ($crumb) => $crumb->id,
            $listing->breadcrumb,
        ));
    }

    public function testPathTraversalIsStrippedBeforeItReachesTheUrl(): void
    {
        $driver = $this->driver([$this->multistatus()]);

        $driver->list($this->integration(), '../../etc/passwd');

        // '..' segments are dropped rather than escaped, so the request stays
        // inside the user's own files root.
        self::assertStringEndsWith('/remote.php/dav/files/alice/etc/passwd', $this->requests[0]['url']);
    }

    public function testUploadMovesItsFileUnderTheTransferLimits(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nextcloud');
        self::assertIsString($path);
        file_put_contents($path, 'bytes');

        try {
            $driver = $this->driver([new MockResponse('', ['http_code' => 201]), new MockResponse('', ['http_code' => 201])]);

            $driver->upload($this->integration(), $path, 'note.txt', 'text/plain', 'Documents');
        } finally {
            unlink($path);
        }

        self::assertARequestIsATransfer($this->requests);
    }

    public function testDownloadReturnsBytesAndABareMimeType(): void
    {
        $driver = $this->driver([
            new MockResponse('%PDF-1.7 ...', ['response_headers' => ['content-type' => 'application/pdf; charset=binary']]),
        ]);

        $file = $driver->download($this->integration(), 'Documents/report.pdf');

        self::assertSame('report.pdf', $file->filename);
        self::assertSame('application/pdf', $file->mime, 'the charset suffix is stripped');
        self::assertSame('%PDF-1.7 ...', $file->contents);

        self::assertARequestIsATransfer($this->requests);
    }

    public function testShareLinkReadsTheOcsEnvelope(): void
    {
        $driver = $this->driver([
            new JsonMockResponse([
                'ocs' => [
                    'meta' => ['statuscode' => 200],
                    'data' => ['url' => 'https://cloud.example.com/s/AbCdEf'],
                ],
            ]),
        ]);

        $url = $driver->shareLink($this->integration(), 'Documents/report.pdf');

        self::assertSame('https://cloud.example.com/s/AbCdEf', $url);
        self::assertSame('OCS-APIRequest: true', $this->requests[0]['options']['normalized_headers']['ocs-apirequest'][0] ?? null);
    }

    public function testShareLinkFailsLoudlyOnAnOcsErrorDespiteHttp200(): void
    {
        // OCS reports failure in the body with a 200 status, so trusting the
        // status code alone would hand the user a null link and no reason.
        $driver = $this->driver([
            new JsonMockResponse([
                'ocs' => ['meta' => ['statuscode' => 403, 'message' => 'Public upload disabled']],
            ]),
        ]);

        $this->expectException(IntegrationException::class);
        $this->expectExceptionMessageMatches('/Public upload disabled/');

        $driver->shareLink($this->integration(), 'Documents/report.pdf');
    }

    public function testBadCredentialsBecomeAReadableMessage(): void
    {
        $driver = $this->driver([new MockResponse('', ['http_code' => 401])]);

        $this->expectException(IntegrationException::class);
        $this->expectExceptionMessageIsOrContains('Nextcloud rejected the username or app password.');

        $driver->verify($this->integration());
    }

    public function testThumbnailIsNullForFileTypesWithNoPreview(): void
    {
        $driver = $this->driver([new MockResponse('', ['http_code' => 404])]);

        self::assertNull($driver->thumbnail($this->integration(), 'Documents/archive.zip'));
    }

    public function testSearchUsesWebdavSearchSoResultsAreAddressablePaths(): void
    {
        $driver = $this->driver([$this->multistatus()]);

        $listing = $driver->search($this->integration(), 'report');

        // The whole reason for SEARCH over the OCS unified-search endpoint: it
        // answers with WebDAV hrefs, which are already our entry ids. OCS
        // returns /apps/files/?dir=… app URLs, which are not.
        self::assertSame('SEARCH', $this->requests[0]['method']);
        self::assertContains('Documents/report.pdf', array_map(static fn ($e) => $e->id, $listing->entries));

        $body = $this->requests[0]['body'];
        self::assertStringContainsString('<d:basicsearch>', $body);
        self::assertStringContainsString('%report%', $body);
        // DAV-root-relative, not an absolute server path: Nextcloud cannot
        // resolve /remote.php/dav/files/alice as a scope and answers 404, which
        // surfaces to the user as "no such folder".
        self::assertStringContainsString('<d:href>/files/alice</d:href>', $body);
        self::assertStringNotContainsString('/remote.php/dav/files/alice</d:href>', $body);
    }

    public function testSearchEscapesWildcardsInTheTerm(): void
    {
        $driver = $this->driver([$this->multistatus()]);

        $driver->search($this->integration(), '50%_off');

        // The % and _ belong to us, not the user — unescaped they would widen
        // the match to everything.
        $body = $this->requests[0]['body'];
        self::assertStringContainsString('%50\\%\\_off%', $body);
    }

    public function testAnEmptyTermGoesBackToBrowsing(): void
    {
        $driver = $this->driver([$this->multistatus()]);

        $driver->search($this->integration(), '   ');

        self::assertSame('PROPFIND', $this->requests[0]['method']);
    }

    // ── Destinations ────────────────────────────────────────────────────────────

    /**
     * A chosen folder path arrives in a request, so a '..' in it is refused
     * outright rather than silently stripped the way a listing path is. Refusing
     * is the honest answer to "save here" — quietly saving somewhere else is
     * not.
     */
    public function testAssertDestinationRefusesTraversal(): void
    {
        $driver = $this->driver([]);

        $this->expectException(IntegrationException::class);
        $this->expectExceptionMessageIsOrContains('That destination folder is not allowed.');

        $driver->assertDestination($this->integration(), 'Documents/../../etc');
    }

    public function testAssertDestinationAllowsARealFolderAndTheRoot(): void
    {
        $driver = $this->driver([]);

        // No exception is the assertion: the empty string is the files root, and
        // an ordinary nested path is a legitimate destination.
        $driver->assertDestination($this->integration(), '');
        $driver->assertDestination($this->integration(), 'Documents/Mail attachments');

        self::assertSame([], $this->requests, 'a path check costs no round trip');
    }

    /**
     * "New folder" MKCOLs the path and returns it, ready to save into. The name
     * is one segment — a slash in it is flattened, never allowed to dig a nested
     * tree out of the name field.
     */
    public function testCreateDestinationMkcolsTheFolderAndReturnsItsPath(): void
    {
        $driver = $this->driver([new MockResponse('', ['http_code' => 201])]);

        $path = $driver->createDestination($this->integration(), '', 'Mail attachments');

        self::assertSame('Mail attachments', $path);
        self::assertSame('MKCOL', $this->requests[0]['method']);
        self::assertStringEndsWith('/remote.php/dav/files/alice/Mail%20attachments', $this->requests[0]['url']);
    }

    public function testCreateDestinationFlattensASlashInTheName(): void
    {
        $driver = $this->driver([
            new MockResponse('', ['http_code' => 405]), // Documents already there
            new MockResponse('', ['http_code' => 201]), // the new child
        ]);

        // A name is a single segment: "a/b" must not become two folders.
        $path = $driver->createDestination($this->integration(), 'Documents', 'sneaky/child');

        self::assertSame('Documents/sneaky child', $path);
    }

    // ── Fixtures ──────────────────────────────────────────────────────────────

    /**
     * A realistic multistatus body: root-relative percent-encoded hrefs, the
     * requested collection first, and a mix of collections and files.
     */
    private function multistatus(): MockResponse
    {
        $xml = <<<'XML'
            <?xml version="1.0"?>
            <d:multistatus xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">
              <d:response>
                <d:href>/remote.php/dav/files/alice/Documents/</d:href>
                <d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
              </d:response>
              <d:response>
                <d:href>/remote.php/dav/files/alice/Documents/report.pdf</d:href>
                <d:propstat><d:prop>
                  <d:resourcetype/>
                  <d:getcontentlength>24019</d:getcontentlength>
                  <d:getcontenttype>application/pdf</d:getcontenttype>
                  <d:getlastmodified>Mon, 20 Jul 2026 09:14:00 GMT</d:getlastmodified>
                </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
              </d:response>
              <d:response>
                <d:href>/remote.php/dav/files/alice/Documents/Holiday%20Photos/</d:href>
                <d:propstat><d:prop><d:resourcetype><d:collection/></d:resourcetype></d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
              </d:response>
              <d:response>
                <d:href>/remote.php/dav/files/alice/Documents/notes.txt</d:href>
                <d:propstat><d:prop>
                  <d:resourcetype/>
                  <d:getcontentlength>12</d:getcontentlength>
                  <d:getcontenttype>text/plain</d:getcontenttype>
                </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat>
              </d:response>
            </d:multistatus>
            XML;

        return new MockResponse($xml, ['http_code' => 207]);
    }

    private function drain(mixed $body): string
    {
        if (true === is_string($body)) {
            return $body;
        }

        $buffer = '';

        if ($body instanceof \Closure) {
            while ('' !== ($chunk = $body(16372))) {
                $buffer .= $chunk;
            }

            return $buffer;
        }

        if (true === is_iterable($body)) {
            foreach ($body as $chunk) {
                $buffer .= $chunk;
            }
        }

        return $buffer;
    }

    /**
     * @param list<ResponseInterface> $responses
     */
    private function driver(array $responses): NextcloudDriver
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$responses): ResponseInterface {
            $this->requests[] = [
                'method'  => $method,
                'url'     => $url,
                'options' => $options,
                // Drained here: the client consumes a streamed body on its way
                // out, so reading it at assertion time yields an empty string.
                'body'    => $this->drain($options['body'] ?? ''),
            ];

            return array_shift($responses) ?? new MockResponse('', ['http_code' => 500]);
        });

        $configRepository = $this->createStub(IntegrationProviderConfigRepository::class);
        $configRepository->method('findOneByProvider')->willReturn(null);

        return new NextcloudDriver($client, new IntegrationUrlValidator(), $configRepository);
    }

    private function integration(): Integration
    {
        $integration = new Integration(new User(), Provider::Nextcloud, 'Home');
        $integration->baseUrl = 'https://cloud.example.com';
        $integration->username = 'alice';
        $integration->secret = 'app-password';

        return $integration;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Helper\SampleDocuments;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Office documents, spreadsheets and text open in the document viewer.
 *
 * The readers have tests of their own (tests/Service/Mail/Document). What is
 * pinned here is what only the page shows: that the file's words reach it
 * escaped, that a workbook's tabs switch sheets, that a file which will not
 * read says so instead of failing, and that the picture route serves
 * pictures and nothing else.
 */
final class AttachmentDocumentPreviewTest extends WebTestCase
{
    use SeedsMarkerFixtures;

    private KernelBrowser $client;
    private string $dir;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->em->getConnection()->beginTransaction();

        $this->user    = $this->seedUser();
        $this->account = $this->seedAccount();
        $this->inbox   = $this->seedLabel('Inbox', LabelRole::Inbox);

        $this->client->loginUser($this->user);

        $this->dir = static::getContainer()->getParameter('kernel.project_dir') . '/var/test-documents-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (true === $this->em->getConnection()->isTransactionActive()) {
            $this->em->getConnection()->rollBack();
        }

        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);

        parent::tearDown();
    }

    public function testAWordDocumentOpensAsAPage(): void
    {
        $part    = $this->part('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'report.docx', SampleDocuments::docx());
        $crawler = $this->client->request('GET', '/mail/attachment/' . $part->id . '/preview');

        self::assertResponseIsSuccessful();
        $page = $crawler->filter('#modal [data-document-page]');
        self::assertSame('Quarterly report', trim($page->filter('h1')->text()));
        self::assertSame('https://example.com/report', $page->filter('a[href^="https:"]')->attr('href'));
        self::assertSame(
            '/mail/attachment/' . $part->id . '/document-image?name=word/media/image1.png',
            urldecode((string) $page->filter('img')->attr('src')),
        );
    }

    /** No `|raw` anywhere: a document's text is text, whatever it says. */
    public function testTheDocumentsWordsAreEscaped(): void
    {
        $part    = $this->part('text/plain', 'notes.txt', '<script>alert("x")</script><b>not bold</b>');
        $crawler = $this->client->request('GET', '/mail/attachment/' . $part->id . '/preview');

        self::assertResponseIsSuccessful();
        self::assertSame(0, $crawler->filter('#modal script, #modal pre b')->count());
        self::assertSame('<script>alert("x")</script><b>not bold</b>', $crawler->filter('#modal [data-document-text]')->text());
    }

    public function testAWorkbookShowsItsTabsAndSwitchesSheets(): void
    {
        $part    = $this->part('application/octet-stream', 'budget.xlsx', SampleDocuments::xlsx());
        $crawler = $this->client->request('GET', '/mail/attachment/' . $part->id . '/preview');

        self::assertResponseIsSuccessful();
        self::assertSame(['Budget', 'Notes'], $crawler->filter('#modal nav a')->each(static fn ($a): string => trim($a->text())));
        self::assertStringContainsString('Budget 2027', $crawler->filter('#modal [data-document-sheet]')->text());

        $second = $crawler->filter('#modal nav a')->eq(1)->attr('href');
        self::assertSame('/mail/attachment/' . $part->id . '/preview?sheet=1', $second);

        $crawler = $this->client->request('GET', (string) $second);
        self::assertStringContainsString('Remember the milk', $crawler->filter('#modal [data-document-sheet]')->text());
        self::assertSame('page', $crawler->filter('#modal nav a')->eq(1)->attr('aria-current'));
    }

    public function testAFileThatWillNotReadSaysSo(): void
    {
        $part    = $this->part('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'broken.docx', 'not a zip at all');
        $crawler = $this->client->request('GET', '/mail/attachment/' . $part->id . '/preview');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('could not be shown here', $crawler->filter('#modal')->text());
        self::assertSame(1, $crawler->filter('#modal a[download]')->count());
    }

    public function testThePictureRouteServesAPictureInTheSandbox(): void
    {
        $part = $this->part('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'report.docx', SampleDocuments::docx());

        $this->client->request('GET', '/mail/attachment/' . $part->id . '/document-image', ['name' => 'word/media/image1.png']);
        $response = $this->client->getResponse();

        self::assertResponseIsSuccessful();
        self::assertSame(SampleDocuments::png(), $response->getContent());
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->headers->get('Content-Security-Policy'));
    }

    public function testThePictureRouteServesNothingElse(): void
    {
        $docx = $this->part('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'report.docx', SampleDocuments::docx());
        $text = $this->part('text/plain', 'notes.txt', 'hello');

        foreach ([[$docx, 'word/document.xml'], [$docx, '../../etc/passwd'], [$text, 'word/media/image1.png']] as [$part, $name]) {
            $this->client->request('GET', '/mail/attachment/' . $part->id . '/document-image', ['name' => $name]);

            self::assertResponseStatusCodeSame(404, $name);
        }
    }

    public function testTheChipOffersTheViewer(): void
    {
        $part    = $this->part('text/csv', 'export.csv', SampleDocuments::csv());
        $crawler = $this->client->request('GET', '/mail/attachment/' . $part->id . '/preview');

        self::assertResponseIsSuccessful();
        self::assertSame('csv', $crawler->filter('#modal [data-document-preview]')->attr('data-document-preview'));
        self::assertStringContainsString('Miete; Januar', $crawler->filter('#modal [data-document-sheet]')->text());
    }

    public function testAPresentationOpensAsSlides(): void
    {
        $part    = $this->part('application/vnd.openxmlformats-officedocument.presentationml.presentation', 'deck.pptx', SampleDocuments::pptx());
        $crawler = $this->client->request('GET', '/mail/attachment/' . $part->id . '/preview');

        self::assertResponseIsSuccessful();
        $slides = $crawler->filter('#modal [data-document-slide]');
        self::assertCount(2, $slides);
        self::assertSame('Launch plan', trim($slides->eq(0)->filter('h2')->text()));
        self::assertStringContainsString('Mention the budget.', $slides->eq(0)->filter('[data-document-notes]')->text());
        self::assertSame('Slide 3', $slides->eq(1)->attr('aria-label'));

        // Its picture comes through the same route as a Word document's.
        $this->client->request('GET', '/mail/attachment/' . $part->id . '/document-image', ['name' => 'ppt/media/image1.png']);
        self::assertResponseIsSuccessful();
    }

    public function testAZipArchiveIsListed(): void
    {
        $part    = $this->part('application/zip', 'files.zip', SampleDocuments::archive());
        $crawler = $this->client->request('GET', '/mail/attachment/' . $part->id . '/preview');

        self::assertResponseIsSuccessful();
        $listing = $crawler->filter('#modal [data-document-archive]');
        self::assertStringContainsString('6 files', $listing->text());
        self::assertStringContainsString('Password-protected', $listing->text());
        self::assertSame(1, $listing->filter('[data-archive-folder]')->count(), 'Invoices/2026 in one row');
        self::assertStringNotContainsString('__MACOSX', $listing->text());

        // Nothing inside an archive is served, pictures included.
        $this->client->request('GET', '/mail/attachment/' . $part->id . '/document-image', ['name' => 'readme.txt']);
        self::assertResponseStatusCodeSame(404);
    }

    private function part(string $contentType, string $filename, string $bytes): MessagePart
    {
        /** @var Message $message */
        $message = $this->thread('Mit Anhang')->messages->first();

        $name = bin2hex(random_bytes(4));
        file_put_contents($this->dir . '/' . $name, $bytes);

        $part              = new MessagePart();
        $part->contentType = $contentType;
        $part->filename    = $filename;
        $part->disposition = 'attachment';
        $part->isInline    = false;
        $part->size        = strlen($bytes);
        $part->storagePath = 'var/' . basename($this->dir) . '/' . $name;

        $message->addMessagePart($part);
        $this->em->persist($part);
        $this->em->flush();

        return $part;
    }
}

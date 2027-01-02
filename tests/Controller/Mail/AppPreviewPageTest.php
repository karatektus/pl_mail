<?php

declare(strict_types=1);

namespace App\Tests\Controller\Mail;

use App\Domain\Enum\Mail\LabelRole;
use App\Domain\Helper\SampleDocuments;
use App\Entity\Mail\Message;
use App\Entity\Mail\MessagePart;
use App\Service\Mail\Document\AppPreviewGrant;
use App\Tests\Support\Mail\SeedsMarkerFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * The attachment viewer's page for an app's WebView (#1404).
 *
 * The claims: a grant opens its page with no session at all, and hands the
 * WebView no cookie; the page is the web viewer's drawing, pictures and sheet
 * tabs included, carrying the app's choices along; and a grant that is
 * forged, expired, or for somebody who may no longer read the mailbox is the
 * same 404 on every route.
 */
final class AppPreviewPageTest extends WebTestCase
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

        $this->dir = static::getContainer()->getParameter('kernel.project_dir') . '/var/test-app-preview-' . bin2hex(random_bytes(4));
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

    public function testAGrantOpensThePageWithoutASession(): void
    {
        $part    = $this->part('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'report.docx', SampleDocuments::docx());
        $grant   = $this->grant($part);
        $crawler = $this->client->request('GET', '/app-preview/' . $grant, ['theme' => 'dark', 'textSize' => 130]);

        self::assertResponseIsSuccessful();
        self::assertSame([], $this->client->getResponse()->headers->getCookies(), 'no session for the WebView');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        self::assertSame('Quarterly report', trim($crawler->filter('[data-document-page] h1')->text()));
        self::assertStringContainsString('dark', (string) $crawler->filter('html')->attr('class'));
        self::assertStringContainsString('zoom: 130%', (string) $crawler->filter('[data-app-preview]')->attr('style'));
        self::assertSame(0, $crawler->filter('a[download]')->count(), 'the app has its own download button');

        $src = urldecode((string) $crawler->filter('[data-document-page] img')->attr('src'));
        self::assertSame('/app-preview/' . $grant . '/image?name=word/media/image1.png', $src);

        $this->client->request('GET', $src);
        self::assertResponseIsSuccessful();
        self::assertSame(SampleDocuments::png(), $this->client->getResponse()->getContent());
        self::assertSame("default-src 'none'; sandbox", $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testTheSheetTabsKeepTheAppsChoices(): void
    {
        $part    = $this->part('application/octet-stream', 'budget.xlsx', SampleDocuments::xlsx());
        $grant   = $this->grant($part);
        $crawler = $this->client->request('GET', '/app-preview/' . $grant, ['theme' => 'light', 'lang' => 'de']);

        self::assertResponseIsSuccessful();
        self::assertSame('de', $crawler->filter('html')->attr('lang'));

        $second = (string) $crawler->filter('nav a')->eq(1)->attr('href');
        parse_str((string) parse_url($second, PHP_URL_QUERY), $query);
        self::assertSame(['theme' => 'light', 'lang' => 'de', 'sheet' => '1'], $query);
        self::assertNull($crawler->filter('nav a')->eq(1)->attr('data-turbo-frame'));

        $crawler = $this->client->request('GET', $second);
        self::assertStringContainsString('Remember the milk', $crawler->filter('[data-document-sheet]')->text());
    }

    public function testAForgedOrExpiredGrantIsNotFound(): void
    {
        $part  = $this->part('text/plain', 'notes.txt', 'hello');
        $grant = $this->grant($part);

        $forged = preg_replace('/\.(\d+)\./', '.' . ($part->id + 1) . '.', $grant, 1);
        self::assertNotSame($grant, $forged);

        foreach ([$forged, 'nonsense', $grant . '0'] as $bad) {
            $this->client->request('GET', '/app-preview/' . $bad);
            self::assertResponseStatusCodeSame(404, (string) $bad);
        }

        $clock = new MockClock();
        $clock->modify(sprintf('+%d seconds', AppPreviewGrant::LIFETIME + 1));
        $late = new AppPreviewGrant($clock, (string) static::getContainer()->getParameter('kernel.secret'));

        self::assertNull($late->read($grant), 'expired');
    }

    public function testAccessTakenAwayEndsTheGrantOnItsNextRequest(): void
    {
        $part  = $this->part('text/plain', 'notes.txt', 'hello');
        $grant = $this->grant($part);

        $this->client->request('GET', '/app-preview/' . $grant);
        self::assertResponseIsSuccessful();

        $this->user->deactivatedAt = new \DateTimeImmutable();
        $this->em->flush();

        $this->client->request('GET', '/app-preview/' . $grant);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnotherPersonsGrantDoesNotOpenThisPersonsMail(): void
    {
        $part     = $this->part('text/plain', 'notes.txt', 'hello');
        $stranger = $this->seedUser();
        $grant    = static::getContainer()->get(AppPreviewGrant::class)->mint((int) $stranger->id, (int) $part->id);

        $this->client->request('GET', '/app-preview/' . $grant);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/app-preview/' . $grant . '/image', ['name' => 'x.png']);
        self::assertResponseStatusCodeSame(404);
    }

    private function grant(MessagePart $part): string
    {
        return static::getContainer()->get(AppPreviewGrant::class)->mint((int) $this->user->id, (int) $part->id);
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

<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Domain\Enum\Theme\FontFamily;
use App\Domain\Helper\CustomFontStorage;
use App\Entity\Embeddable\Appearance;
use App\Entity\User\User;
use App\Repository\User\User\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A font of the user's own as the interface typeface (#1378).
 *
 * The whole round trip, because each step reads what the one before wrote:
 * the upload is checked by its bytes and worn, it is served to its owner and
 * no one else, the layout declares it and puts it in front of the face
 * underneath, picking a family takes it off and keeps it, and removing it
 * takes the file and the declaration away.
 *
 * The file uploaded is the Google Sans the app ships, a real variable WOFF 2,
 * so the layout's weight range is checked against a font that has one; a
 * static font is a directory built here, as FontFileTest builds it.
 */
final class CustomFontTest extends WebTestCase
{
    private const string EMAIL = 'e2e@plmail.test';

    /** A second seeded user, for asking about somebody else's font. */
    private const string OTHER_EMAIL = 'e2e-admin@plmail.test';

    private KernelBrowser $client;
    private CustomFontStorage $fonts;
    private string $scratch;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();

        $this->fonts   = static::getContainer()->get(CustomFontStorage::class);
        $this->scratch = sys_get_temp_dir() . '/plmail-custom-font-' . bin2hex(random_bytes(4));
        mkdir($this->scratch);

        $this->reset();
    }

    protected function tearDown(): void
    {
        $this->reset();

        array_map('unlink', glob($this->scratch . '/*') ?: []);
        rmdir($this->scratch);

        parent::tearDown();
    }

    public function testAnUploadIsWornAndServedToItsOwner(): void
    {
        $user = $this->signIn();

        $this->uploadFont($this->googleSans(), 'Inter Display.woff2');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('"plMail own font", ', (string) $this->json()['stack']);

        $user = $this->reload($user);
        $name = $user->appearance->customFont();

        self::assertNotNull($name, 'uploading a font is choosing it');
        self::assertStringEndsWith('.woff2', $name);
        self::assertSame('Inter Display', $user->appearance->fontCustomName);
        self::assertTrue($user->appearance->fontCustomVariable);

        $this->client->request('GET', '/settings/appearance/font/' . $name);
        self::assertResponseIsSuccessful();

        $headers = $this->client->getResponse()->headers;
        self::assertSame('font/woff2', $headers->get('Content-Type'));
        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('private', (string) $headers->get('Cache-Control'));
        self::assertStringContainsString('immutable', (string) $headers->get('Cache-Control'));
    }

    /**
     * The layout declares the font and the stack names it first, with the
     * face underneath behind it for whatever it lacks; the pane offers it as
     * the chosen option.
     */
    public function testTheLayoutDeclaresTheFontInFrontOfTheFaceUnderneath(): void
    {
        $user = $this->signIn();
        $user->appearance->fontFamily = FontFamily::Serif;
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->uploadFont($this->googleSans(), 'font.woff2');
        $name = (string) $this->reload($user)->appearance->fontCustom;

        $crawler = $this->client->request('GET', '/settings/appearance');
        self::assertResponseIsSuccessful();

        $styles = implode("\n", $crawler->filter('head style')->each(static fn ($node) => $node->text()));
        self::assertStringContainsString('font-family: "plMail own font"', $styles);
        self::assertStringContainsString('url("/settings/appearance/font/' . $name . '") format("woff2")', $styles);
        self::assertStringContainsString('font-weight: 100 900', $styles, 'a variable font is declared for its whole range');

        self::assertStringContainsString(
            '--app-font-family:"plMail own font", ' . FontFamily::Serif->stack(),
            html_entity_decode((string) $crawler->filter('html')->attr('style')),
        );

        $option = $crawler->filter('input[name="fontFamily"][value="custom"]');
        self::assertCount(1, $option);
        self::assertNotNull($option->attr('checked'), 'the uploaded font is the option chosen');
    }

    /** A static file is declared for its one weight, so bold is synthesised. */
    public function testAStaticFontIsDeclaredForOneWeight(): void
    {
        $this->signIn();

        $this->uploadFont(self::staticTrueType(), 'Regular.ttf');
        self::assertResponseIsSuccessful();

        $crawler = $this->client->request('GET', '/settings/appearance');
        $styles  = implode("\n", $crawler->filter('head style')->each(static fn ($node) => $node->text()));

        self::assertStringContainsString('format("truetype")', $styles);
        self::assertStringContainsString('font-weight: 400;', $styles);
    }

    /** A real family takes the font off, and keeps it to come back to. */
    public function testPickingAFamilyTakesTheFontOffButKeepsIt(): void
    {
        $user = $this->signIn();
        $this->uploadFont($this->googleSans(), 'font.woff2');

        $this->saveFamily('monospace');

        $user = $this->reload($user);
        self::assertNull($user->appearance->customFont());
        self::assertNotNull($user->appearance->fontCustom);
        self::assertSame(FontFamily::Monospace, $user->appearance->fontFamily);
        self::assertSame(FontFamily::Monospace->stack(), $user->appearance->fontStack());

        $this->saveFamily(Appearance::CUSTOM_FONT);

        self::assertNotNull($this->reload($user)->appearance->customFont(), 'and picking it again wears it again');
    }

    /** Without an upload, `custom` names nothing and changes nothing. */
    public function testCustomWithoutAnUploadIsIgnored(): void
    {
        $user = $this->signIn();

        $this->saveFamily(Appearance::CUSTOM_FONT);

        $user = $this->reload($user);
        self::assertFalse($user->appearance->fontCustomActive);
        self::assertSame(FontFamily::System, $user->appearance->fontFamily);
    }

    /** An exported theme names the face underneath, never the file. */
    public function testAThemeExportDoesNotCarryTheFont(): void
    {
        $user = $this->signIn();
        $user->appearance->fontFamily = FontFamily::Grotesk;
        static::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->uploadFont($this->googleSans(), 'font.woff2');

        $this->client->request('GET', '/settings/appearance/export');
        $export = (string) $this->client->getResponse()->getContent();

        self::assertSame('grotesk', json_decode($export, true)['fontFamily']);
        self::assertStringNotContainsString('woff2', $export);
    }

    public function testRemovingTheFontForgetsTheFile(): void
    {
        $user = $this->signIn();
        $this->uploadFont($this->googleSans(), 'font.woff2');
        $name = (string) $this->reload($user)->appearance->fontCustom;

        $this->client->request('POST', '/settings/appearance/font/remove', server: ['HTTP_X_CSRF_TOKEN' => $this->token()]);
        self::assertResponseIsSuccessful();
        self::assertSame(FontFamily::System->stack(), $this->json()['stack']);

        $user = $this->reload($user);
        self::assertNull($user->appearance->fontCustom);
        self::assertFalse($user->appearance->fontCustomActive);
        self::assertNull($this->fonts->pathFor((string) $user->id, $name));

        $this->client->request('GET', '/settings/appearance/font/' . $name);
        self::assertResponseStatusCodeSame(404);

        $crawler = $this->client->request('GET', '/settings/appearance');
        self::assertCount(0, $crawler->filter('input[name="fontFamily"][value="custom"]'));
        self::assertStringNotContainsString('plMail own font', implode("\n", $crawler->filter('head style')->each(static fn ($node) => $node->text())));
    }

    /** Only the name on the user's row is served, even when it is well formed. */
    public function testOnlyTheOwnersCurrentFontIsServed(): void
    {
        $user = $this->signIn();
        $this->uploadFont($this->googleSans(), 'font.woff2');
        $name = (string) $this->reload($user)->appearance->fontCustom;

        $this->client->request('GET', '/settings/appearance/font/' . str_repeat('0', 16) . '.woff2');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/settings/appearance/font/' . str_replace('.woff2', '.ttf', $name));
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * Somebody else asking for the owner's font by its exact name is not
     * served it: the file is looked for among the caller's own, and only
     * under the name on the caller's own row. The access sweep names this
     * route as the caller's own for that reason.
     */
    public function testSomebodyElseIsNotServedTheOwnersFont(): void
    {
        $user = $this->signIn();
        $this->uploadFont($this->googleSans(), 'font.woff2');
        $name = (string) $this->reload($user)->appearance->fontCustom;

        $other = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::OTHER_EMAIL]);

        if (false === $other instanceof User) {
            self::markTestSkipped('run `app:test:seed-user` for the administrator first');
        }

        $this->client->loginUser($other);
        $this->client->request('GET', '/settings/appearance/font/' . $name);
        self::assertResponseStatusCodeSame(404);
    }

    /** What is not a font is refused with a sentence, and nothing is kept. */
    public function testAFileThatIsNotAFontIsRefused(): void
    {
        $user = $this->signIn();

        $this->uploadFont("\x89PNG\r\n\x1a\n" . str_repeat("\x00", 64), 'font.woff2');
        self::assertResponseStatusCodeSame(422);
        self::assertNotEmpty($this->json()['message'] ?? null);

        $user = $this->reload($user);
        self::assertNull($user->appearance->fontCustom);
        self::assertFalse($user->appearance->fontCustomActive);
    }

    public function testTheUploadNeedsTheToken(): void
    {
        $this->signIn();

        $this->uploadFont($this->googleSans(), 'font.woff2', 'not-the-token');

        self::assertResponseStatusCodeSame(403);
    }

    private function uploadFont(string $bytes, string $filename, ?string $token = null): void
    {
        $path = $this->scratch . '/font-' . bin2hex(random_bytes(3));
        file_put_contents($path, $bytes);

        $this->client->request(
            'POST',
            '/settings/appearance/font',
            files: ['font' => new UploadedFile($path, $filename, 'application/octet-stream', test: true)],
            server: ['HTTP_X_CSRF_TOKEN' => $token ?? $this->token()],
        );
    }

    private function saveFamily(string $value): void
    {
        $this->client->request('POST', '/settings/appearance', server: [
            'HTTP_X_CSRF_TOKEN' => $this->token(),
            'CONTENT_TYPE'      => 'application/json',
        ], content: json_encode(['fontFamily' => $value], JSON_THROW_ON_ERROR));

        self::assertResponseIsSuccessful();
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        return (array) json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function googleSans(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/assets/fonts/google-sans.latin.woff2');
    }

    /** A TrueType directory with no fvar; the browser is not asked to draw it. */
    private static function staticTrueType(): string
    {
        $bytes = "\x00\x01\x00\x00" . pack('nnnn', 3, 0, 0, 0);

        foreach (['cmap', 'glyf', 'head'] as $tag) {
            $bytes .= $tag . pack('NNN', 0, 0, 0);
        }

        return $bytes;
    }

    /** The layout's `ajax` token, as the page sends it. */
    private function token(): string
    {
        return (string) $this->client->request('GET', '/settings/appearance')
            ->filter('meta[name="csrf-token"]')->attr('content');
    }

    private function reset(): void
    {
        $user = $this->user();

        $this->fonts->deleteAllFor((string) $user->id);

        $user->appearance->fontCustom         = null;
        $user->appearance->fontCustomName     = null;
        $user->appearance->fontCustomVariable = false;
        $user->appearance->fontCustomActive   = false;
        $user->appearance->fontFamily         = FontFamily::System;

        static::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function signIn(): User
    {
        $user = $this->user();
        $this->client->loginUser($user);

        return $user;
    }

    private function reload(User $user): User
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        $fresh = $em->find(User::class, $user->id);
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    private function user(): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::EMAIL]);

        if (false === $user instanceof User) {
            self::markTestSkipped('run `app:test:seed-user` first');
        }

        return $user;
    }
}

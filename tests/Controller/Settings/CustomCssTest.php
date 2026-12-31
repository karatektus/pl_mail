<?php

declare(strict_types=1);

namespace App\Tests\Controller\Settings;

use App\Domain\Enum\Theme\BackgroundKind;
use App\Domain\Enum\Theme\Theme;
use App\Entity\Embeddable\Appearance;
use App\Entity\System\DefaultLook;
use App\Entity\User\User;
use App\Repository\System\DefaultLook\DefaultLookRepository;
use App\Repository\User\User\UserRepository;
use App\Service\Appearance\DefaultLooks;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Custom CSS and the default look (#1304): whose page wears the CSS, the page
 * that never does, and what a new account is given.
 */
final class CustomCssTest extends WebTestCase
{
    private const string ADMIN_EMAIL = 'e2e-admin@plmail.test';
    private const string CSS         = '#sidebar { color: hotpink; }';

    private KernelBrowser $client;
    private Connection $connection;
    /** @var list<string> */
    private array $directories = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->client->loginUser($this->user());

        $this->connection = static::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
        $this->connection->executeStatement('DELETE FROM default_look');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        new Filesystem()->remove($this->directories);

        parent::tearDown();
    }

    public function testSavedCssIsOnEveryPageButTheOneItIsEditedOn(): void
    {
        $this->save(self::CSS);
        self::assertResponseIsSuccessful();

        $href = $this->stylesheet('/mail/inbox');
        self::assertNotNull($href);
        self::assertSame($href, $this->stylesheet('/settings/appearance'));

        $this->client->request('GET', $href);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/css; charset=UTF-8');
        self::assertStringContainsString('immutable', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame(self::CSS, $this->client->getResponse()->getContent());

        self::assertNull($this->stylesheet('/settings/custom-css'));
        self::assertNull($this->stylesheet('/settings/custom-css?q=css'));
        self::assertStringContainsString(self::CSS, $this->client->getCrawler()->filter('#custom-css')->text(normalizeWhitespace: false));

        $this->client->request('GET', '/settings/custom-css/000000000000.css');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testAnEmptyFieldTakesItOff(): void
    {
        $this->save(self::CSS);
        $this->save("  \n");

        self::assertNull($this->user()->appearance->customCss);
        self::assertNull($this->stylesheet('/mail/inbox'));
    }

    public function testCssThatLoadsSomethingIsRefusedAndTheOldStays(): void
    {
        $this->save(self::CSS);
        $this->save('a { background: url(https://example.org/x.png); }');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('@import', (string) $this->client->getResponse()->getContent());
        self::assertSame(self::CSS, $this->user()->appearance->customCss);
    }

    public function testSavingNeedsTheToken(): void
    {
        $this->client->request('POST', '/settings/custom-css/save', content: '{"css":"a{}"}');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAThemeFileDoesNotCarryIt(): void
    {
        $this->save(self::CSS);
        $this->client->request('GET', '/settings/appearance/export');

        self::assertStringNotContainsString('hotpink', (string) $this->client->getResponse()->getContent());
    }

    public function testANewAccountStartsWithTheAdministratorsLookPictureAndCss(): void
    {
        $admin                             = $this->user();
        $admin->appearance->theme          = Theme::Ember;
        $admin->appearance->customCss      = self::CSS;
        $admin->appearance->backgroundKind = BackgroundKind::Custom;
        $admin->appearance->backgroundFile = 'custom-css-test.png';
        $admin->messageList->avatars       = false;
        $source                            = $this->directory((string) $admin->id) . '/custom-css-test.png';
        new Filesystem()->dumpFile($source, 'picture');
        static::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->adminForm('mine');
        self::assertResponseIsSuccessful();

        $look = $this->look();
        self::assertNotNull($look?->backgroundFile);
        self::assertFileExists($this->directory('default') . '/' . $look->backgroundFile);

        $user = $this->newUser();
        static::getContainer()->get(DefaultLooks::class)->dress($user);
        $this->directories[] = $this->directory((string) $user->id);

        self::assertSame(Theme::Ember, $user->appearance->theme);
        self::assertSame(self::CSS, $user->appearance->customCss);
        self::assertFalse($user->messageList->avatars);
        self::assertSame(BackgroundKind::Custom, $user->appearance->backgroundKind);
        self::assertNotSame($look->backgroundFile, $user->appearance->backgroundFile, 'a copy of their own');
        self::assertStringEqualsFile($this->directory((string) $user->id) . '/' . $user->appearance->backgroundFile, 'picture');

        // Theirs from here on: taking the default away changes nobody.
        $this->adminForm('forget');
        self::assertNull($this->look());
        self::assertFileDoesNotExist($this->directory('default') . '/' . $look->backgroundFile);
        self::assertSame(Theme::Ember, $user->appearance->theme);

        new Filesystem()->remove($source);
    }

    public function testResetGivesTheDefaultLookAndLeavesTheirCss(): void
    {
        $em               = static::getContainer()->get(EntityManagerInterface::class);
        $look             = new DefaultLook();
        $look->appearance = [...new Appearance()->toArray(), 'theme' => 'ember'];
        $look->customCss  = 'a { color: green; }';
        $look->backgroundFile = 'custom-css-default.png';
        new Filesystem()->dumpFile($default = $this->directory('default') . '/custom-css-default.png', 'new');
        new Filesystem()->dumpFile($old = $this->directory((string) $this->user()->id) . '/custom-css-old.png', 'old');
        $this->user()->appearance->backgroundFile = 'custom-css-old.png';
        $em->persist($look);
        $em->flush();

        $this->save(self::CSS);
        $this->client->jsonRequest('POST', '/settings/appearance/reset', server: ['HTTP_X_CSRF_TOKEN' => $this->token()]);

        self::assertResponseIsSuccessful();
        self::assertSame(Theme::Ember, $this->user()->appearance->theme);
        self::assertSame(self::CSS, $this->user()->appearance->customCss);

        $picture = $this->directory((string) $this->user()->id) . '/' . $this->user()->appearance->backgroundFile;
        self::assertStringEqualsFile($picture, 'new');
        self::assertFileDoesNotExist($old, 'one background is kept for each person, as after an upload');
        self::assertFileExists($default);
        new Filesystem()->remove([$picture, $default]);
    }

    public function testTheAdministratorEditsTheDefaultCssAndABadOneIsShownAgain(): void
    {
        $this->adminForm('css', self::CSS);
        self::assertResponseIsSuccessful();
        self::assertSame(self::CSS, $this->look()?->customCss);

        $this->adminForm('css', '@import "x.css";');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('@import "x.css";', $this->client->getCrawler()->filter('textarea[name=css]')->text(normalizeWhitespace: false));
        self::assertSame(self::CSS, $this->look()->customCss);

        // Offered to everybody on their own page, and put on nobody.
        $this->client->request('GET', '/settings/custom-css');
        self::assertSelectorExists('[data-action="settings--custom-css#insertDefault"]');
        self::assertNull($this->user()->appearance->customCss);
    }

    private function save(string $css): void
    {
        $this->client->jsonRequest('POST', '/settings/custom-css/save', ['css' => $css], ['HTTP_X_CSRF_TOKEN' => $this->token()]);
    }

    private function token(): string
    {
        return (string) $this->client->request('GET', '/settings/custom-css')->filter('meta[name="csrf-token"]')->attr('content');
    }

    private function adminForm(string $action, string $css = ''): void
    {
        $token = $this->client->request('GET', '/admin/default-look')->filter('input[name=_token]')->attr('value');
        $this->client->request('POST', '/admin/default-look', ['_token' => $token, 'action' => $action, 'css' => $css]);
    }

    private function stylesheet(string $url): ?string
    {
        $link = $this->client->request('GET', $url)->filter('link[rel=stylesheet][href*="/settings/custom-css/"]');
        self::assertResponseIsSuccessful();

        return 0 === $link->count() ? null : $link->attr('href');
    }

    private function look(): ?DefaultLook
    {
        return static::getContainer()->get(DefaultLookRepository::class)->current();
    }

    private function directory(string $name): string
    {
        return sprintf('%s/var/uploads/backgrounds/%s', static::getContainer()->getParameter('kernel.project_dir'), $name);
    }

    private function newUser(): User
    {
        $user            = new User();
        $user->email     = uniqid('custom-css-', true) . '@example.test';
        $user->nameFirst = 'New';
        $user->nameLast  = 'Person';
        $user->roles     = ['ROLE_USER'];
        $user->password  = 'x';

        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();

        return $user;
    }

    private function user(): User
    {
        $user = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => self::ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Service\Appearance;

use App\Domain\Enum\Theme\Theme;
use App\Entity\Embeddable\Appearance;
use App\Entity\User\User;
use App\Service\Appearance\AppearanceRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Twig\Environment;

/**
 * The dark reading pane switch (#230), as far as the server takes it.
 *
 * The server's part is small on purpose: it stores the switch, puts the
 * class app.css keys the dark sheet on, and tells the message frame whether
 * to START dark, so a dark theme does not flash a white message before the
 * page has said so. What each message looks like is the frame's (browser
 * spec tests/e2e/message-dark-reading.spec.ts).
 */
final class DarkReadingTest extends KernelTestCase
{
    public function testItIsOnFromTheStart(): void
    {
        self::assertTrue(new Appearance()->darkReading);
    }

    /**
     * The settings pane posts every field as the string in its DOM node, and
     * "0" is truthy to PHP's cast.
     */
    public function testTheSettingsPanesZeroTurnsItOff(): void
    {
        self::assertFalse(new Appearance()->applyArray(['darkReading' => '0'])->darkReading);
        self::assertTrue(new Appearance()->applyArray(['darkReading' => '0'])->applyArray(['darkReading' => '1'])->darkReading);
    }

    public function testAnExportedThemeCarriesIt(): void
    {
        $source              = new Appearance();
        $source->darkReading = false;

        self::assertFalse(new Appearance()->applyArray($source->toArray())->darkReading);
    }

    public function testThePageCarriesTheClassOnlyWhileItIsOn(): void
    {
        self::bootKernel();
        $renderer = static::getContainer()->get(AppearanceRenderer::class);

        $appearance        = new Appearance();
        $appearance->theme = Theme::Dark;

        self::assertContains('dark-reading', explode(' ', $renderer->htmlClass($appearance)));

        $appearance->darkReading = false;

        self::assertNotContains('dark-reading', explode(' ', $renderer->htmlClass($appearance)));
    }

    /**
     * @return iterable<string, array{Theme, bool, ?string}>
     */
    public static function startingStates(): iterable
    {
        yield 'a dark theme'                  => [Theme::Dark, true, 'on'];
        yield 'a dark logo theme'             => [Theme::Twilight, true, 'on'];
        yield 'System, decided in the frame'  => [Theme::System, true, 'auto'];
        yield 'a light theme'                 => [Theme::Paper, true, null];
        yield 'a dark theme with it off'      => [Theme::Nord, false, null];
        yield 'System with it off'            => [Theme::System, false, null];
    }

    #[DataProvider('startingStates')]
    public function testTheFrameStartsDarkOnlyWhereTheSheetWillBe(Theme $theme, bool $on, ?string $expected): void
    {
        self::bootKernel();

        $user                          = new User();
        $user->appearance->theme       = $theme;
        $user->appearance->darkReading = $on;

        static::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken($user, 'main', $user->getRoles()),
        );

        $html = static::getContainer()->get(Environment::class)->render('mail/_frame_document.html.twig', [
            'render' => ['csp' => "default-src 'none'", 'frameScript' => ''],
            'body'   => '<p>Hello</p>',
        ]);

        self::assertSame(1, preg_match('/<html([^>]*)>/', $html, $root));

        if (null === $expected) {
            self::assertStringNotContainsString('data-plmail-dark', $root[1]);
        } else {
            self::assertStringContainsString(sprintf('data-plmail-dark="%s"', $expected), $root[1]);
        }
    }

    public function testASenderShownAsSentStartsTheFrameAsSent(): void
    {
        self::bootKernel();
        $twig = static::getContainer()->get(Environment::class);

        $html = static fn (bool $asSent): string => $twig->render('mail/_frame_document.html.twig', [
            'render' => ['csp' => "default-src 'none'", 'frameScript' => '', 'startsAsSent' => $asSent],
            'body'   => '<p>Hello</p>',
        ]);

        self::assertSame(1, preg_match('/<html([^>]*)>/', $html(true), $root));
        self::assertStringContainsString('data-plmail-as-sent', $root[1]);

        self::assertSame(1, preg_match('/<html([^>]*)>/', $html(false), $root));
        self::assertStringNotContainsString('data-plmail-as-sent', $root[1]);
    }

    public function testStopNamesTheDomainWhenItWouldTakeTheDomainOff(): void
    {
        self::bootKernel();
        $twig    = static::getContainer()->get(Environment::class);
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get(RequestStack::class)->push($request);

        $html = static fn (?string $stopDomain): string => $twig->render('mail/_dark_reading_toggle.html.twig', [
            'render'  => [
                'startsAsSent'          => true,
                'shownAsSentBy'         => 'news@shop.example',
                'shownAsSentDomain'     => null,
                'shownAsSentByPattern'  => false,
                'shownAsSentStopDomain' => $stopDomain,
                'inSpam'                => false,
                'trustableDomain'       => 'shop.example',
            ],
            'message' => ['id' => 1, 'fromAddress' => 'news@shop.example'],
        ]);

        self::assertSame(1, preg_match('/data-testid="dark-reading-forget"[^>]*>(.*?)<\/button>/s', $html('shop.example'), $stop));
        self::assertSame('Stop showing everyone at shop.example as sent', trim($stop[1]));

        self::assertSame(1, preg_match('/data-testid="dark-reading-forget"[^>]*>(.*?)<\/button>/s', $html(null), $stop));
        self::assertSame('Stop showing as sent', trim($stop[1]));
    }
}

<?php

declare(strict_types=1);

namespace App\Twig;

use App\Domain\Helper\AppIconStorage;
use App\Domain\Helper\CustomFontStorage;
use App\Domain\Helper\CustomLogoStorage;
use App\Domain\Helper\FontFile;
use App\Entity\Embeddable\Appearance;
use Symfony\Component\HttpFoundation\RequestStack;
use App\Infrastructure\Event\Subscriber\AppearanceCookieSubscriber;
use App\Entity\User\User;
use App\Service\Appearance\AppearanceRenderer;
use App\Service\Appearance\BackgroundResolver;
use App\Service\Appearance\LogoIcons;
use App\Repository\System\DefaultLook\DefaultLookRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class AppearanceExtension extends AbstractExtension
{
    public function __construct(
        private readonly Security              $security,
        private readonly AppearanceRenderer    $renderer,
        /*
         * Exposed so the settings panel can render each background tile's
         * `--app-bg` as the string the renderer would write for it. The rule
         * this serves is in settings--appearance: a live switch must land
         * exactly where a reload would, and the only way to guarantee that is
         * for both to come out of the same method.
         */
        private readonly BackgroundResolver    $backgrounds,
        // For the no-user case above: the cookie is the only place the theme
        // survives a request the firewall never ran for.
        private readonly RequestStack          $requests,
        // The icon URLs, spelled in one place with the drawing's version in
        // them — see LogoIcons for why every one of them carries it.
        private readonly LogoIcons             $logoIcons,
        // The installed app's PNGs, which the user's own browser draws (#141).
        private readonly AppIconStorage        $appIcons,
        // A logo of the user's own (#48).
        private readonly CustomLogoStorage     $customLogos,
        // A font of the user's own (#1378).
        private readonly CustomFontStorage     $customFonts,
        private readonly DefaultLookRepository $defaultLooks,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('appearance', $this->appearance(...)),
            new TwigFunction('appearance_class', $this->appearanceClass(...)),
            new TwigFunction('appearance_theme', $this->appearanceTheme(...)),
            new TwigFunction('appearance_motion', $this->appearanceMotion(...)),
            new TwigFunction('appearance_vars', $this->appearanceVars(...)),
            new TwigFunction('appearance_custom_css_url', $this->customCssUrl(...)),
            new TwigFunction('default_custom_css', fn (): ?string => $this->defaultLooks->current()?->customCss),
            new TwigFunction('appearance_app_theme_colours', $this->appThemeColours(...)),
            new TwigFunction('background_preset_css', $this->backgrounds->preset(...)),
            new TwigFunction('background_solid_css', $this->backgrounds->solid(...)),
            new TwigFunction('logo_icon_url', $this->logoIcons->url(...)),
            new TwigFunction('logo_favicon_url', $this->logoIcons->faviconUrl(...)),
            new TwigFunction('logo_url', $this->logoIcons->logoUrl(...)),
            new TwigFunction('logo_bleed_url', $this->logoIcons->bleedUrl(...)),
            new TwigFunction('logo_manifest_url', $this->logoIcons->manifestUrl(...)),
            new TwigFunction('logo_app_icon_url', $this->logoIcons->appIconUrl(...)),
            new TwigFunction('logo_custom_url', $this->logoIcons->customUrl(...)),
            new TwigFunction('logo_custom_manifest_url', $this->logoIcons->customManifestUrl(...)),
            new TwigFunction('logo_custom_app_icon_url', $this->logoIcons->customAppIconUrl(...)),
            new TwigFunction('logo_custom', $this->logoCustom(...)),
            new TwigFunction('font_custom', $this->fontCustom(...)),
            new TwigFunction('logo_current', $this->logoCurrent(...)),
            new TwigFunction('app_icons', $this->appIcons(...)),
        ];
    }

    public function appearance(): Appearance
    {
        $user = $this->security->getUser();

        if ($user instanceof User) {
            return $user->appearance;
        }

        // No user is not always "not signed in". An error page is rendered with
        // an empty token storage even for somebody who is: a 404 is thrown by
        // the router at priority 32 of kernel.request, before the firewall at
        // 8, so nothing has authenticated by the time the exception is handled.
        // Falling straight through to the defaults is what put a German user in
        // a beige "Papier" 404 while every other page was their own theme.
        //
        // The cookie is written on ordinary responses, where the user IS known
        // — see AppearanceCookieSubscriber, which also explains why the error
        // template cannot simply look the user up for itself.
        return AppearanceCookieSubscriber::appearanceFrom(
            $this->requests->getCurrentRequest()?->cookies->get(AppearanceCookieSubscriber::COOKIE),
        );
    }

    /**
     * The stylesheet the reader wrote (#1304), or null for none.
     *
     * Never on the page it is edited on. CSS can hide anything, the way back
     * to that page included; its address always opens it as plMail drew it.
     */
    public function customCssUrl(): ?string
    {
        $user    = $this->security->getUser();
        $version = true === $user instanceof User ? $user->appearance->customCssVersion() : null;
        $page    = $this->requests->getMainRequest()?->attributes;

        if (null === $version || ('app_settings_page' === $page?->get('_route') && 'custom-css' === $page->get('page'))) {
            return null;
        }

        return $this->urls->generate('app_custom_css_show', ['version' => $version]);
    }

    public function appearanceClass(): string
    {
        return $this->renderer->htmlClass($this->appearance());
    }

    public function appearanceTheme(): string
    {
        return $this->appearance()->theme->value;
    }

    /**
     * The motion tier, for `data-motion` on <html>.
     *
     * Server-rendered like the theme and for the same reason: a class the
     * browser only learns about once JavaScript has run is a first paint with
     * the wrong one, and for motion that means every element on the page
     * playing its entrance the instant the setting arrives.
     */
    public function appearanceMotion(): string
    {
        return $this->appearance()->motion->value;
    }

    /**
     * The installed app's `theme-color`s, as media query → colour (#589).
     *
     * Chrome paints an installed app's title bar, and with the title bar
     * hidden the strips behind the window buttons, in the page's theme-color.
     * In a tab that colour is the brand purple, which colours a phone's
     * browser bar and is right there; in the app it has to be the top bar's
     * own surface. The server cannot tell the two apart — the display mode is
     * the browser's — so it sends both, the app's under a `display-mode`
     * condition, and the browser takes the first tag whose media matches.
     * These go BEFORE the plain purple one for that reason.
     *
     * For System, the OS picks light or dark, so each app mode is sent twice,
     * once per colour scheme.
     *
     * Rendered rather than set from JavaScript after load: a Turbo visit
     * merges the next page's head, and a script's colour was replaced by the
     * server's purple on every link.
     *
     * @return array<string, string>
     */
    public function appThemeColours(): array
    {
        $modes    = ['standalone', 'minimal-ui', 'window-controls-overlay'];
        $surfaces = $this->appearance()->theme->surfaces();

        $media = static fn (?string $scheme): string => implode(', ', array_map(
            static fn (string $mode): string => sprintf('(display-mode: %s)', $mode)
                . (null === $scheme ? '' : sprintf(' and (prefers-color-scheme: %s)', $scheme)),
            $modes,
        ));

        if (null === $surfaces['dark']) {
            return [$media(null) => $surfaces['light']];
        }

        return [
            $media('dark')  => $surfaces['dark'],
            $media('light') => $surfaces['light'],
        ];
    }

    public function appearanceVars(): string
    {
        $user = $this->security->getUser();

        return $this->renderer->cssVariables(
            $this->appearance(),
            true === $user instanceof User ? $user->id : null,
        );
    }

    /**
     * The signed-in user's installed-app icons: the key their URLs carry, and
     * whether the PNGs for the current choice still have to be drawn (a choice
     * made before this existed, or a deploy that changed the drawing). Null
     * for nobody: a page without a user links the static wax seal.
     *
     * @return array{key: string, missing: bool}|null
     */
    public function appIcons(): ?array
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return null;
        }

        $appearance = $user->appearance;
        $custom     = $this->logoCustom();

        return [
            'key'     => $this->appIcons->keyFor((string) $user->id),
            'missing' => false === $this->appIcons->has(
                (string) $user->id,
                null === $custom
                    ? LogoIcons::choice($appearance->effectiveLogoMotif(), $appearance->effectiveLogoPaint())
                    : LogoIcons::customChoice($custom),
                $this->logoIcons->version(),
            ),
        ];
    }

    /**
     * The signed-in user's uploaded logo (#48) — its hash — when they have
     * one, whether or not it is the one worn; null otherwise.
     *
     * Only when the file is there. A user restored from a backup, or one whose
     * storage was lost, still has the hash on their row, and a page that
     * linked it would be a page with a broken tab icon; without the file the
     * motif kept underneath is what they wear.
     */
    public function logoCustom(bool $worn = true): ?string
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return null;
        }

        $hash = true === $worn ? $user->appearance->customLogo() : $user->appearance->logoCustom;

        return null !== $hash && true === $this->customLogos->has((string) $user->id, $hash) ? $hash : null;
    }

    /**
     * The signed-in user's uploaded font (#1378), whether or not it is the
     * face worn, or null when they have none.
     *
     * Only when the file is there, for the reason logoCustom() gives: a row
     * restored without its storage keeps the name, and a rule pointing at a
     * missing file is a request that fails on every page. Without the rule the
     * stack falls through to the face underneath.
     *
     * The layout declares it whenever there is one, worn or not. Declaring a
     * face downloads nothing; the browser fetches it when text in that family
     * is drawn, which is everywhere while it is worn and, while it is not,
     * only the Typeface option on the settings page, drawn in its own face.
     *
     * @return array{family: string, url: string, format: string, variable: bool, name: string|null, worn: bool}|null
     */
    public function fontCustom(): ?array
    {
        $user = $this->security->getUser();

        if (false === $user instanceof User) {
            return null;
        }

        $appearance = $user->appearance;
        $name       = $appearance->fontCustom;

        if (null === $name || null === $this->customFonts->pathFor((string) $user->id, $name)) {
            return null;
        }

        return [
            'family'   => Appearance::CUSTOM_FONT_FAMILY,
            'url'      => $this->urls->generate('app_appearance_font_show', ['name' => $name]),
            'format'   => FontFile::cssFormat(pathinfo($name, PATHINFO_EXTENSION)),
            'variable' => $appearance->fontCustomVariable,
            'name'     => $appearance->fontCustomName,
            'worn'     => null !== $appearance->customFont(),
        ];
    }

    /**
     * Every URL the layout links the logo by, for the icon the user wears: the
     * uploaded one, or their motif in its paint. Spelled here once, so the
     * tab icon, the top bar, the manifest and the iOS icon cannot wear two
     * different logos.
     *
     * `custom` is the uploaded logo's hash while it is worn, null otherwise.
     *
     * @return array{custom: string|null, icon: string, favicon: string, bar: string, barDark: string, bleed: string, manifest: string, appleTouch: string}
     */
    public function logoCurrent(): array
    {
        $icons  = $this->appIcons();
        $key    = $icons['key'] ?? null;
        $custom = $this->logoCustom();

        if (null !== $custom && null !== $key) {
            return [
                'custom'     => $custom,
                'icon'       => $this->logoIcons->customUrl('icon', $key, $custom),
                'favicon'    => $this->logoIcons->customUrl('favicon', $key, $custom),
                'bar'        => $this->logoIcons->customUrl('logo', $key, $custom),
                'barDark'    => $this->logoIcons->customUrl('logo', $key, $custom),
                'bleed'      => $this->logoIcons->customUrl('bleed', $key, $custom),
                'manifest'   => $this->logoIcons->customManifestUrl($key, $custom),
                'appleTouch' => $this->logoIcons->customAppIconUrl('bleed-180', $key, $custom),
            ];
        }

        $appearance = $this->appearance();
        $motif      = $appearance->effectiveLogoMotif();
        $paint      = $appearance->effectiveLogoPaint();

        return [
            'custom'     => null,
            'icon'       => $this->logoIcons->url($motif, $paint),
            'favicon'    => $this->logoIcons->faviconUrl($motif, $paint),
            'bar'        => $this->logoIcons->logoUrl($motif, $paint),
            'barDark'    => $this->logoIcons->logoUrl($motif, $paint, true),
            'bleed'      => $this->logoIcons->bleedUrl($motif, $paint),
            'manifest'   => $this->logoIcons->manifestUrl($motif, $paint, $key),
            'appleTouch' => null === $key ? '/icons/apple-touch-icon.png' : $this->logoIcons->appIconUrl('bleed-180', $key, $motif, $paint),
        ];
    }
}

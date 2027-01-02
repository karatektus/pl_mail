<?php

declare(strict_types=1);

namespace App\Entity\Embeddable;

use App\Domain\Enum\Theme\ActionButtonStyle;
use App\Domain\Enum\Theme\BackgroundKind;
use App\Domain\Enum\Theme\BackgroundPreset;
use App\Domain\Enum\Theme\Density;
use App\Domain\Enum\Theme\MotionLevel;
use App\Domain\Enum\Theme\FontFamily;
use App\Domain\Enum\Theme\Layout;
use App\Domain\Enum\Theme\LogoMotif;
use App\Domain\Enum\Theme\LogoStyle;
use App\Domain\Enum\Theme\Theme;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Embeddable]
final class Appearance
{
    /** Paper's clay, since Paper is what an account starts on — see $theme. */
    public const string DEFAULT_ACCENT = '#7d6b4f';

    /** The logoMotif value that picks the uploaded logo (#48); see applyArray(). */
    public const string CUSTOM_LOGO = 'custom';

    /** The fontFamily value that picks the uploaded font (#1378); see applyArray(). */
    public const string CUSTOM_FONT = 'custom';

    /**
     * The family name the uploaded font is declared under, the same for every
     * user and every file; see fontStack().
     */
    public const string CUSTOM_FONT_FAMILY = 'plMail own font';

    /**
     * The clamps the numeric setters below apply, named rather than inlined
     * because the JMAP session publishes them (`SessionBuilder`) so a client
     * can bound its own sliders. Two copies of these numbers is how a phone
     * offers a blur of 80 and reports 80 while the server stores 60.
     *
     * Keyed min/max rather than a tuple: the pairs go over the wire as-is.
     */
    public const array RANGE_PANE_ALPHA = ['min' => 0.15, 'max' => 1.0];

    /**
     * The floating surfaces' own opacity, and why its floor is not 0.15.
     *
     * A popover is read against whatever it covers, and what it covers is
     * usually a pane that is already letting the wallpaper through. The two
     * translucencies multiply: a menu at 0.3 over a pane at 0.3 leaves 49% of
     * the picture behind them both showing through the labels. That is the
     * complaint this setting was split out of the pane opacity to answer, so
     * the range itself refuses the bottom of it — half is as see-through as a
     * surface carrying words over other words is allowed to get.
     *
     * The floor is also deliberately above the 0.45 AppearanceRenderer imposes
     * on --pane-alpha under a photograph, which is why no such floor is needed
     * here: the range already clears it.
     */
    public const array RANGE_POPOVER_ALPHA = ['min' => 0.5, 'max' => 1.0];

    public const array RANGE_PANE_BLUR = ['min' => 0, 'max' => 60];
    public const array RANGE_RADIUS = ['min' => 0.0, 'max' => 2.0];
    public const array RANGE_SCRIM_ALPHA = ['min' => 0.0, 'max' => 0.7];
    public const array RANGE_MAIN_ALPHA = ['min' => 0.15, 'max' => 1.0];

    /**
     * The interface text scale, as a multiplier on the 16px root.
     *
     * The ends are where the app was actually opened and looked at, not where
     * a round number fell. Both were driven at 1440×900 and 414×851, in a light
     * theme and a dark one, across the settings pane, the thread list and the
     * compose window — see tests/e2e/appearance-shots.spec.ts, which takes
     * those twelve screenshots and asserts the one thing that must not happen
     * at either end: the page never scrolls sideways. Nothing clips at 0.875
     * and nothing overflows at 1.25; the settings nav wraps to more lines at
     * the top end, which is the layout doing its job rather than breaking.
     *
     * Wider was not offered because it was not checked. A scale is a promise
     * about every screen in the app at once, and the honest range is the one
     * somebody has looked at.
     */
    public const array RANGE_FONT_SCALE = ['min' => 0.875, 'max' => 1.25];

    /**
     * Paper rather than System. A new install should look like something
     * somebody chose, and "follow the OS" resolves to whichever of plain white
     * or plain dark the machine happens to prefer — the two least considered
     * palettes here. Anyone who wants the OS to decide can still pick System;
     * this only changes what an account starts as.
     */
    #[ORM\Column(type: 'string', length: 16, enumType: Theme::class, options: ['default' => 'paper'])]
    public Theme $theme = Theme::Paper;

    #[ORM\Column(type: 'string', length: 16, enumType: Layout::class, options: ['default' => 'flat'])]
    public Layout $layout = Layout::Flat;

    /**
     * Whether a dark theme reads mail on a dark sheet too (#230).
     *
     * Off, every theme reads mail on a light sheet, which is what mail was
     * written against. On, a dark theme's sheet is the theme's own surface and
     * each message is adapted to it the way the phone apps adapt it — restyled
     * if it brought no colours, redrawn if it did — with "Show as sent" above
     * every adapted message.
     * A light theme is never touched either way: the user's theme is not the
     * sender's problem, and dark is the only reason to rewrite anyone's mail.
     *
     * On from the start, like the phones: a dark theme that keeps one white
     * rectangle in the middle of the screen at night is what #230 was about,
     * and the switch is for whoever prefers the mail as it was sent.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    public bool $darkReading = true;

    /**
     * The mark's colourway — topbar and favicon both read it. Its own axis
     * beside the theme rather than derived from it: a theme says what the
     * chrome looks like, this says what the product's own mark looks like,
     * and either can change without the other's consent.
     */
    #[ORM\Column(type: 'string', length: 16, enumType: LogoStyle::class, options: ['default' => 'berry'])]
    public LogoStyle $logoStyle = LogoStyle::DEFAULT;

    /**
     * Whether the mark follows the theme rather than $logoStyle.
     *
     * Every logo colourway is also a theme now (their enum values are
     * identical), so the natural default is that picking a theme dresses the
     * mark to match — that is what linked means. Unlinking is for the person
     * who wants the ocean chrome with the berry mark; their $logoStyle then
     * speaks for itself again. Readers go through effectiveLogoStyle() so the
     * two states cannot be confused.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    public bool $logoLinked = true;

    /**
     * The colourway the mark actually wears: the theme's namesake style while
     * linked (the classic seven have none and fall back to the product
     * default), the user's own $logoStyle otherwise.
     *
     * This is the pl MARK's colourway, whatever the icon is — see
     * effectiveLogoPaint() for what the chosen icon wears. The two agree
     * whenever the icon is the mark, and this one keeps its meaning for the
     * readers that predate the other icons (JMAP's `logoStyle`).
     */
    public function effectiveLogoStyle(): LogoStyle
    {
        if (false === $this->logoLinked) {
            return $this->logoStyle;
        }

        return LogoStyle::tryFrom($this->theme->value) ?? LogoStyle::DEFAULT;
    }

    /**
     * Which icon — the pl mark or one of the motifs beside it. Settings →
     * Appearance → Logo, step one.
     *
     * The second question, which paint, is answered by the three fields around
     * it ($logoOriginal, $logoLinked, $logoStyle), all of them kept whichever
     * icon is chosen: going from the mark to the horn and back leaves the
     * mark's colourway exactly where it was.
     */
    #[ORM\Column(type: 'string', length: 16, enumType: LogoMotif::class, options: ['default' => 'wax-seal'])]
    public LogoMotif $logoMotif = LogoMotif::DEFAULT;

    /**
     * Whether a motif wears its own design rather than a colourway.
     *
     * The first answer to step two, and the one picking a motif selects: each
     * motif was drawn in colours of its own, and a new icon should arrive
     * looking the way it was drawn. False unlinks nothing — $logoLinked and
     * $logoStyle say what happens instead.
     *
     * Meaningless for the pl mark, which has no design apart from its
     * colourways (its "original" is the product default, and a colourway), so
     * effectiveLogoPaint() ignores it there rather than anybody having to keep
     * it false.
     *
     * True from the start, because an account starts on a motif now
     * (LogoMotif::DEFAULT) and that motif should arrive the way picking one
     * does: in its own design. False here would paint a new account's seal in
     * its theme's colourway, which is a choice nobody made.
     */
    #[ORM\Column(type: 'boolean', options: ['default' => true])]
    public bool $logoOriginal = true;

    /**
     * The user's own logo, an SVG they uploaded (#48): the hash it is stored
     * under (CustomLogoStorage), or null for none.
     *
     * Kept while another icon is chosen, so going to the horn and back does
     * not ask for the file again; $logoCustomActive says which is worn.
     * Neither travels in toArray(): a theme export is a JSON file, and the
     * logo it would name is a file on this server.
     */
    #[ORM\Column(type: 'string', length: 16, nullable: true)]
    public ?string $logoCustom = null;

    /** Whether the uploaded logo is worn instead of $logoMotif. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    public bool $logoCustomActive = false;

    /**
     * The uploaded logo's hash while it is the icon worn, null otherwise.
     *
     * Everything else about the logo — the motif, its paint — is kept as it
     * was underneath, which is also what a client that knows nothing of an
     * uploaded logo (the phone apps, over JMAP) goes on showing.
     */
    public function customLogo(): ?string
    {
        return true === $this->logoCustomActive ? $this->logoCustom : null;
    }

    /**
     * The uploaded font's stored name while it is the face worn, null otherwise.
     *
     * $fontFamily stays as it was underneath, which is what a client that
     * knows nothing of an uploaded font (the phone apps, over JMAP) goes on
     * showing, and what the interface falls back to for a character the
     * uploaded font has no glyph for.
     */
    public function customFont(): ?string
    {
        return true === $this->fontCustomActive ? $this->fontCustom : null;
    }

    /**
     * The interface's font stack: the face chosen, or the uploaded font in
     * front of it.
     *
     * The uploaded font is named by one fixed family, not by its file, so a
     * new upload changes only the @font-face the layout writes and never this
     * stack. A page that has the stack but not the rule (the file was lost, or
     * the page is one no user is signed in to) draws the face underneath.
     */
    public function fontStack(): string
    {
        if (null === $this->customFont()) {
            return $this->fontFamily->stack();
        }

        return sprintf('"%s", %s', self::CUSTOM_FONT_FAMILY, $this->fontFamily->stack());
    }

    /** The icon the product wears — topbar, favicon and launcher alike. */
    public function effectiveLogoMotif(): LogoMotif
    {
        return $this->logoMotif;
    }

    /**
     * What the chosen icon is painted in: a colourway, or null for the motif's
     * own original design.
     *
     * For the pl mark this is effectiveLogoStyle(), unchanged, and never null.
     * For any other motif it is null while $logoOriginal holds; otherwise the
     * theme's namesake colourway while linked, the user's own $logoStyle when
     * not.
     *
     * One difference from the mark, and it is deliberate: a linked motif on one
     * of the classic seven themes, which have no namesake colourway, falls back
     * to its ORIGINAL rather than to Berry. Berry is the mark's default because
     * the mark was drawn to wear it; a horn in Berry is a colourway nobody
     * chose, while the horn's own design is the one it was drawn in.
     */
    public function effectiveLogoPaint(): ?LogoStyle
    {
        if (LogoMotif::Pl === $this->logoMotif) {
            return $this->effectiveLogoStyle();
        }

        if (true === $this->logoOriginal) {
            return null;
        }

        if (false === $this->logoLinked) {
            return $this->logoStyle;
        }

        return LogoStyle::tryFrom($this->theme->value);
    }

    #[ORM\Column(type: 'string', length: 7, options: ['default' => self::DEFAULT_ACCENT])]
    public string $accent = self::DEFAULT_ACCENT {
        set {
            $this->accent = 1 === preg_match('/^#[0-9a-fA-F]{6}$/', $value)
                ? strtolower($value)
                : self::DEFAULT_ACCENT;
        }
    }

    // The knob defaults below mirror Layout::Flat's preset — the default
    // layout and the default appearance have to agree, or a fresh account
    // renders in a state no layout would produce.
    #[ORM\Column(type: 'float', options: ['default' => 1.0])]
    public float $paneAlpha = 1.0 {
        set {
            $this->paneAlpha = max(self::RANGE_PANE_ALPHA['min'], min(self::RANGE_PANE_ALPHA['max'], $value));
        }
    }

    /**
     * The composer, modals, dropdowns, menus and toasts — everything that
     * floats OVER the layout rather than being part of it.
     *
     * Its own knob rather than a share of $paneAlpha because the two are read
     * in different situations. A pane is the ground you read the app on and
     * can afford to be glass; a popover is a small box of dense text laid over
     * that ground, and at the same opacity the row it covers reads straight
     * through its labels. One slider could not be right for both, and it was
     * being set for the panes.
     *
     * Defaults fully opaque, which is what the floating surfaces already were:
     * the `popover` utility in app.css has been hardcoded opaque since it was
     * written, for exactly the reason above. This turns that rule into a value,
     * so somebody who wants frosted menus can have them.
     */
    #[ORM\Column(type: 'float', options: ['default' => 1.0])]
    public float $popoverAlpha = 1.0 {
        set {
            $this->popoverAlpha = max(self::RANGE_POPOVER_ALPHA['min'], min(self::RANGE_POPOVER_ALPHA['max'], $value));
        }
    }

    #[ORM\Column(type: 'smallint', options: ['default' => 0])]
    public int $paneBlur = 0 {
        set {
            $this->paneBlur = max(self::RANGE_PANE_BLUR['min'], min(self::RANGE_PANE_BLUR['max'], $value));
        }
    }

    /** Corner radius in rem. */
    #[ORM\Column(type: 'float', options: ['default' => 0.75])]
    public float $radius = 0.75 {
        set {
            $this->radius = max(self::RANGE_RADIUS['min'], min(self::RANGE_RADIUS['max'], $value));
        }
    }

    #[ORM\Column(type: 'string', length: 16, enumType: Density::class, options: ['default' => 'comfortable'])]
    public Density $density = Density::Comfortable;

    /**
     * How much the interface moves. See {@see MotionLevel} for the vocabulary.
     *
     * Defaults to Full for everyone, including existing installs, and that is a
     * deliberate choice rather than an oversight about not moving somebody's
     * furniture. Motion here is additive — nothing lands in a different place,
     * nothing takes longer to become usable — so the upgrade is a interface
     * that explains itself slightly better, and the two people in ten who would
     * rather it did not have a setting one click away. Defaulting to None would
     * mean shipping a feature switched off, which nobody discovers.
     *
     * An operating system asking for reduced motion overrules this without
     * consulting it — see assets/styles/motion.css. That is not a preference to
     * be merged with another preference; it is somebody telling their machine
     * that movement makes them ill.
     */
    #[ORM\Column(type: 'string', length: 16, enumType: MotionLevel::class, options: ['default' => 'full'])]
    public MotionLevel $motion = MotionLevel::Full;

    #[ORM\Column(type: 'string', length: 16, enumType: BackgroundKind::class, options: ['default' => 'theme'])]
    public BackgroundKind $backgroundKind = BackgroundKind::Theme;

    #[ORM\Column(type: 'string', length: 32, nullable: true, enumType: BackgroundPreset::class)]
    public ?BackgroundPreset $backgroundPreset = null;

    /** Filename only, relative to the per-user upload directory. */
    #[ORM\Column(type: 'string', length: 128, nullable: true)]
    public ?string $backgroundFile = null;

    #[ORM\Column(type: 'string', length: 7, nullable: true)]
    public ?string $backgroundSolid = null;

    #[ORM\Column(type: 'float', options: ['default' => 0.0])]
    public float $scrimAlpha = 0.0 {
        set {
            $this->scrimAlpha = max(self::RANGE_SCRIM_ALPHA['min'], min(self::RANGE_SCRIM_ALPHA['max'], $value));
        }
    }

    #[ORM\Column(type: 'string', length: 7, nullable: true)]
    public ?string $inkColor = null {
        set {
            $this->inkColor = self::normaliseHex($value);
        }
    }

    #[ORM\Column(type: 'string', length: 7, nullable: true)]
    public ?string $inkMuted = null {
        set {
            $this->inkMuted = self::normaliseHex($value);
        }
    }

    #[ORM\Column(type: 'string', length: 7, nullable: true)]
    public ?string $inkFaint = null {
        set {
            $this->inkFaint = self::normaliseHex($value);
        }
    }

    #[ORM\Column(type: 'string', length: 7, nullable: true)]
    public ?string $mainTint = null {
        set {
            $this->mainTint = self::normaliseHex($value);
        }
    }

    #[ORM\Column(type: 'float', nullable: true)]
    public ?float $mainAlpha = null {
        set {
            $this->mainAlpha = null === $value
                ? null
                : max(self::RANGE_MAIN_ALPHA['min'], min(self::RANGE_MAIN_ALPHA['max'], $value));
        }
    }

    /* ── Action buttons ───────────────────────────────────────────────────
       The account corner, the sender discs, the tab counts, the preview lines
       and the unread emphasis used to sit here. They decide what a list row
       says rather than how the app looks, and they rode along in every
       exported theme for no better reason than being here; they are
       MessageList now (#608). */

    /** Icons, words or both on the action buttons; see ActionButtonStyle (#459). */
    #[ORM\Column(type: 'string', length: 16, enumType: ActionButtonStyle::class, options: ['default' => 'icons'])]
    public ActionButtonStyle $actionButtons = ActionButtonStyle::Icons;

    /* ── Typography ───────────────────────────────────────────────────────── */

    #[ORM\Column(type: 'string', length: 16, enumType: FontFamily::class, options: ['default' => 'system'])]
    public FontFamily $fontFamily = FontFamily::System;

    /**
     * The user's own font, a file they uploaded (#1378): the name it is stored
     * under (CustomFontStorage, `<hash>.<ext>`), or null for none.
     *
     * Kept while another face is chosen, so going to Serif and back does not
     * ask for the file again; $fontCustomActive says which is worn. Like the
     * uploaded logo, none of these travels in toArray(): a theme export is a
     * JSON file, and the font it would name is a file on this server.
     */
    #[ORM\Column(type: 'string', length: 24, nullable: true)]
    public ?string $fontCustom = null;

    /** The uploaded file's own name, without its extension, to say which font it is. */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    public ?string $fontCustomName = null;

    /** Whether the uploaded font has its weights inside; see FontFile. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    public bool $fontCustomVariable = false;

    /** Whether the uploaded font is worn instead of $fontFamily. */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    public bool $fontCustomActive = false;

    #[ORM\Column(type: 'float', options: ['default' => 1.0])]
    public float $fontScale = 1.0 {
        set {
            $this->fontScale = max(self::RANGE_FONT_SCALE['min'], min(self::RANGE_FONT_SCALE['max'], $value));
        }
    }

    /* ── Per-surface density ──────────────────────────────────────────────
       Three nullable overrides on ONE existing knob, rather than three copies
       of the whole appearance.

       Null means "follow $density", and that is what makes this additive: the
       columns arrive null on every existing row, so nothing renders
       differently until somebody sets one. It is also what keeps the token
       surface finite — AppearanceRenderer resolves each surface to a concrete
       pair of values and emits six variables, instead of every knob gaining
       three scoped twins.

       Density and no other knob, for a reason that is structural rather than a
       shortage of time: the list and the reading pane are ONE painted surface.
       `.main-pane` in _layout/_mailbox.html.twig wraps both and carries the
       background, the blur and the border, so opacity, blur, radius and the
       scrim cannot differ between them without splitting that pane in two.
       Density can, because it is padding inside rows rather than a property of
       the surface they sit on. */

    #[ORM\Column(type: 'string', length: 16, nullable: true, enumType: Density::class)]
    public ?Density $sidebarDensity = null;

    #[ORM\Column(type: 'string', length: 16, nullable: true, enumType: Density::class)]
    public ?Density $listDensity = null;

    #[ORM\Column(type: 'string', length: 16, nullable: true, enumType: Density::class)]
    public ?Density $readingDensity = null;

    /**
     * CSS of the person's own, loaded after plMail's (#1304). Null for none.
     *
     * Not in toArray(): a theme file somebody passes on should not carry CSS
     * the person importing it has never read.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    public ?string $customCss = null;

    /** Names the current CSS in its address, so a changed one is fetched again. */
    public function customCssVersion(): ?string
    {
        return null === $this->customCss ? null : substr(hash('sha256', $this->customCss), 0, 12);
    }

    /** The density a surface actually renders at: its own, or the global one. */
    public function densityFor(string $surface): Density
    {
        return match ($surface) {
            'sidebar' => $this->sidebarDensity ?? $this->density,
            'list' => $this->listDensity ?? $this->density,
            'reading' => $this->readingDensity ?? $this->density,
            default => $this->density,
        };
    }

    /**
     * Switch layout and seed its knob defaults. The settings pane sends the
     * seeded values itself (so the sliders and the payload stay in step); this
     * is for callers that only have a layout — importing an export written
     * before a knob existed, for instance.
     */
    public function applyLayout(Layout $layout): static
    {
        $this->layout = $layout;

        return $this->applyArray($layout->defaults());
    }

    private static function normaliseHex(?string $value): ?string
    {
        if (null === $value || '' === $value) {
            return null;
        }

        return 1 === preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? strtolower($value) : null;
    }

    /** Export payload — background file is deliberately excluded, it is not portable. */
    public function toArray(): array
    {
        return [
            'version' => 1,
            'theme' => $this->theme->value,
            'layout' => $this->layout->value,
            'darkReading' => $this->darkReading,
            'logoStyle' => $this->logoStyle->value,
            'logoLinked' => $this->logoLinked,
            'logoMotif' => $this->logoMotif->value,
            'logoOriginal' => $this->logoOriginal,
            'accent' => $this->accent,
            'paneAlpha' => $this->paneAlpha,
            'popoverAlpha' => $this->popoverAlpha,
            'paneBlur' => $this->paneBlur,
            'radius' => $this->radius,
            'density' => $this->density->value,
            'motion' => $this->motion->value,
            'backgroundKind' => BackgroundKind::Custom === $this->backgroundKind
                ? BackgroundKind::Theme->value
                : $this->backgroundKind->value,
            'backgroundPreset' => $this->backgroundPreset?->value,
            'backgroundSolid' => $this->backgroundSolid,
            'scrimAlpha' => $this->scrimAlpha,
            'inkColor' => $this->inkColor,
            'inkMuted' => $this->inkMuted,
            'inkFaint' => $this->inkFaint,
            'mainTint' => $this->mainTint,
            'mainAlpha' => $this->mainAlpha,
            'actionButtons' => $this->actionButtons->value,
            'fontFamily' => $this->fontFamily->value,
            'fontScale' => $this->fontScale,
            'sidebarDensity' => $this->sidebarDensity?->value,
            'listDensity' => $this->listDensity?->value,
            'readingDensity' => $this->readingDensity?->value,
        ];
    }

    public function applyArray(array $data): static
    {
        // First: a layout seeds the knobs, so any explicit knob value in the
        // same payload has to be applied after it to win.
        if (true === isset($data['layout'])) {
            $this->layout = Layout::tryFrom($data['layout']) ?? $this->layout;
        }

        if (true === isset($data['theme'])) {
            $this->theme = Theme::tryFrom($data['theme']) ?? $this->theme;
        }

        if (true === isset($data['darkReading'])) {
            $this->darkReading = self::boolean($data['darkReading']);
        }

        if (true === isset($data['logoStyle'])) {
            $this->logoStyle = LogoStyle::tryFrom((string) $data['logoStyle']) ?? $this->logoStyle;
        }

        if (true === isset($data['logoLinked'])) {
            $this->logoLinked = self::boolean($data['logoLinked']);
        }

        // Both tolerate absence — an export written before there was more than
        // one icon carries neither, and importing it keeps the icon you have —
        // and a motif this install does not know keeps the current one, like
        // every other closed vocabulary here.
        //
        // `custom` is the uploaded logo (#48), which is a choice and not a
        // motif: it is worn only while there is one, and picking any real
        // motif — here, from an import, from a phone — takes it off again.
        if (true === isset($data['logoMotif'])) {
            $motif = LogoMotif::tryFrom((string) $data['logoMotif']);

            if (null !== $motif) {
                $this->logoMotif        = $motif;
                $this->logoCustomActive = false;
            } elseif (self::CUSTOM_LOGO === $data['logoMotif']) {
                $this->logoCustomActive = null !== $this->logoCustom;
            }
        }

        if (true === isset($data['logoOriginal'])) {
            $this->logoOriginal = self::boolean($data['logoOriginal']);
        }

        if (true === isset($data['accent'])) {
            $this->accent = $data['accent'];
        }

        if (true === isset($data['paneAlpha'])) {
            $this->paneAlpha = floatval($data['paneAlpha']);
        }

        if (true === isset($data['popoverAlpha'])) {
            $this->popoverAlpha = floatval($data['popoverAlpha']);
        }

        if (true === isset($data['paneBlur'])) {
            $this->paneBlur = intval($data['paneBlur']);
        }

        if (true === isset($data['radius'])) {
            $this->radius = floatval($data['radius']);
        }

        if (true === isset($data['density'])) {
            $this->density = Density::tryFrom($data['density']) ?? $this->density;
        }

        if (true === isset($data['motion'])) {
            $this->motion = MotionLevel::tryFrom((string) $data['motion']) ?? $this->motion;
        }

        if (true === isset($data['backgroundKind'])) {
            $this->backgroundKind = BackgroundKind::tryFrom($data['backgroundKind']) ?? $this->backgroundKind;
        }

        if (true === array_key_exists('backgroundPreset', $data)) {
            // Both "no preset" and "a preset we don't know" mean null, but
            // tryFrom() only accepts a string — reset and import both send the
            // key with a null value.
            $preset = $data['backgroundPreset'];
            $this->backgroundPreset = is_string($preset) ? BackgroundPreset::tryFrom($preset) : null;
        }

        if (true === array_key_exists('backgroundSolid', $data)) {
            $solid = $data['backgroundSolid'];
            $this->backgroundSolid = is_string($solid) && 1 === preg_match('/^#[0-9a-fA-F]{6}$/', $solid) ? strtolower($solid) : null;
        }

        if (true === isset($data['scrimAlpha'])) {
            $this->scrimAlpha = floatval($data['scrimAlpha']);
        }

        if (true === array_key_exists('inkColor', $data)) {
            $this->inkColor = is_string($data['inkColor']) ? $data['inkColor'] : null;
        }

        if (true === array_key_exists('inkMuted', $data)) {
            $this->inkMuted = is_string($data['inkMuted']) ? $data['inkMuted'] : null;
        }

        if (true === array_key_exists('inkFaint', $data)) {
            $this->inkFaint = is_string($data['inkFaint']) ? $data['inkFaint'] : null;
        }

        if (true === array_key_exists('mainTint', $data)) {
            $this->mainTint = is_string($data['mainTint']) ? $data['mainTint'] : null;
        }

        if (true === array_key_exists('mainAlpha', $data)) {
            $raw = $data['mainAlpha'];
            $this->mainAlpha = '' === $raw || null === $raw ? null : floatval($raw);
        }

        if (true === isset($data['actionButtons'])) {
            $this->actionButtons = ActionButtonStyle::tryFrom((string) $data['actionButtons']) ?? $this->actionButtons;
        }

        // `custom` is the uploaded font (#1378), which is a choice and not a
        // family, exactly as `custom` is for the logo: worn only while there
        // is one, and picking any real family takes it off again.
        if (true === isset($data['fontFamily'])) {
            $family = FontFamily::tryFrom((string) $data['fontFamily']);

            if (null !== $family) {
                $this->fontFamily       = $family;
                $this->fontCustomActive = false;
            } elseif (self::CUSTOM_FONT === $data['fontFamily']) {
                $this->fontCustomActive = null !== $this->fontCustom;
            }
        }

        if (true === isset($data['fontScale'])) {
            $this->fontScale = floatval($data['fontScale']);
        }

        // array_key_exists, not isset: null is the meaningful value here — it
        // is how a surface goes back to following the global density — and
        // isset() cannot tell "follow the global" from "not mentioned".
        foreach (['sidebarDensity', 'listDensity', 'readingDensity'] as $surface) {
            if (false === array_key_exists($surface, $data)) {
                continue;
            }

            $value = $data[$surface];
            $this->{$surface} = is_string($value) && '' !== $value ? Density::tryFrom($value) : null;
        }

        return $this;
    }

    /**
     * A checkbox over the wire.
     *
     * The settings pane posts every field as the string in its DOM node, so a
     * boolean arrives as "1"/"0"; JMAP and a theme-export file send a real
     * bool. "0" is truthy to PHP's cast, so both spellings are named here
     * rather than trusted to (bool).
     */
    private static function boolean(mixed $value): bool
    {
        if (true === is_bool($value)) {
            return $value;
        }

        return false === in_array($value, ['0', 0, 'false', '', null], true);
    }
}

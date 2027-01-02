<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

use App\Domain\Enum\Ai\TranslationLanguage;
use App\Domain\Enum\AppLocale;
use App\Domain\Enum\User\ClockFormat;

use App\Entity\User\User;
use App\Service\Ai\AiPermissions;
use App\Service\Crypto\KeyServerLookup;
use App\Service\Policy\PolicyResolver;
use App\Service\Settings\SettingsNavigation;
use App\Service\User\UserTimezoneResolver;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The settings tree for the apps (#1030): every user setting of the web, where
 * it sits, how to draw it, its value, and its text in the reader's language.
 *
 * An app builds its settings screens from this rather than from a copy of the
 * web's cards, so a setting the web gains reaches the phone with no release.
 * Writes go through the backend that owns the value — the web's own code —
 * and a refusal comes back as a sentence for the row it belongs to.
 */
final class SettingsCatalogue
{
    /** @var array<string, SettingsBackend> */
    private array $backends = [];

    /** @var array<string, Setting>|null */
    private ?array $settings = null;

    /** @var array<string, array{area: string, page: string, heading: string, keywords: ?string}>|null */
    private ?array $cards = null;

    /**
     * @param iterable<SettingsBackend> $backends
     */
    public function __construct(
        #[AutowireIterator('app.settings_backend')]
        iterable $backends,
        private readonly SettingsNavigation $navigation,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
        private readonly PolicyResolver $policies,
        private readonly AiPermissions $aiPermissions,
        private readonly UserTimezoneResolver $timezones,
        private readonly KeyServerLookup $keyServers,
    ) {
        foreach ($backends as $backend) {
            $this->backends[$backend->prefix()] = $backend;
        }
    }

    /**
     * @return array<string, Setting> by id, in tree order
     */
    public function settings(): array
    {
        if (null !== $this->settings) {
            return $this->settings;
        }

        $byId = [];

        foreach (SettingsDefinitions::all() as $setting) {
            $byId[$setting->id] = $setting;
        }

        // Tree order: the order of the cards on the web, then the order the
        // definitions list a card's controls in.
        $order = array_flip(array_keys($this->cards()));
        uasort($byId, static fn (Setting $a, Setting $b): int => ($order[$a->card] ?? PHP_INT_MAX) <=> ($order[$b->card] ?? PHP_INT_MAX));

        return $this->settings = $byId;
    }

    public function find(string $id): ?Setting
    {
        return $this->settings()[$id] ?? null;
    }

    /**
     * Areas, pages and cards with their names, in the web's order.
     *
     * @return list<array<string, mixed>>
     */
    public function tree(User $user): array
    {
        $areas = [];

        foreach ($this->navigation->areas() as $area) {
            $pages = [];

            foreach ($area->pages as $page) {
                $pages[] = [
                    'id'      => $page->slug,
                    'label'   => $this->trans($user, $page->labelKey),
                    'visible' => $this->pageVisible($user, $page->slug),
                    'cards'   => array_map(fn ($card): array => [
                        'id'    => $card->anchor,
                        'label' => $this->trans($user, $card->headingKey),
                    ], $page->cards),
                ];
            }

            $areas[] = [
                'id'    => $area->key,
                'label' => $this->trans($user, $area->labelKey),
                'pages' => $pages,
            ];
        }

        return $areas;
    }

    /**
     * One setting as an app draws it.
     *
     * @return array<string, mixed>
     */
    public function describe(User $user, Setting $setting): array
    {
        $card = $this->cards()[$setting->card] ?? throw new \LogicException(sprintf('Setting "%s" names card "%s", which the settings tree does not have.', $setting->id, $setting->card));

        $described = [
            'id'       => $setting->id,
            'area'     => $card['area'],
            'page'     => $card['page'],
            'card'     => $setting->card,
            'type'     => $setting->type->value,
            'label'    => $this->trans($user, $setting->labelKey),
            'hint'     => $this->hint($user, $setting),
            'keywords' => trim(sprintf('%s %s', $this->trans($user, $card['heading']), null === $card['keywords'] ? '' : $this->trans($user, $card['keywords']))),
            'visible'  => $this->settingVisible($setting) && $this->pageVisible($user, $card['page']),
            'url'      => $this->urls->generate('app_settings_page', ['page' => $card['page']], UrlGeneratorInterface::ABSOLUTE_URL).'#'.$setting->card,
        ];

        if (SettingType::Link === $setting->type) {
            $described['screen'] = $setting->screen;

            return $described;
        }

        [$backend, $path] = $this->backendOf($setting);
        $reason = $backend->unavailable($user, $path);

        $described += [
            'value'          => $backend->read($user, $path),
            'default'        => $backend->default($path),
            'enabled'        => null === $reason,
            'disabledReason' => null === $reason ? null : $this->trans($user, $reason),
            'nullable'       => $setting->isNullable(),
            'nullLabel'      => null === $setting->nullLabelKey ? null : $this->trans($user, $setting->nullLabelKey, $this->nullParameters($user, $setting)),
        ];

        return $described + match ($setting->type) {
            SettingType::Choice => ['options' => array_map(fn (SettingOption $option): array => [
                'value' => $option->value,
                'label' => $this->optionLabel($user, $option),
                'hint'  => null === $option->hintKey ? null : $this->trans($user, $option->hintKey),
            ], $setting->options)],
            SettingType::Number => [
                'min'  => $setting->min,
                'max'  => $setting->max,
                'step' => $setting->step,
                'unit' => null === $setting->unitKey ? null : $this->trans($user, $setting->unitKey),
            ],
            SettingType::Text => ['maxLength' => $setting->maxLength, 'multiline' => $setting->multiline],
            default => [],
        };
    }

    /**
     * A hash of every value, so an app refetches only after a change.
     */
    public function state(User $user): string
    {
        $values = [];

        foreach ($this->settings() as $setting) {
            if (SettingType::Link === $setting->type) {
                continue;
            }

            [$backend, $path] = $this->backendOf($setting);
            $values[$setting->id] = $backend->read($user, $path);
        }

        return substr(hash('sha256', (string) json_encode($values)), 0, 16);
    }

    /**
     * Why this value cannot be stored, in the reader's language, or null when
     * it can. Nothing is written.
     */
    public function refusal(User $user, Setting $setting, mixed $value): ?string
    {
        if (SettingType::Link === $setting->type) {
            return $this->trans($user, 'settings.catalogue.refused.link');
        }

        [$backend, $path] = $this->backendOf($setting);
        $reason = $backend->unavailable($user, $path);

        if (null !== $reason && false !== $value) {
            return $this->trans($user, $reason);
        }

        $typeRefusal = $this->typeRefusal($user, $setting, $value);

        if (null !== $typeRefusal) {
            return $typeRefusal;
        }

        if (false === $backend->accepts($user, $path, $value)) {
            return $this->trans($user, 'settings.catalogue.refused.value');
        }

        return null;
    }

    /** Stores a value refusal() said nothing against; the caller flushes. */
    public function write(User $user, Setting $setting, mixed $value): void
    {
        [$backend, $path] = $this->backendOf($setting);
        $backend->write($user, $path, $value);
    }

    public function read(User $user, Setting $setting): mixed
    {
        [$backend, $path] = $this->backendOf($setting);

        return $backend->read($user, $path);
    }

    /**
     * A whole number, or for a setting whose step is a fraction (the glass
     * and type sliders) any number, within its limits.
     */
    private function numberRefusal(User $user, Setting $setting, mixed $value): ?string
    {
        $fractional = null !== $setting->step && floor((float) $setting->step) !== (float) $setting->step;
        $isNumber   = is_int($value) || ($fractional && is_float($value));

        if ($isNumber && (null === $setting->min || $value >= $setting->min) && (null === $setting->max || $value <= $setting->max)) {
            return null;
        }

        return $this->trans($user, $fractional ? 'settings.catalogue.refused.decimal' : 'settings.catalogue.refused.number', [
            '%min%' => (string) $setting->min,
            '%max%' => (string) $setting->max,
        ]);
    }

    private function typeRefusal(User $user, Setting $setting, mixed $value): ?string
    {
        if (null === $value && $setting->isNullable()) {
            return null;
        }

        return match ($setting->type) {
            SettingType::Boolean => is_bool($value) ? null : $this->trans($user, 'settings.catalogue.refused.boolean'),
            SettingType::Choice  => in_array($value, array_map(static fn (SettingOption $option): mixed => $option->value, $setting->options), true)
                ? null
                : $this->trans($user, 'settings.catalogue.refused.choice'),
            SettingType::Number  => $this->numberRefusal($user, $setting, $value),
            SettingType::Color   => is_string($value) && 1 === preg_match('/^#[0-9a-f]{6}$/i', $value)
                ? null
                : $this->trans($user, 'settings.catalogue.refused.color'),
            SettingType::Text    => match (true) {
                false === is_string($value) => $this->trans($user, 'settings.catalogue.refused.value'),
                null !== $setting->maxLength && mb_strlen(trim($value)) > $setting->maxLength => $this->trans($user, 'settings.catalogue.refused.too_long', ['%max%' => (string) $setting->maxLength]),
                default => null,
            },
            SettingType::Link => $this->trans($user, 'settings.catalogue.refused.link'),
        };
    }

    /**
     * @return array{0: SettingsBackend, 1: string}
     */
    private function backendOf(Setting $setting): array
    {
        [$prefix, $path] = explode(':', (string) $setting->source, 2) + [1 => ''];
        $backend = $this->backends[$prefix] ?? throw new \LogicException(sprintf('Setting "%s" names backend "%s", which is not registered.', $setting->id, $prefix));

        return [$backend, $path];
    }

    /**
     * The hint as the web's card prints it, with the values the card fills in.
     * Without them the apps drew "plMail also asks %servers%" (#1282).
     */
    private function hint(User $user, Setting $setting): ?string
    {
        if (null === $setting->hintKey || false === $this->settingVisible($setting)) {
            return null;
        }

        return $this->trans($user, $setting->hintKey, match ($setting->id) {
            'lookUpKeyServers' => ['%servers%' => implode(', ', $this->keyServers->hosts())],
            default => [],
        });
    }

    /** What the web's card leaves out on this installation: a switch for key servers it has none of. */
    private function settingVisible(Setting $setting): bool
    {
        return 'lookUpKeyServers' !== $setting->id || $this->keyServers->isEnabled();
    }

    /**
     * Hidden settings stay listed, as the web keeps them in its search index:
     * a page of a feature the person's policy has off, and the Assistant page
     * where the installation offers no feature at all.
     */
    private function pageVisible(User $user, string $page): bool
    {
        if ('ai' === $page && false === $this->aiPermissions->anyAdminEnabled()) {
            return false;
        }

        $feature = $this->navigation->featureOf($page);

        return null === $feature || $this->policies->allows($user, $feature);
    }

    /**
     * @return array<string, array{area: string, page: string, heading: string, keywords: ?string}>
     */
    private function cards(): array
    {
        if (null !== $this->cards) {
            return $this->cards;
        }

        $cards = [];

        foreach ($this->navigation->areas() as $area) {
            foreach ($area->pages as $page) {
                foreach ($page->cards as $card) {
                    $cards[$card->anchor] = [
                        'area'     => $area->key,
                        'page'     => $page->slug,
                        'heading'  => $card->headingKey,
                        'keywords' => $card->keywordsKey,
                    ];
                }
            }
        }

        return $this->cards = $cards;
    }

    /**
     * @return array<string, string>
     */
    private function nullParameters(User $user, Setting $setting): array
    {
        return match ($setting->id) {
            'timeZone' => ['%timezone%' => $this->timezones->defaultZone()->getName()],
            // "Follow your language (2:30 pm)": the language's own format.
            'clock' => ['%sample%' => SettingsDefinitions::clockSample(ClockFormat::forLocale(AppLocale::tryFrom((string) $user->locale)))],
            // "The language of plMail (Deutsch)", as the assistant's card names it.
            'assistantTranslateInto' => ['%language%' => TranslationLanguage::forInterface($this->locale($user))->label($this->locale($user))],
            default => [],
        };
    }

    private function optionLabel(User $user, SettingOption $option): string
    {
        if (null !== $option->localized) {
            return (string) ($option->localized)($this->locale($user));
        }

        return $option->literal ?? $this->trans($user, (string) $option->labelKey, $option->parameters);
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function trans(User $user, string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, null, $this->locale($user));
    }

    private function locale(User $user): string
    {
        return $user->locale ?? $this->translator->getLocale();
    }
}

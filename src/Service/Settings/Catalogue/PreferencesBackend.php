<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

use App\Entity\User\User;
use App\Jmap\Mapper\PreferencesMapper;
use App\Jmap\Protocol\Exception\MethodException;
use App\Service\Ai\AiAssistant;
use App\Entity\Ai\AiFeature;

/**
 * The catalogue settings that are Preferences properties (#1119, #1030).
 *
 * A path is a property, or a property and one key of it for the object ones
 * ("messageList.preview", "assistantFeatures.search"), which Preferences/set
 * already takes as a partial patch.
 */
final readonly class PreferencesBackend implements SettingsBackend
{
    public function __construct(
        private PreferencesMapper $mapper,
        private ?AiAssistant $ai = null,
    ) {
    }

    public function prefix(): string
    {
        return 'pref';
    }

    public function read(User $user, string $path): mixed
    {
        return $this->pick($this->mapper->toJmap($user), $path);
    }

    public function default(string $path): mixed
    {
        return $this->pick($this->mapper->toJmap(new User()), $path);
    }

    public function accepts(User $user, string $path, mixed $value): bool
    {
        try {
            $this->mapper->validate($this->patch($path, $value));
        } catch (MethodException) {
            return false;
        }

        return true;
    }

    public function write(User $user, string $path, mixed $value): void
    {
        $this->mapper->apply($user, $this->patch($path, $value));
    }

    public function unavailable(User $user, string $path): ?string
    {
        [$property, $key] = $this->split($path);

        if ('assistantFeatures' === $property && null !== $key) {
            $feature = AiFeature::tryFrom($key);

            if (null === $feature || true !== $this->ai?->isEnabledFor($feature)) {
                return 'settings.ai.feature.admin_off';
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $object
     */
    private function pick(array $object, string $path): mixed
    {
        [$property, $key] = $this->split($path);
        $value = $object[$property] ?? null;

        if (null === $key) {
            return $value;
        }

        return is_array($value) ? ($value[$key] ?? null) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function patch(string $path, mixed $value): array
    {
        [$property, $key] = $this->split($path);

        return [$property => null === $key ? $value : [$key => $value]];
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function split(string $path): array
    {
        $parts = explode('.', $path, 2);

        return [$parts[0], $parts[1] ?? null];
    }
}

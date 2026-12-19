<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

use App\Entity\User\User;
use App\Jmap\Mapper\AppearanceMapper;
use App\Jmap\Method\Settings\AppearanceSetMethod;
use App\Jmap\Protocol\Exception\MethodException;

/**
 * The catalogue settings that are Appearance properties (#1132): theme,
 * dark reading, accent, background, glass, density, type and motion.
 *
 * A path is an Appearance property. Reading goes through the mapper the
 * Appearance object uses, checking and writing through Appearance/set's own
 * code, so a phone and a JMAP client are told the same about one value.
 */
final readonly class AppearanceBackend implements SettingsBackend
{
    public function __construct(
        private AppearanceMapper $mapper,
        private AppearanceSetMethod $set,
    ) {
    }

    public function prefix(): string
    {
        return 'appearance';
    }

    public function read(User $user, string $path): mixed
    {
        return $this->mapper->forUser($user)[$path] ?? null;
    }

    public function default(string $path): mixed
    {
        return $this->mapper->forUser(new User())[$path] ?? null;
    }

    public function accepts(User $user, string $path, mixed $value): bool
    {
        try {
            $this->set->validate($user, [$path => $value]);
        } catch (MethodException) {
            return false;
        }

        return true;
    }

    public function write(User $user, string $path, mixed $value): void
    {
        $this->set->apply($user, [$path => $value]);
    }

    public function unavailable(User $user, string $path): ?string
    {
        return null;
    }
}

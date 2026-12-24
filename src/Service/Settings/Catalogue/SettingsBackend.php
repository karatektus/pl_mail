<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

use App\Entity\User\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Where a group of catalogue settings keeps its values (#1030): the code the
 * web's own pages and the typed JMAP objects already use, so a value the
 * catalogue writes is checked exactly as the page checks it.
 */
#[AutoconfigureTag('app.settings_backend')]
interface SettingsBackend
{
    /** The prefix of the `source` paths this backend answers, e.g. "pref". */
    public function prefix(): string;

    /** The value in force, in the shape the catalogue sends. */
    public function read(User $user, string $path): mixed;

    /** The value a person who never changed it has. */
    public function default(string $path): mixed;

    /** Whether the web would take this value; nothing is written. */
    public function accepts(User $user, string $path, mixed $value): bool;

    /** Writes a value accepts() said yes to; the caller flushes. */
    public function write(User $user, string $path, mixed $value): void;

    /**
     * Why the setting cannot be changed right now, as a translation key, or
     * null when it can (an administrator's switch, a missing provider).
     */
    public function unavailable(User $user, string $path): ?string;
}

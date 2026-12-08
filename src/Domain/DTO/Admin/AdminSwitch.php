<?php

declare(strict_types=1);

namespace App\Domain\DTO\Admin;

/**
 * A switch in the heading of an Administration group (#595).
 *
 * Team features turns features on and off; developer tools only decides what
 * the tree lists. See InstanceFeatures for why the two differ.
 */
enum AdminSwitch: string
{
    case TeamFeatures   = 'team-features';
    case DeveloperTools = 'developer-tools';

    /** The element id of the heading that holds it, which ⌘K links to. */
    public function anchor(): string
    {
        return sprintf('card-%s', $this->value);
    }

    /** Translation key of its name, e.g. 'admin.switch.team_features.label'. */
    public function labelKey(): string
    {
        return $this->key('label');
    }

    public function keywordsKey(): string
    {
        return $this->key('keywords');
    }

    /** The line under the heading while the switch is off: what turning it on would do. */
    public function offHintKey(): string
    {
        return $this->key('off_hint');
    }

    private function key(string $leaf): string
    {
        return sprintf('admin.switch.%s.%s', str_replace('-', '_', $this->value), $leaf);
    }
}

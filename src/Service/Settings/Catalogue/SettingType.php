<?php

declare(strict_types=1);

namespace App\Service\Settings\Catalogue;

/**
 * What kind of control a setting is drawn as (#1030). An app that meets a type
 * it does not know draws the setting as a link to its page on the web.
 */
enum SettingType: string
{
    case Boolean = 'boolean';
    case Choice  = 'choice';
    case Number  = 'number';
    case Text    = 'text';
    /** A colour as "#rrggbb". */
    case Color   = 'color';
    /** Anything that needs a screen of its own: an editor, a list, a flow. */
    case Link    = 'link';
}

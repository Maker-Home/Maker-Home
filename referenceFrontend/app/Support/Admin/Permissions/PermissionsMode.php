<?php

declare(strict_types=1);

namespace App\Support\Admin\Permissions;

/**
 * How a screen draws the permissions (docs/design.md PRM-3): a form that sets them with tick boxes, as a
 * role's, a certification's and a new key's; the list of permissions, read only with a neutral mark where a
 * permission is; what a person holds, read only, filled where all under a cell is held and half filled
 * where some is; and a key's page, filled where given and amber where given and not usable now.
 */
enum PermissionsMode: string
{
    case Form = 'form';
    case Catalogue = 'catalogue';
    case Held = 'held';
    case Key = 'key';

    /**
     * Whether the screen sets the permissions, with tick boxes that are sent.
     */
    public function sets(): bool
    {
        return $this === self::Form;
    }

    /**
     * Whether the screen shows what is given, so that "Given only" applies; the list of permissions gives nothing.
     */
    public function showsGiven(): bool
    {
        return $this !== self::Catalogue;
    }
}

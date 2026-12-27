<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Catalogue\Permission;

/**
 * A section of actions on a plugin's page (INT-6): a row of buttons, each a named act of the plugin's.
 */
final readonly class PluginActions
{
    /** The most actions a section has. */
    public const int MOST = 5;

    /**
     * @param  string  $key  Its key, unique on the page.
     * @param  list<PluginAction>  $actions  Its actions, in order, at least one.
     * @param  ?string  $title  Its heading; null for none.
     * @param  Permission  $permission  The permission that shows it.
     *
     * @throws PluginNonsense When a limit is broken.
     */
    public function __construct(
        public string $key,
        public array $actions,
        public ?string $title = null,
        public Permission $permission = Permission::SystemPluginSettingView,
    ) {
        PluginPageLimits::requireKey($key, 'section');
        PluginPageLimits::requireOptionalWords($title, PluginPageLimits::TITLE_MAX_LENGTH, 'section\'s title');
        if ($actions === [] || count($actions) > self::MOST) {
            throw new PluginNonsense('A section of actions has from 1 to '.self::MOST.' actions.');
        }
    }
}

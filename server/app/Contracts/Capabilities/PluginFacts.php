<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Catalogue\Permission;

/**
 * A section of facts a plugin gives on its page beside the core's own (INT-6): lines of a label and a
 * value under a heading of its own.
 */
final readonly class PluginFacts
{
    /** The most lines a section of facts has. */
    public const int MOST = 20;

    /**
     * @param  string  $key  Its key, unique on the page.
     * @param  list<PluginFact>  $facts  Its lines, in order, at least one.
     * @param  ?string  $title  Its heading; null for none.
     * @param  Permission  $permission  The permission that shows it.
     *
     * @throws PluginNonsense When a limit is broken.
     */
    public function __construct(
        public string $key,
        public array $facts,
        public ?string $title = null,
        public Permission $permission = Permission::SystemPluginSettingView,
    ) {
        PluginPageLimits::requireKey($key, 'section');
        PluginPageLimits::requireOptionalWords($title, PluginPageLimits::TITLE_MAX_LENGTH, 'section\'s title');
        if ($facts === [] || count($facts) > self::MOST) {
            throw new PluginNonsense('A section of facts has from 1 to '.self::MOST.' lines.');
        }
    }
}

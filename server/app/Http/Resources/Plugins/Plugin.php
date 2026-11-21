<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Enums\Integrations\ListedCapability;
use App\Support\PublicId;

/**
 * An installed plugin's page, as the API gives it to one caller (docs/design.md INT-2, INT-6, R575,
 * SEC-6): its id, its name and its capability, and the sections of its page that caller may be shown, in
 * the order the page shows them. Each section is answered only to a caller who holds its own permission,
 * so two callers are given two pages.
 */
final readonly class Plugin
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $name  The name in its manifest.
     * @param  ?ListedCapability  $capability  The capability it implements; null for a plugin that brings only a check it adds to access (addsAccessRule among its abilities).
     * @param  list<PluginSection>  $sections  The sections of its page the caller may be shown, in order: `settings`, then `facts`, then its capability's own. The list of plugins gives no `facts`, which only a plugin's own read gives.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?ListedCapability $capability,
        public array $sections,
    ) {}
}

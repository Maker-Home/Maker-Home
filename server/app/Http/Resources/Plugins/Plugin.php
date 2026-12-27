<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginPage;
use App\Enums\Integrations\ListedCapability;
use App\Enums\Integrations\PluginSectionType;
use App\Support\Contract\AtMost;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * An installed plugin's page, as the API gives it to one caller (INT-2, INT-6,
 * SEC-6): its id, its name and its capability, and the sections of its page that caller may be shown, in
 * the order the page shows them. Each section is answered only to a caller who holds its own permission,
 * so two callers are given two pages. A plugin whose files are missing is answered with its id and the name its
 * record keeps alone: no capability and no section, and `filesMissing`.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Sample Pay', 'capability' => 'paymentInterface', 'filesMissing' => false])]
final readonly class Plugin
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $name  The name in its manifest.
     * @param  ?ListedCapability  $capability  The capability it implements; null for a plugin that brings only a check it adds to access (addsAccessRule among its abilities), and for one whose folder is gone.
     * @param  list<PluginSection>  $sections  The sections of its page the caller may be shown, in order: `problems` where the plugin reports one, then `settings`, then `facts`, then the sections the plugin describes, then its capability's own. The list of plugins gives no `problems`, no `facts` and none of the plugin's own, which only a plugin's own read gives.
     * @param  bool  $filesMissing  Whether its files are missing: it is on, but its folder is gone or its manifest does not read, so it is known by its record alone and has no section. It can only be disabled, and leaves the list once it is.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ?ListedCapability $capability,
        #[AtMost(PluginSectionType::class, PluginPage::MOST_SECTIONS)] public array $sections,
        public bool $filesMissing,
    ) {}
}

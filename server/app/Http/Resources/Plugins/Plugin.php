<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginAbility;
use App\Enums\Catalogue\HookName;
use App\Enums\Contract\StringFormat;
use App\Enums\Integrations\ListedCapability;
use App\Enums\Integrations\PluginState;
use App\Support\Contract\Format;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginSettingView;
use App\Support\PublicId;

/**
 * An installed plugin, as its manifest describes it, as the API gives it (docs/design.md INT-2, INT-4,
 * INT-6, INT-9, INT-12, SEC-25, OPS-6), with whether it fits: one that does not is used for nothing,
 * in any state.
 */
final readonly class Plugin
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $name  The name in its manifest.
     * @param  ListedCapability  $capability  The capability it implements.
     * @param  string  $interfaceVersion  The version of the interface it was built for (INT-12).
     * @param  PluginState  $state  Its state.
     * @param  bool  $fits  Whether it is used at all. A plugin that does not fit is used for nothing, in any state: one built for another version of its interface, one whose folder has changed since an admin accepted it (an update waiting), and on a development site one that may reach an outside system.
     * @param  ?string  $unfitReason  Why it does not fit, for an admin, saying what to do where there is something to do; null when it fits.
     * @param  bool  $noDevelopmentMode  Whether it is not used only because this is a development site and its developer gave it no mode for one; it is then used on a real server as its state says.
     * @param  list<string>  $abilities  The optional abilities it declares (INT-4).
     * @param  list<PluginSetting>  $settings  The settings its manifest declares, whether each is set, and no secret.
     * @param  ?string  $leastAuthority  The least authority its key needs at the outside system (INT-6).
     * @param  ?string  $incomingWebhookAddress  The one address its outside system calls, while it has one (INT-9).
     * @param  list<HookName>  $listensTo  The hooks it listens to.
     * @param  int  $recentFaultCount  Its faults in the last day.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public ListedCapability $capability,
        public string $interfaceVersion,
        public PluginState $state,
        public bool $fits,
        public ?string $unfitReason,
        public bool $noDevelopmentMode,
        public array $abilities,
        public array $settings,
        public ?string $leastAuthority,
        #[Format(StringFormat::Uri)] public ?string $incomingWebhookAddress,
        public array $listensTo,
        public int $recentFaultCount,
    ) {}

    /**
     * The answer for a plugin whose capability the API names.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  ListedCapability  $capability  Its capability, as the API names it.
     * @param  list<PluginSettingView>  $settings  Its settings as an admin may see them.
     * @param  ?string  $incomingWebhookAddress  Its address for incoming calls, if it has one.
     * @param  int  $recentFaultCount  Its recent faults.
     */
    public static function of(InstalledPlugin $plugin, ListedCapability $capability, array $settings, ?string $incomingWebhookAddress, int $recentFaultCount): self
    {
        return new self(
            $plugin->id,
            $plugin->name(),
            $capability,
            $plugin->manifest->contractVersion,
            $plugin->state,
            $plugin->unfit === null,
            $plugin->unfit,
            $plugin->heldOnDevelopment,
            array_map(static fn (PluginAbility $ability): string => (string) $ability->value, $plugin->manifest->abilities),
            array_map(PluginSetting::of(...), $settings),
            $plugin->manifest->leastAuthority,
            $incomingWebhookAddress,
            $plugin->manifest->listensTo,
            $recentFaultCount,
        );
    }
}

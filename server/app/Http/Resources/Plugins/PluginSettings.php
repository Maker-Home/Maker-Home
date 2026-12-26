<?php

declare(strict_types=1);

namespace App\Http\Resources\Plugins;

use App\Contracts\Capabilities\PluginAbility;
use App\Enums\Catalogue\HookName;
use App\Enums\Contract\StringFormat;
use App\Enums\Integrations\PluginState;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\PluginSettingView;

/**
 * The settings section of a plugin's page (INT-2, INT-4, INT-6, INT-9, INT-12, SEC-25, OPS-6): its state
 * and whether it fits, as its manifest describes it, with its settings and no secret. A plugin that does not fit is used for nothing, in any state. Answered only to a caller who may
 * view plugins.
 */
#[Example(['interfaceVersion' => '3', 'accessRuleVersion' => null, 'state' => 'inUse', 'fits' => true, 'unfitReason' => null, 'noDevelopmentMode' => false, 'devMode' => false, 'devModeCredentials' => null, 'abilities' => ['savesMethods'], 'leastAuthority' => 'Charges and refunds; read-only on customers.', 'incomingWebhookUrl' => 'https://server.example.org/api/v1/incomingWebhooks/Pm3xR7cV', 'listensTo' => ['person.created'], 'recentFaultCount' => 0, 'connected' => null])]
final readonly class PluginSettings
{
    /**
     * @param  ?string  $interfaceVersion  The version of its capability's interface it was built for (INT-12); null for a plugin that names no capability.
     * @param  ?string  $accessRuleVersion  The version of the contract of the check it adds to access that it was built for (INT-10, INT-12); null for a plugin that adds none.
     * @param  PluginState  $state  Its state.
     * @param  bool  $fits  Whether it is used at all. A plugin that does not fit is used for nothing, in any state: one built for another version of its interface, and on a development site one that may reach an outside system.
     * @param  ?string  $unfitReason  Why it does not fit, for an admin, saying what to do where there is something to do; null when it fits.
     * @param  bool  $noDevelopmentMode  Whether it is not used only because this is a development site and its developer gave it no mode for one; it is then used on a real server as its state says.
     * @param  bool  $devMode  Whether this development site uses it in its dev mode: either it reaches only its outside company's test account, the setting of that mode then reading as on whatever is saved and not changeable here, or its dev mode is reading alone, which only a plugin whose type of work never writes may have, or it is used by the credentials its manifest says to give it (devModeCredentials). Always false on a production site, where the setting of that mode is an ordinary one an admin switches.
     * @param  ?string  $devModeCredentials  Where this development site uses it by the credentials given, its manifest's words on which credentials to give it, such as those of a workspace kept for testing; nothing checks them. Null everywhere else.
     * @param  list<string>  $abilities  The optional abilities it declares (INT-4).
     * @param  list<PluginSetting>  $settings  The settings its manifest declares, whether each is set, and no secret.
     * @param  ?string  $leastAuthority  The least authority its key needs at the outside system (INT-6).
     * @param  ?string  $incomingWebhookUrl  The one address its outside system calls, while it has one (INT-9).
     * @param  list<HookName>  $listensTo  The hooks it listens to.
     * @param  int  $recentFaultCount  Its faults in the last day. Derived.
     * @param  ?bool  $connected  For a plugin connected by OAuth (INT-17), whether it holds its tokens, so a screen offers Connect or Disconnect; null for any other.
     */
    public function __construct(
        public ?string $interfaceVersion,
        public ?string $accessRuleVersion,
        public PluginState $state,
        public bool $fits,
        public ?string $unfitReason,
        public bool $noDevelopmentMode,
        public bool $devMode,
        public ?string $devModeCredentials,
        public array $abilities,
        public array $settings,
        public ?string $leastAuthority,
        #[Format(StringFormat::Uri)] public ?string $incomingWebhookUrl,
        public array $listensTo,
        #[Derived] public int $recentFaultCount,
        public ?bool $connected = null,
    ) {}

    /**
     * The section of a plugin.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  list<PluginSettingView>  $settings  Its settings as an admin may see them.
     * @param  ?string  $incomingWebhookUrl  Its address for incoming calls, if it has one.
     * @param  int  $recentFaultCount  Its recent faults.
     * @param  array<string, array<string, string>>  $entryNames  For each map of picks, by its key, the names of the entries of the core's list it is keyed by.
     * @param  ?bool  $connected  For a plugin connected by OAuth, whether it holds its tokens; null for any other.
     */
    public static function of(InstalledPlugin $plugin, array $settings, ?string $incomingWebhookUrl, int $recentFaultCount, array $entryNames = [], ?bool $connected = null): self
    {
        return new self(
            $plugin->manifest->contractVersion,
            $plugin->manifest->accessRuleVersion,
            $plugin->state,
            $plugin->unfit === null,
            $plugin->unfit,
            $plugin->heldOnDevelopment,
            $plugin->devMode(),
            $plugin->devModeCredentials,
            array_map(static fn (PluginAbility $ability): string => (string) $ability->value, $plugin->manifest->abilities),
            array_map(static fn (PluginSettingView $view): PluginSetting => PluginSetting::of($view, $plugin->manifest->setting($view->key), $entryNames[$view->key] ?? []), $settings),
            $plugin->manifest->leastAuthority,
            $incomingWebhookUrl,
            $plugin->manifest->listensTo,
            $recentFaultCount,
            $connected,
        );
    }
}

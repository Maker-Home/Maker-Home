<?php

declare(strict_types=1);

namespace App\Http\Resources\Providers;

use App\Contracts\Capabilities\ProviderAbility;
use App\Enums\Catalogue\HookName;
use App\Enums\Contract\StringFormat;
use App\Enums\Integrations\ListedCapability;
use App\Enums\Integrations\ProviderState;
use App\Support\Contract\Format;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\ProviderSettingView;
use App\Support\PublicId;

/**
 * An installed provider, as its manifest describes it, as the API gives it (docs/design.md INT-2, INT-4,
 * INT-6, INT-9, INT-12, SEC-25, OPS-6), with whether it fits: one that does not is handed to nothing,
 * whatever its state says.
 */
final readonly class Provider
{
    /**
     * @param  PublicId  $id  Its id.
     * @param  string  $name  The name in its manifest.
     * @param  ListedCapability  $capability  The capability it implements.
     * @param  string  $interfaceVersion  The version of the interface it was built for (INT-12).
     * @param  ProviderState  $state  Its state.
     * @param  bool  $fits  Whether the registry hands it out at all. A provider that does not fit is handed to nothing, whatever its state says: one built for another version of its interface, one whose folder has changed since an admin accepted it (an update waiting), and on a developer's machine one that may reach an outside system.
     * @param  ?string  $unfitReason  Why it does not fit, for an admin, saying what to do where there is something to do; null when it fits.
     * @param  list<string>  $abilities  The optional abilities it declares (INT-4).
     * @param  list<ProviderSetting>  $settings  The settings its manifest declares, whether each is set, and no secret.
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
        public ProviderState $state,
        public bool $fits,
        public ?string $unfitReason,
        public array $abilities,
        public array $settings,
        public ?string $leastAuthority,
        #[Format(StringFormat::Uri)] public ?string $incomingWebhookAddress,
        public array $listensTo,
        public int $recentFaultCount,
    ) {}

    /**
     * The answer for a provider whose capability the API names.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ListedCapability  $capability  Its capability, as the API names it.
     * @param  list<ProviderSettingView>  $settings  Its settings as an admin may see them.
     * @param  ?string  $incomingWebhookAddress  Its address for incoming calls, if it has one.
     * @param  int  $recentFaultCount  Its recent faults.
     */
    public static function of(InstalledProvider $provider, ListedCapability $capability, array $settings, ?string $incomingWebhookAddress, int $recentFaultCount): self
    {
        return new self(
            $provider->id,
            $provider->name(),
            $capability,
            $provider->manifest->contractVersion,
            $provider->state,
            $provider->unfit === null,
            $provider->unfit,
            array_map(static fn (ProviderAbility $ability): string => (string) $ability->value, $provider->manifest->abilities),
            array_map(ProviderSetting::of(...), $settings),
            $provider->manifest->leastAuthority,
            $incomingWebhookAddress,
            $provider->manifest->listensTo,
            $recentFaultCount,
        );
    }
}

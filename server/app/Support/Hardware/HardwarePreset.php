<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Support\IntegrationKeys\AllowedNetworks;

/**
 * What a type of hardware presets for its device's key (docs/design.md HW-3, HW-4, API-22): the values a
 * page sends to make the key, as for any key. It is a preset and no rule: the key holds what it was
 * given, and an admin may give it other values. Told by {@see HardwareType::preset()} alone.
 */
final readonly class HardwarePreset
{
    /**
     * @param  list<Permission>  $permissions  What the key is given: its type's own and those of every layout it states.
     * @param  int  $heartbeatIntervalSeconds  How often the key is expected to call at least, in seconds.
     * @param  AllowedNetworks  $allowedNetworks  Where the key may be used from: the building's network.
     */
    public function __construct(
        public array $permissions,
        public int $heartbeatIntervalSeconds,
        public AllowedNetworks $allowedNetworks,
    ) {}

    /**
     * The preset as the catalogue gives it.
     *
     * @return array{permissions: list<string>, heartbeatIntervalSeconds: int, allowedNetworks: array{buildingNetwork: bool, ranges: list<string>}}
     */
    public function toCatalogue(): array
    {
        return [
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $this->permissions),
            'heartbeatIntervalSeconds' => $this->heartbeatIntervalSeconds,
            'allowedNetworks' => $this->allowedNetworks->toStored(),
        ];
    }
}

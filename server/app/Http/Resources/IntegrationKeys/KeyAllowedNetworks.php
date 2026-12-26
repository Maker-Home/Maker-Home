<?php

declare(strict_types=1);

namespace App\Http\Resources\IntegrationKeys;

use App\Support\Contract\Example;
use App\Support\IntegrationKeys\AllowedNetworks;

/**
 * Where an integration key may be used from (API-22, SEC-60): the building's network by
 * reference, and ranges of the key's own.
 */
#[Example(['buildingNetwork' => true, 'ranges' => ['203.0.113.0/24']])]
final readonly class KeyAllowedNetworks
{
    /**
     * @param  bool  $buildingNetwork  Whether the key may be used from the building network, the setting buildingNetworkRanges, as it stands at each call: only on a connection straight from the building, never through the tunnel.
     * @param  list<string>  $ranges  The key's own IP addresses and ranges, each in its canonical form, such as 203.0.113.0/24 for 203.0.113.7/24.
     */
    public function __construct(
        public bool $buildingNetwork,
        public array $ranges,
    ) {}

    /**
     * The answer for a setting.
     *
     * @param  AllowedNetworks  $networks  The setting.
     */
    public static function of(AllowedNetworks $networks): self
    {
        return new self($networks->buildingNetwork, $networks->ranges);
    }
}

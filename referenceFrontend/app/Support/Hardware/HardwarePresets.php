<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\Decode;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareType;
use App\ApiClient\MakeIntegrationKeyRequest;
use App\ApiClient\MakeIntegrationKeyRequestAllowedNetworks;
use App\ApiClient\Omitted;
use App\ApiClient\UnexpectedAnswer;

/**
 * The key a piece of hardware is set up with (docs/design.md HW-3, HW-4): `makeIntegrationKey` with the
 * piece's name as the key's name, its id, and its type's preset, the permissions, the pace and the
 * allowed networks the catalogue of hardware types gives each type (`x-catalogues.hardwareTypes`), as the
 * generated client carries it ({@see HardwareType::preset()}). No call reads the contract.
 */
final readonly class HardwarePresets
{
    /**
     * What `makeIntegrationKey` is sent to set a piece up.
     *
     * @param  Hardware  $piece  The piece, as the API read it.
     * @param  ?string  $sendTo  The address to send the key to, for a type whose key is sent (HW-4); null for none.
     *
     * @throws UnexpectedAnswer When the piece is of a type the client does not know.
     */
    public function setUp(Hardware $piece, ?string $sendTo = null): MakeIntegrationKeyRequest
    {
        $type = $piece->type instanceof HardwareType ? $piece->type : HardwareType::tryFrom($piece->type);
        if ($type === null) {
            throw new UnexpectedAnswer('The piece is of a type of hardware the client does not know.');
        }
        $preset = $type->preset();
        $networks = $preset['allowedNetworks'];

        return new MakeIntegrationKeyRequest(
            $piece->name,
            $preset['permissions'],
            heartbeatIntervalSeconds: $preset['heartbeatIntervalSeconds'],
            hardwareId: $piece->id,
            allowedNetworks: new MakeIntegrationKeyRequestAllowedNetworks($networks['buildingNetwork'], array_map(Decode::asString(...), $networks['ranges'])),
            sendTo: $sendTo ?? Omitted::Field,
        );
    }
}

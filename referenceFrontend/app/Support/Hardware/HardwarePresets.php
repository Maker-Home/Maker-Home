<?php

declare(strict_types=1);

namespace App\Support\Hardware;

use App\ApiClient\ApiClient;
use App\ApiClient\Decode;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareType;
use App\ApiClient\MakeIntegrationKeyRequest;
use App\ApiClient\MakeIntegrationKeyRequestAllowedNetworks;
use App\ApiClient\Refusal;
use App\ApiClient\UnexpectedAnswer;

/**
 * The key a piece of hardware is set up with (docs/design.md HW-3, HW-4): `makeIntegrationKey` with the
 * piece's name as the key's name, its id, and its type's preset, the permissions, the pace and the
 * allowed networks the catalogue of hardware types gives each type (`x-catalogues.hardwareTypes`). The
 * generated client carries no preset, so the catalogue is read from the server's contract
 * (`readSpecification`), at each set-up and never kept, so a preset changed on the server is the one
 * sent.
 */
final readonly class HardwarePresets
{
    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * What `makeIntegrationKey` is sent to set a piece up.
     *
     * @param  Hardware  $piece  The piece, as the API read it.
     * @return MakeIntegrationKeyRequest|Refusal The refusal of the read of the contract.
     *
     * @throws UnexpectedAnswer When the contract gives no preset for the piece's type.
     */
    public function setUp(Hardware $piece): MakeIntegrationKeyRequest|Refusal
    {
        $contract = $this->api->readSpecification();
        if ($contract instanceof Refusal) {
            return $contract;
        }
        $type = $piece->type instanceof HardwareType ? $piece->type->value : $piece->type;
        $types = Decode::asObject(Decode::field(Decode::asObject(Decode::field($contract, 'x-catalogues')), 'hardwareTypes'));
        $preset = Decode::asObject(Decode::field(Decode::asObject(Decode::field($types, $type)), 'preset'));
        $pace = Decode::field($preset, 'heartbeatIntervalSeconds');
        $networks = Decode::field($preset, 'allowedNetworks');

        return new MakeIntegrationKeyRequest(
            $piece->name,
            array_map(Decode::asString(...), Decode::asList(Decode::field($preset, 'permissions'))),
            heartbeatIntervalSeconds: $pace === null ? null : Decode::asInt($pace),
            hardwareId: $piece->id,
            allowedNetworks: $networks === null ? null : self::networks(Decode::asObject($networks)),
        );
    }

    /**
     * A preset's allowed networks, as `makeIntegrationKey` takes them.
     *
     * @param  array<string, mixed>  $networks  The preset's object.
     *
     * @throws UnexpectedAnswer When it is not the shape the contract gives.
     */
    private static function networks(array $networks): MakeIntegrationKeyRequestAllowedNetworks
    {
        return new MakeIntegrationKeyRequestAllowedNetworks(
            Decode::asBool(Decode::field($networks, 'buildingNetwork')),
            array_map(Decode::asString(...), Decode::asList(Decode::field($networks, 'ranges'))),
        );
    }
}

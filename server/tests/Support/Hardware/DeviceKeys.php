<?php

declare(strict_types=1);

namespace Tests\Support\Hardware;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\HardwareType;
use App\Enums\Catalogue\Permission;
use App\Models\Hardware\Hardware;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * Devices' keys for the tests (docs/design.md HW-3, HW-4): a key tied to a piece of hardware, given its
 * type's preset, made as `makeIntegrationKey` makes one, either through the operation's body or through the
 * integration keys' service. The preset names the building's network, so a test that calls with such a
 * key lets its own address in ({@see BuildingNetwork::allowLoopback()}).
 */
final class DeviceKeys
{
    /**
     * The body of `makeIntegrationKey` that sets up a piece of hardware with its type's preset.
     *
     * @param  string  $hardwareId  The piece's public id.
     * @param  HardwareType  $type  Its type.
     * @param  ?string  $name  What the key is called; a name of its own where none is given.
     * @return array{name: string, permissions: list<string>, heartbeatIntervalSeconds: int, allowedNetworks: array{buildingNetwork: bool, ranges: list<string>}, hardwareId: string}
     */
    public static function body(string $hardwareId, HardwareType $type, ?string $name = null): array
    {
        $preset = $type->preset()->toCatalogue();

        return [
            'name' => $name ?? 'Device '.bin2hex(random_bytes(4)),
            'permissions' => $preset['permissions'],
            'heartbeatIntervalSeconds' => $preset['heartbeatIntervalSeconds'],
            'allowedNetworks' => $preset['allowedNetworks'],
            'hardwareId' => $hardwareId,
        ];
    }

    /**
     * A key tied to a piece of hardware, made through the integration keys' service with its type's
     * preset, or with other permissions where they are given, by a maker named, with a person acting.
     *
     * @param  Application  $app  The application.
     * @param  Hardware  $hardware  The piece, which holds no working key.
     * @param  PublicId  $maker  The person who makes it.
     * @param  ?list<Permission>  $permissions  What it is given; null for its type's preset.
     *
     * @throws \LogicException When the key is refused, which a piece in use with no working key never is.
     */
    public static function make(Application $app, Hardware $hardware, PublicId $maker, ?array $permissions = null): MadeKey
    {
        $preset = $hardware->typeOf()->preset();
        $made = $app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): MadeKey|Refusal => DB::transaction(static fn (): MadeKey|Refusal => $app->make(IntegrationKeyService::class)->makeTied(
            $hardware,
            $hardware->name,
            $permissions ?? $preset->permissions,
            null,
            $preset->heartbeatIntervalSeconds,
            $maker,
            null,
            $preset->allowedNetworks,
        )));
        if ($made instanceof Refusal) {
            throw new \LogicException('A device\'s key was refused: '.$made->devMessage);
        }

        return $made;
    }
}

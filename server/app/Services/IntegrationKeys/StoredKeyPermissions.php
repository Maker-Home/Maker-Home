<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Permission;
use App\Services\Hardware\PointedEvents;
use App\Support\Permissions\KeyHolding;
use App\Support\PublicId;

/**
 * What a key holds (docs/design.md PRM-12, API-17, R71), read for the permission function: nothing once
 * it is revoked or past its end; while it is live, a general key holds what it was given that its
 * maker's roles still give, and nothing while its maker is suspended, and a key of fixed shape holds its
 * shape ({@see IntegrationKeyService::heldBy()}). A frontend's key
 * holds `system.callerAddress.state` alone, so it is the one key whose stated address is believed
 * (SEC-54). A hardware's key of a type that is pointed at an event holds its shape only at the event its
 * hardware reaches now ({@see PointedEvents}), read at each call (HW-11); every other key holds what it
 * holds for every record.
 */
final readonly class StoredKeyPermissions implements KeyPermissions
{
    /**
     * @param  IntegrationKeyService  $keys  The keys.
     * @param  PointedEvents  $pointed  The event a piece of hardware reaches now.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private PointedEvents $pointed,
    ) {}

    /**
     * What a key holds now.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    #[\Override]
    public function heldBy(PublicId $integrationKeyId): array
    {
        return $this->keys->heldBy($integrationKeyId);
    }

    /**
     * What a key holds now, and where: the event its hardware reaches now, for a key of hardware pointed at
     * an event, read only where the key holds anything; every record for any other.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     */
    #[\Override]
    public function holdingOf(PublicId $integrationKeyId): KeyHolding
    {
        $found = $this->keys->keyAndStanding($integrationKeyId);
        if ($found === null) {
            return KeyHolding::everyRecord([]);
        }
        [$key, $standing] = $found;
        if ($standing->hardwareType?->pointsAtAnEvent() !== true) {
            return KeyHolding::everyRecord($standing->held);
        }

        return KeyHolding::atOneEvent($standing->held, $standing->held === [] || $key->hardware_id === null ? null : $this->pointed->eventKeyReachedBy($key->hardware_id));
    }
}

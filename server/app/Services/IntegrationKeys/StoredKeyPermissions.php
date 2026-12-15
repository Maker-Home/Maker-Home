<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\Permissions\KeyPermissions;
use App\Enums\Catalogue\Permission;
use App\Services\Hardware\PointedSessions;
use App\Support\Permissions\KeyGrant;
use App\Support\PublicId;

/**
 * What a key holds (docs/design.md PRM-12, API-17, R71), read for the permission function: nothing once
 * it is revoked or past its end; while it is live, what it was given, whatever becomes of its maker,
 * narrowed by the hardware it is tied to where it is ({@see IntegrationKeyService::listGrantedPermissions()}). A frontend's
 * key holds `system.callerAddress.state` alone, so it is the one key whose stated address is believed
 * (SEC-54). A key tied to hardware of a type that is pointed at an event holds what an instructor of a class
 * holds over it only at the event its hardware reaches now ({@see PointedSessions}), read at each call (HW-11),
 * which takes away and never gives, and the rest of what it holds for every record; every other key holds
 * what it holds for every record.
 */
final readonly class StoredKeyPermissions implements KeyPermissions
{
    /**
     * @param  IntegrationKeyService  $keys  The keys.
     * @param  PointedSessions  $pointed  The event a piece of hardware reaches now.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private PointedSessions $pointed,
    ) {}

    /**
     * What a key holds now.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     * @return list<Permission>
     */
    #[\Override]
    public function listGranted(PublicId $integrationKeyId): array
    {
        return $this->keys->listGrantedPermissions($integrationKeyId);
    }

    /**
     * What a key holds now, and where: the event its hardware reaches now, for a key tied to hardware
     * pointed at an event, read only where the key holds anything, where the permission function holds what
     * an instructor holds at that event alone; every record for any other.
     *
     * @param  PublicId  $integrationKeyId  The key's id.
     */
    #[\Override]
    public function getGrant(PublicId $integrationKeyId): KeyGrant
    {
        $found = $this->keys->getKeyAndStatus($integrationKeyId);
        if ($found === null) {
            return KeyGrant::everyRecord([]);
        }
        [$key, $standing] = $found;
        if ($standing->hardwareType?->isPointedAtSession() !== true) {
            return KeyGrant::everyRecord($standing->granted);
        }

        return KeyGrant::atOneSession($standing->granted, $standing->granted === [] || $key->hardware_id === null ? null : $this->pointed->sessionKeyReachedBy($key->hardware_id));
    }

    /**
     * What each of some keys holds now, and where, as {@see getGrant()} answers for one, read in three
     * statements however many: the keys, their hardware, and the events the hardware pointed at an event
     * reaches now.
     *
     * @param  list<PublicId>  $integrationKeyIds  The keys' ids.
     * @return array<string, KeyGrant> By the key's id; a key not on file holds nothing.
     */
    #[\Override]
    public function getGrants(array $integrationKeyIds): array
    {
        $found = $this->keys->listGrantedPermissionsByKey($integrationKeyIds);
        $pointing = [];
        foreach ($found as [$key, $held, $hardwareType]) {
            if ($hardwareType?->isPointedAtSession() === true && $held !== [] && $key->hardware_id !== null) {
                $pointing[] = $key->hardware_id;
            }
        }
        $reached = $this->pointed->sessionKeysReachedBy(array_values(array_unique($pointing)));
        $holdings = [];
        foreach ($integrationKeyIds as $integrationKeyId) {
            [$key, $held, $hardwareType] = $found[$integrationKeyId->value] ?? [null, [], null];
            $holdings[$integrationKeyId->value] = $key === null || $hardwareType?->isPointedAtSession() !== true
                ? KeyGrant::everyRecord($held)
                : KeyGrant::atOneSession($held, $key->hardware_id === null ? null : ($reached[$key->hardware_id] ?? null));
        }

        return $holdings;
    }
}

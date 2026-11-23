<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * Each hardware type's facts, as the catalogue must give them (docs/design.md D38, HW-3, HW-9): its own
 * permissions, the types of place it may be located at, the layouts it draws, null for a type that states
 * none, and the preset of its device's key: the permissions, pace and allowed networks a page sends to
 * make it, and whether it takes releases (HW-15). A type added to the catalogue adds its row here.
 */
final class HardwareTypes
{
    /** The allowed networks every preset gives: the building's network alone. */
    private const array BUILDING = ['buildingNetwork' => true, 'ranges' => []];

    /** @var array<string, array{permissions: list<string>, locationTypes: list<string>, layouts: ?list<string>, preset: array{permissions: list<string>, heartbeatIntervalSeconds: int, allowedNetworks: array{buildingNetwork: bool, ranges: list<string>}}, takesReleases: bool}> */
    public const array ROWS = [
        'reader' => ['permissions' => ['access.check.start'], 'locationTypes' => ['tool', 'area'], 'layouts' => null, 'preset' => ['permissions' => ['access.check.start'], 'heartbeatIntervalSeconds' => 30, 'allowedNetworks' => self::BUILDING], 'takesReleases' => true],
        'wallDisplay' => ['permissions' => [], 'locationTypes' => ['tool', 'area'], 'layouts' => ['whosHere', 'upcomingEvents'], 'preset' => ['permissions' => ['access.presence.view'], 'heartbeatIntervalSeconds' => 60, 'allowedNetworks' => self::BUILDING], 'takesReleases' => false],
        'checkInTablet' => ['permissions' => ['events.checkIn.make', 'events.signatureRequest.make'], 'locationTypes' => ['area'], 'layouts' => null, 'preset' => ['permissions' => ['events.checkIn.make', 'events.signatureRequest.make'], 'heartbeatIntervalSeconds' => 60, 'allowedNetworks' => self::BUILDING], 'takesReleases' => false],
    ];
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * What each type of hardware states (docs/design.md HW-2, HW-9, ACC-24, SEC-60), written by hand: the
 * permissions its key holds, where it may be located, its pace, that it works only from the building's
 * network, and the layouts it draws, null for a type that states none. A type added to the catalogue adds
 * its row here.
 */
final class HardwareTypes
{
    /** @var array<string, array{permissions: list<string>, locationTypes: list<string>, heartbeatIntervalSeconds: int, buildingNetworkOnly: bool, layouts: ?list<string>}> */
    public const array ROWS = [
        'reader' => ['permissions' => ['access.check.start'], 'locationTypes' => ['tool', 'area'], 'heartbeatIntervalSeconds' => 30, 'buildingNetworkOnly' => true, 'layouts' => null],
        'wallDisplay' => ['permissions' => [], 'locationTypes' => ['tool', 'area'], 'heartbeatIntervalSeconds' => 60, 'buildingNetworkOnly' => true, 'layouts' => ['whosHere', 'upcomingEvents']],
        'checkInTablet' => ['permissions' => ['events.checkIn.make'], 'locationTypes' => ['area'], 'heartbeatIntervalSeconds' => 60, 'buildingNetworkOnly' => true, 'layouts' => null],
    ];
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission keys of the area access, as the catalogue must give them (docs/design.md API-10, PRM-2,
 * PRM-12, PRM-14, PRM-15, R190), written by hand: for each key its level (`apart` where it stands apart
 * from the levels), the relationships to a record that also give it, whether it is for a person only,
 * whether holding it reads personal data, whether good standing gives it, and the types of record a
 * holding of it may be limited to. A key added to the area adds its row here.
 */
final class AccessPermissions
{
    /** The area every key here belongs to. */
    public const string AREA = 'access';

    /** @var array<string, array{level: string, relationships: list<string>, personOnly: bool, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}> */
    public const array ROWS = [
        'access.check.start' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.printedCode.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.printedCode.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.badgeEnrollment.enroll' => ['level' => 'none', 'relationships' => ['own'], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.badgeEnrollment.view' => ['level' => 'view', 'relationships' => ['own'], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.badgeEnrollment.revoke' => ['level' => 'apart', 'relationships' => ['own'], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.accessCard.view' => ['level' => 'view', 'relationships' => ['own'], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.accessCard.assign' => ['level' => 'apart', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.accessCard.unassign' => ['level' => 'apart', 'relationships' => ['own'], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'access.hardware.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'access.hardware.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => true, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'access.tool.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'access.tool.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'access.area.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'access.area.manage' => ['level' => 'manage', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'access.outOfService.mark' => ['level' => 'edit', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'access.record.view' => ['level' => 'view', 'relationships' => [], 'personOnly' => false, 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
    ];
}

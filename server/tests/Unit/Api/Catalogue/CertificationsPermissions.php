<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission keys of the area certifications, as the catalogue must give them (docs/design.md API-10, PRM-2,
 * PRM-12, PRM-14, PRM-15, R190), written by hand: for each key its level (`apart` where it stands apart
 * from the levels), the relationships to a record that also give it, whether it is for a person only,
 * whether holding it reads personal data, whether good standing gives it, and the types of record a
 * holding of it may be limited to. A key added to the area adds its row here.
 */
final class CertificationsPermissions
{
    /** The area every key here belongs to. */
    public const string AREA = 'certifications';

    /** @var array<string, array{level: string, relationships: list<string>, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}> */
    public const array ROWS = [
        'certifications.certification.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area', 'course']],
        'certifications.certification.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area']],
        'certifications.certificationHolding.view' => ['level' => 'view', 'relationships' => ['own', 'householdAdult'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area', 'course']],
        'certifications.certificationHolding.create' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area', 'course']],
        'certifications.certificationHolding.revoke' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['area', 'course']],
    ];
}

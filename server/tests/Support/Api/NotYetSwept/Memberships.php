<?php

declare(strict_types=1);

namespace Tests\Support\Api\NotYetSwept;

/**
 * The writes of the operations in `app/Http/Controllers/Api/Memberships` that declare nothing yet of the record's
 * version tag, waiting for their sweep ({@see NotYetSweptTable}).
 */
final class Memberships
{
    /** @var list<string> The operations, by id. */
    public const array OPERATIONS = [
        'addMembershipPerson',
        'assignMembership',
        'cancelMembership',
        'cancelMembershipInvitation',
        'changeMembershipPlan',
        'changePlan',
        'clearGraceExtension',
        'createPlan',
        'endMembership',
        'extendGrace',
        'previewMembershipPlanChange',
        'reactivateMembership',
        'removeMembershipPerson',
        'removeMembershipPlanChange',
        'sendMembershipPersonSetUpLink',
        'setMembershipInvitationResponse',
        'startMembershipPurchase',
    ];
}

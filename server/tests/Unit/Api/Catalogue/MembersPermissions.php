<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission keys of the area members, as the catalogue must give them (docs/design.md API-10, PRM-2,
 * PRM-12, PRM-14, PRM-15, R190), written by hand: for each key its level (`apart` where it stands apart
 * from the levels), the relationships to a record that also give it, whether it is for a person only,
 * whether holding it reads personal data, whether good standing gives it, and the types of record a
 * holding of it may be limited to. A key added to the area adds its row here.
 */
final class MembersPermissions
{
    /** The area every key here belongs to. */
    public const string AREA = 'members';

    /** @var array<string, array{level: string, relationships: list<string>, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}> */
    public const array ROWS = [
        'members.person.list' => ['level' => 'view', 'relationships' => ['student'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult', 'guardian', 'student'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.viewAge' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.create' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.update' => ['level' => 'edit', 'relationships' => ['own', 'guardian'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.correct' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.merge' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.mergeWithSignIn' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.suspend' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.person.refresh' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.guardian.manage' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.membership.list' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.membership.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.membership.assign' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.plan.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.signIn.own' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.signInAddress.changeForAnother' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.secondFactor.reset' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.signIn.revoke' => ['level' => 'apart', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.agreement.view' => ['level' => 'view', 'relationships' => ['own', 'guardian'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.agreement.sign' => ['level' => 'none', 'relationships' => ['own', 'guardian', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.agreement.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.agreement.recordPaper' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.membership.change' => ['level' => 'edit', 'relationships' => ['own', 'payer'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.household.manage' => ['level' => 'edit', 'relationships' => ['payer'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.membershipInvitation.respond' => ['level' => 'none', 'relationships' => ['scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.joining.own' => ['level' => 'none', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.joining.approve' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.handOver.start' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.handOver.use' => ['level' => 'none', 'relationships' => ['scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.linkToken.end' => ['level' => 'none', 'relationships' => ['scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.profileField.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.websiteDirectory.own' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.websiteDirectory.search' => ['level' => 'none', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => true, 'mayBeLimitedTo' => []],
        'members.privatePhoto.set' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.courseField.set' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['course']],
        'members.appData.own' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.recurringItem.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult', 'scopeSubject'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.recurringItem.list' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.recurringItem.take' => ['level' => 'none', 'relationships' => ['own', 'payer', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.recurringItem.assign' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.itemUnit.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.itemUnit.manage' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.itemWaitlist.join' => ['level' => 'none', 'relationships' => ['own', 'payer'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.itemWaitlist.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.itemWaitlist.leave' => ['level' => 'edit', 'relationships' => ['own', 'payer'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.activity.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'members.identityCheck.record' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['course']],
        'members.identityCheck.view' => ['level' => 'apart', 'relationships' => ['own'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => ['course']],
        'members.referral.own' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => true, 'mayBeLimitedTo' => []],
    ];
}

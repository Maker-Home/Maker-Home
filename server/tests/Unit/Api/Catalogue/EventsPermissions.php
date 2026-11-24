<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Catalogue;

/**
 * The permission keys of the area events, as the catalogue must give them (docs/design.md API-10, PRM-2,
 * PRM-12, PRM-14, PRM-15, R190), written by hand: for each key its level (`apart` where it stands apart
 * from the levels), the relationships to a record that also give it, whether it is for a person only,
 * whether holding it reads personal data, whether good standing gives it, and the types of record a
 * holding of it may be limited to. A key added to the area adds its row here.
 */
final class EventsPermissions
{
    /** The area every key here belongs to. */
    public const string AREA = 'events';

    /** @var array<string, array{level: string, relationships: list<string>, readsPersonalData: bool, heldInGoodStanding: bool, mayBeLimitedTo: list<string>}> */
    public const array ROWS = [
        'events.category.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.course.view' => ['level' => 'view', 'relationships' => ['audience'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.course.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.courseInstructor.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.courseInstructor.edit' => ['level' => 'manage', 'relationships' => ['own', 'courseInstructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.demand.view' => ['level' => 'view', 'relationships' => ['courseInstructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.event.viewAll' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.event.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.event.mine.view' => ['level' => 'none', 'relationships' => ['audience'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.class.schedule' => ['level' => 'none', 'relationships' => ['own', 'courseInstructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventText.edit' => ['level' => 'manage', 'relationships' => ['instructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.courseText.edit' => ['level' => 'manage', 'relationships' => ['courseInstructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.event.message' => ['level' => 'manage', 'relationships' => ['instructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.registration.register' => ['level' => 'none', 'relationships' => ['own', 'guardian'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventRegistration.view' => ['level' => 'view', 'relationships' => ['own', 'payer', 'householdAdult', 'guardian', 'scopeSubject'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventRegistration.cancel' => ['level' => 'manage', 'relationships' => ['own', 'guardian', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventRegistration.reissuePass' => ['level' => 'manage', 'relationships' => ['own', 'guardian'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.registration.viewAll' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventRoster.view' => ['level' => 'view', 'relationships' => ['instructor'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.registration.manage' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.attendance.take' => ['level' => 'edit', 'relationships' => ['instructor'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.checkIn.make' => ['level' => 'edit', 'relationships' => ['instructor'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.signatureRequest.create' => ['level' => 'edit', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventRegistration.mine.confirmAddress' => ['level' => 'none', 'relationships' => ['scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventWaitlistEntry.view' => ['level' => 'view', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventWaitlistEntry.delete' => ['level' => 'manage', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.waitlistPurchase.create' => ['level' => 'manage', 'relationships' => ['own', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.calendarFeed.mine.resetAddress' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.classRequest.mine.create' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.classRequest.view' => ['level' => 'view', 'relationships' => ['own'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.classRequest.manage' => ['level' => 'edit', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.teachingOffer.mine.create' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.teachingOffer.view' => ['level' => 'view', 'relationships' => ['own'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.teachingOffer.mine.delete' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.teachingOffer.decide' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.instructorApplication.mine.create' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.instructorApplication.view' => ['level' => 'view', 'relationships' => ['own'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.instructorApplication.mine.delete' => ['level' => 'none', 'relationships' => ['own'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.instructorApplication.decide' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.changeRequest.make' => ['level' => 'none', 'relationships' => ['instructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventChangeRequest.view' => ['level' => 'manage', 'relationships' => ['instructor'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.changeRequest.decide' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.registrationBlock.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.registrationBlock.decide' => ['level' => 'apart', 'relationships' => [], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.noShowAppeal.mine.create' => ['level' => 'none', 'relationships' => ['own', 'guardian', 'scopeSubject'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.closure.view' => ['level' => 'view', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.closure.declare' => ['level' => 'manage', 'relationships' => [], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.timeEntry.record' => ['level' => 'none', 'relationships' => ['own', 'instructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.timeEntry.view' => ['level' => 'view', 'relationships' => ['instructor'], 'readsPersonalData' => true, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
        'events.eventWalkInCode.mine.create' => ['level' => 'none', 'relationships' => ['instructor'], 'readsPersonalData' => false, 'heldInGoodStanding' => false, 'mayBeLimitedTo' => []],
    ];
}

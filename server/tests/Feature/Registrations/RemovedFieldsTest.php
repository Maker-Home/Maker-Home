<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;

/**
 * Nothing is named for one agreement (docs/design.md ACC-30): the names that once said one agreement was the
 * waiver are answered by no event, course, registrant or check-in, and a course sent the old name of its
 * on/off is refused it as a field it does not take. This file names them on purpose, so the standards test's
 * rule for the word passes over it.
 */
final class RemovedFieldsTest extends SignatureRequestsTestCase
{
    /** The fields no answer carries any more. */
    private const array REMOVED = ['waiverAsked', 'waiverCurrent', 'waiverStillToSign', 'waiverSigners', 'waiverAddressHint', 'waiverGuardianOnRecord'];

    public function test_an_event_a_course_a_registrant_and_a_check_in_carry_none_of_the_removed_fields(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);
        $course = $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Sample course'], [...$admin, 'Idempotency-Key' => 'removed-'.$this->unknownId()->value])->assertStatus(201);
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $this->newAgreement();
        $registration = $this->registered($event, $this->member(null));
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $checkIn = $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
        $read = $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200);
        $roster = $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $as)->assertStatus(200);

        foreach (['course' => $course->json(), 'event' => $read->json(), 'check-in' => $checkIn->json(), 'registrant' => $roster->json('items.0')] as $answer => $fields) {
            $this->assertIsArray($fields, $answer);
            $this->assertSame([], array_values(array_intersect(self::REMOVED, array_keys($fields))), $answer);
        }
    }

    public function test_a_course_sent_the_old_name_of_its_on_off_is_refused_it(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsCourseCreate, Permission::EventsCourseDelete, Permission::EventsCourseEdit, Permission::EventsCourseInstructorCreate, Permission::EventsCourseInstructorDelete, Permission::EventsCourseView]);

        $this->callOperationFromRead('POST', '/api/v1/courses', ['name' => 'Old name', 'waiverAsked' => false], [...$admin, 'Idempotency-Key' => 'removed-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }
}

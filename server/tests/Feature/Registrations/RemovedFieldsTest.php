<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;

/**
 * Nothing is named for one agreement (docs/design.md ACC-30): the names that once said one agreement was the
 * waiver are answered by no session, program, registrant or check-in, and a program sent the old name of its
 * on/off is refused it as a field it does not take. This file names them on purpose, so the standards test's
 * rule for the word passes over it.
 */
final class RemovedFieldsTest extends SignatureRequestsTestCase
{
    /** The fields no answer carries any more. */
    private const array REMOVED = ['waiverAsked', 'waiverCurrent', 'waiverStillToSign', 'waiverSigners', 'waiverAddressHint', 'waiverGuardianOnRecord'];

    public function test_an_event_a_program_a_registrant_and_a_check_in_carry_none_of_the_removed_fields(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);
        $program = $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Sample program'], [...$admin, 'Idempotency-Key' => 'removed-'.$this->unknownId()->value])->assertStatus(201);
        $session = $this->sessionWithAgeLines([], $this->at(3), agreementsAsked: true);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $this->newAgreement();
        $registration = $this->registered($session, $this->member(null));
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(person: $teacher);

        $checkIn = $this->checkIn($session, $registration, $as)->assertStatus(201);
        $read = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id, headers: $as)->assertStatus(200);
        $roster = $this->callOperation('GET', '/api/v1/sessions/'.$session->public_id.'/registrations', headers: $as)->assertStatus(200);

        foreach (['program' => $program->json(), 'event' => $read->json(), 'check-in' => $checkIn->json(), 'registrant' => $roster->json('items.0')] as $answer => $fields) {
            $this->assertIsArray($fields, $answer);
            $this->assertSame([], array_values(array_intersect(self::REMOVED, array_keys($fields))), $answer);
        }
    }

    public function test_a_program_sent_the_old_name_of_its_on_off_is_refused_it(): void
    {
        [, $admin] = $this->signedIn([Permission::EventsProgramCreate, Permission::EventsProgramDelete, Permission::EventsProgramEdit, Permission::EventsProgramInstructorCreate, Permission::EventsProgramInstructorDelete, Permission::EventsProgramView]);

        $this->callOperationFromRead('POST', '/api/v1/programs', ['type' => 'class', 'name' => 'Old name', 'waiverAsked' => false], [...$admin, 'Idempotency-Key' => 'removed-'.$this->unknownId()->value])
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
    }
}

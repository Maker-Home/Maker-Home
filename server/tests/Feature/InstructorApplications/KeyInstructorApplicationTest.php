<?php

declare(strict_types=1);

namespace Tests\Feature\InstructorApplications;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key accepts and declines an instructor application (docs/design.md EVT-41, CERT-11, API-22,
 * AUD-1): a key given the permissions ends an application, and the application, and the grant of the program's
 * certification an acceptance makes, name the key and no person, with the key as the audit entry's actor. A
 * repeat of the same press ends it once and grants once. The answer shows nobody who ended it, so it gains no
 * field.
 */
final class KeyInstructorApplicationTest extends InstructorApplicationsTestCase
{
    use KeyActs;

    public function test_a_key_accepts_an_application_once_and_it_and_the_grant_name_the_key(): void
    {
        $this->freezeTime();
        [$id, $person, , $program] = $this->opened();
        $made = KeysAlone::make($this->app, $this->people, [...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $headers = KeysAlone::headers($made);

        $first = $this->accept($id, $headers, $headers['Idempotency-Key'])->assertStatus(200)->assertJsonPath('status', 'accepted');
        $second = $this->accept($id, $headers, $headers['Idempotency-Key'])->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->applicationRecord($id);
        $this->assertSame([null, $made->key->id], [$stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        $program->refresh();
        $holding = $this->stored(CertificationHolding::class)->where('certification_id', $program->instructor_certification_id)->where('person_id', $person->id)->sole();
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();
        $this->assertSame([null, $made->key->id], [$grant->granted_by_person_id, $grant->granted_by_integration_key_id], 'One grant, in the key\'s name.');
        $this->assertActorIsTheKey($grant->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_applications', $stored->id, 'ended', $person->id);
        KeyColumnChecks::assertHeld($this, $this->app, 'certification_grants', $grant->id, 'granted', $person->id);
    }

    public function test_a_key_declines_an_application_once_in_its_own_name(): void
    {
        $this->freezeTime();
        [$id, $person] = $this->opened();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsInstructorApplicationAccept, Permission::EventsInstructorApplicationDecline, Permission::MembersPersonView, Permission::MembersPersonPhotoView]);
        $headers = KeysAlone::headers($made);

        $first = $this->callOperationFromRead('POST', '/api/v1/instructorApplications/'.$id.'/decline', ['reason' => 'We need a year at the machine.'], $headers)->assertStatus(200)->assertJsonPath('status', 'declined');
        $second = $this->callOperationFromRead('POST', '/api/v1/instructorApplications/'.$id.'/decline', ['reason' => 'We need a year at the machine.'], $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->applicationRecord($id);
        $this->assertSame([null, $made->key->id], [$stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_applications', $stored->id, 'ended', $person->id);
    }
}

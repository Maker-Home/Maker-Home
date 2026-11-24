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
 * An integration key accepts and declines an instructor application (docs/design.md EVT-41, CERT-11,
 * API-22, AUD-1): a key given the permissions ends an application, and the application, and the grant of
 * the course's certification an acceptance makes, name the key and no person, with the key as the audit
 * entry's actor. A repeat of the same press ends it once and grants once. A key without the permission is
 * refused. A person's act names the person, and so does one by a personal token and one by the frontend's
 * key beside a person's token. Until the migration that keeps the key has run, a key is refused and a
 * person's act is taken. The answer shows nobody who ended it, so it gains no field.
 */
final class KeyInstructorApplicationTest extends InstructorApplicationsTestCase
{
    use KeyActs;

    public function test_a_key_accepts_an_application_once_and_it_and_the_grant_name_the_key(): void
    {
        $this->freezeTime();
        [$id, $person, , $course] = $this->opened();
        $made = KeysAlone::make($this->app, $this->people, [...self::DECIDING, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $headers = KeysAlone::headers($made);

        $first = $this->accept($id, $headers, $headers['Idempotency-Key'])->assertStatus(200)->assertJsonPath('status', 'accepted');
        $second = $this->accept($id, $headers, $headers['Idempotency-Key'])->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->applicationRecord($id);
        $this->assertSame([null, $made->key->id], [$stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        $course->refresh();
        $holding = $this->stored(CertificationHolding::class)->where('certification_id', $course->instructor_certification_id)->where('person_id', $person->id)->sole();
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
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsInstructorApplicationAccept, Permission::EventsInstructorApplicationDecline, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $headers = KeysAlone::headers($made);

        $first = $this->callOperationFromRead('POST', '/api/v1/instructorApplications/'.$id.'/decline', ['reason' => 'We need a year at the machine.'], $headers)->assertStatus(200)->assertJsonPath('status', 'declined');
        $second = $this->callOperationFromRead('POST', '/api/v1/instructorApplications/'.$id.'/decline', ['reason' => 'We need a year at the machine.'], $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $stored = $this->applicationRecord($id);
        $this->assertSame([null, $made->key->id], [$stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        $this->assertActorIsTheKey($id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'instructor_applications', $stored->id, 'ended', $person->id);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_decision_names_the_person(): void
    {
        $this->freezeTime();
        [$id] = $this->opened();
        [$other] = $this->opened();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->eventsAdmin();

        $this->accept($id, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->applicationRecord($id)->ended_at, 'Nothing is ended.');
        $this->accept($id, $as)->assertStatus(200);
        $this->decline($other, ['reason' => 'Not this year.'], $as)->assertStatus(200);

        foreach ([$id, $other] as $each) {
            $stored = $this->applicationRecord($each);
            $this->assertSame([$admin->id, null], [$stored->ended_by_person_id, $stored->ended_by_integration_key_id]);
        }
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$first] = $this->opened();
        [$second] = $this->opened();
        [$holder, $token] = $this->signedInWithPersonalToken([Permission::EventsInstructorApplicationAccept, Permission::EventsInstructorApplicationDecline, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView], $this->personWithFactor());
        [$beside, $as] = $this->signedIn([Permission::EventsInstructorApplicationAccept, Permission::EventsInstructorApplicationDecline, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->decline($first, ['reason' => 'Not this year.'], $token)->assertStatus(200);
        $this->decline($second, ['reason' => 'Not this year.'], $this->besideFrontendKey($as))->assertStatus(200);

        $this->assertSame([$holder->id, null], [$this->applicationRecord($first)->ended_by_person_id, $this->applicationRecord($first)->ended_by_integration_key_id]);
        $this->assertSame([$beside->id, null], [$this->applicationRecord($second)->ended_by_person_id, $this->applicationRecord($second)->ended_by_integration_key_id]);
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_decision_is_taken(): void
    {
        $this->freezeTime();
        [$first] = $this->opened();
        [$second] = $this->opened();
        $made = KeysAlone::make($this->app, $this->people, [Permission::EventsInstructorApplicationAccept, Permission::EventsInstructorApplicationDecline, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        [$admin, $as] = $this->eventsAdmin();

        $this->whileColumnPending('instructor_applications', 'ended_by_integration_key_id', function () use ($first, $second, $made, $as, $admin): void {
            $this->decline($first, ['reason' => 'Not this year.'], KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't decline instructor applications with an integration key until the update finishes.");
            $this->decline($second, ['reason' => 'Not this year.'], $as)->assertStatus(200);

            $this->assertNull($this->applicationRecord($first)->ended_at);
            $this->assertSame($admin->id, $this->applicationRecord($second)->ended_by_person_id);
        });
    }
}

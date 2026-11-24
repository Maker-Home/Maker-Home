<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key marks completions and submits a class's attendance (docs/design.md EVT-10, CERT-3,
 * API-22, AUD-1): a key given the permission to take attendance marks and clears a completion and submits
 * the class, and each certification the submission grants, or a mark set after it, names the key and no
 * person, with the key as its audit entry's actor. A repeat of the submission changes nothing. A key acts
 * within its maker's authority, so it is refused its maker's own registration unless it manages events. A
 * key without the permission is refused. A person's submission names the person, and so does one by a
 * personal token and one by the frontend's key beside a person's token. Until the migration that keeps the
 * key has run, a key's mark is refused and a person's is taken.
 */
final class KeyCompletionTest extends AttendanceTestCase
{
    use KeyActs;

    /** What taking a class's attendance asks. */
    private const array TAKING = [Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate];

    public function test_a_keys_submission_grants_each_certification_once_in_its_own_name(): void
    {
        $this->freezeTime();
        [$event, $certification, $registration, $person] = $this->checkedInClass();
        $made = KeysAlone::make($this->app, $this->people, self::TAKING);
        $this->mark($registration, KeysAlone::headers($made))->assertStatus(200);
        $headers = KeysAlone::headers($made);

        $first = $this->submit($event, $headers)->assertStatus(200);
        $second = $this->submit($event, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $grant = $this->grantOf($certification, $person);
        $this->assertSame([null, $made->key->id], [$grant->granted_by_person_id, $grant->granted_by_integration_key_id]);
        $this->assertActorIsTheKey($grant->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'certification_grants', $grant->id, 'granted', $person->id);
    }

    public function test_a_mark_a_key_that_manages_events_sets_after_submission_grants_in_its_name_and_a_key_clears_one(): void
    {
        $this->freezeTime();
        [$event, $certification, $registration, $person, $as, , $later] = $this->checkedInClass(withSecond: true);
        $this->submit($event, $as)->assertStatus(200);
        $made = KeysAlone::make($this->app, $this->people, [...self::TAKING, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);

        $this->mark($registration, KeysAlone::headers($made))->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/eventRegistrations/'.($later ?? throw new \LogicException('A second one is registered.'))->public_id.'/completion', headers: KeysAlone::headers($made))->assertStatus(200);

        $grant = $this->grantOf($certification, $person);
        $this->assertSame([null, $made->key->id], [$grant->granted_by_person_id, $grant->granted_by_integration_key_id]);
        $this->assertNull($this->stored(Registration::class)->whereKey($later->id)->sole()->completed_at, 'The key cleared it.');
    }

    public function test_a_key_is_refused_its_makers_own_registration_unless_it_manages_events(): void
    {
        $this->freezeTime();
        $made = KeysAlone::make($this->app, $this->people, self::TAKING);
        $maker = $this->stored(Person::class)->where('public_id', $made->key->made_by_person)->sole();
        $this->fixture->inGoodStanding(holder: $maker);
        $this->signAgreement($maker);
        [, , $registration] = $this->checkedInClass($maker);
        $managing = KeysAlone::make($this->app, $this->people, [...self::TAKING, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);

        $this->mark($registration, KeysAlone::headers($made))->assertJsonPath('error.code', 'ownRegistration');
        $this->callOperationFromRead('DELETE', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', headers: KeysAlone::headers($made))->assertJsonPath('error.code', 'ownRegistration');
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->completed_at, 'Nothing is marked.');
        $this->mark($registration, KeysAlone::headers($managing))->assertStatus(200);
    }

    public function test_a_key_without_the_permission_is_refused_and_a_persons_submission_names_the_person(): void
    {
        $this->freezeTime();
        [$event, $certification, $registration, $person, $as, $admin] = $this->checkedInClass();
        $unable = KeysAlone::make($this->app, $this->people, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);

        $this->mark($registration, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->submit($event, KeysAlone::headers($unable))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperationFromRead('DELETE', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', headers: KeysAlone::headers($unable))->assertStatus(403);
        $this->mark($registration, $as)->assertStatus(200);
        $this->submit($event, $as)->assertStatus(200);

        $grant = $this->grantOf($certification, $person);
        $this->assertSame([$admin->id, null], [$grant->granted_by_person_id, $grant->granted_by_integration_key_id]);
    }

    public function test_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_record_the_person(): void
    {
        $this->freezeTime();
        [$first, $firstCertification, $firstRegistration, $firstPerson] = $this->checkedInClass();
        [$holder, $token] = $this->signedInWithPersonalToken(self::TAKING, $this->personWithFactor());

        $this->mark($firstRegistration, $token)->assertStatus(200);
        $this->submit($first, $token)->assertStatus(200);
        [$second, $secondCertification, $secondRegistration, $secondPerson] = $this->checkedInClass();
        [$beside, $as] = $this->signedIn(self::TAKING);
        $this->mark($secondRegistration, $as)->assertStatus(200);
        $this->submit($second, $this->besideFrontendKey($as))->assertStatus(200);

        $this->assertSame([$holder->id, null], [$this->grantOf($firstCertification, $firstPerson)->granted_by_person_id, $this->grantOf($firstCertification, $firstPerson)->granted_by_integration_key_id]);
        $this->assertSame([$beside->id, null], [$this->grantOf($secondCertification, $secondPerson)->granted_by_person_id, $this->grantOf($secondCertification, $secondPerson)->granted_by_integration_key_id]);
    }

    public function test_while_the_column_is_pending_a_keys_mark_is_refused_and_a_persons_is_taken(): void
    {
        $this->freezeTime();
        [, , $registration, , $as] = $this->checkedInClass();
        $made = KeysAlone::make($this->app, $this->people, self::TAKING);

        $this->whileColumnPending('certification_grants', 'granted_by_integration_key_id', function () use ($registration, $made, $as): void {
            $this->mark($registration, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable')
                ->assertJsonPath('error.message', "You can't mark completions with an integration key until the update finishes.");
            $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->completed_at);
            $this->mark($registration, $as)->assertStatus(200);
        });
    }

    /**
     * A class whose course grants a certification, at the start of its one meeting, with a person
     * registered and checked in by an admin who takes attendance.
     *
     * @param  ?Person  $person  Who is registered; a new member when null.
     * @param  bool  $withSecond  Whether a second member is registered and checked in too.
     * @return array{0: Event, 1: Certification, 2: Registration, 3: Person, 4: array<string, string>, 5: Person, 6: ?Registration} The class, the certification, the registration, its person, the admin's headers, the admin, and the second registration where one was asked for.
     */
    private function checkedInClass(?Person $person = null, bool $withSecond = false): array
    {
        $event = $this->aClass();
        $certification = $this->certificationOf($this->courseOf($event));
        $person ??= $this->member(null);
        $registration = $this->registered($event, $person);
        $second = $withSecond ? $this->registered($event) : null;
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        [$admin, $as] = $this->signedIn(self::TAKING);
        foreach (array_filter([$registration, $second]) as $each) {
            $this->checkIn($event, $each, $meeting, $as)->assertStatus(201);
        }

        return [$event, $certification, $registration, $person, $as, $admin, $second];
    }

    /**
     * Mark a registration completed, with every certification its course grants.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function mark(Registration $registration, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/eventRegistrations/'.$registration->public_id.'/completion', [], $as);
    }

    /**
     * Submit a class's attendance.
     *
     * @param  Event  $event  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function submit(Event $event, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as);
    }

    /**
     * The one grant a person holds of a certification.
     *
     * @param  Certification  $certification  The certification.
     * @param  Person  $person  The person.
     */
    private function grantOf(Certification $certification, Person $person): CertificationGrant
    {
        $holding = $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $person->id)->sole();

        return $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();
    }
}

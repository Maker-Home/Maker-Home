<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyActs;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * An integration key marks completions and submits a session's attendance (docs/design.md EVT-10, CERT-3,
 * API-22, AUD-1): a key given the permission to take attendance marks and clears a completion and submits
 * the class, and each certification the submission grants, or a mark set after it, names the key and no
 * person, with the key as its audit entry's actor. A repeat of the submission changes nothing. A key acts
 * within its maker's authority, so it is refused its maker's own registration unless it manages sessions.
 */
final class KeyCompletionTest extends AttendanceTestCase
{
    use KeyActs;

    /** What taking a session's attendance asks. */
    private const array TAKING = [Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate];

    public function test_a_keys_submission_grants_each_certification_once_in_its_own_name(): void
    {
        $this->freezeTime();
        [$session, $certification, $registration, $person] = $this->checkedInClass();
        $made = KeysAlone::make($this->app, $this->people, self::TAKING);
        $this->mark($registration, KeysAlone::headers($made))->assertStatus(200);
        $headers = KeysAlone::headers($made);

        $first = $this->submit($session, $headers)->assertStatus(200);
        $second = $this->submit($session, $headers)->assertStatus(200);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $grant = $this->grantOf($certification, $person);
        $this->assertSame([null, $made->key->id], [$grant->granted_by_person_id, $grant->granted_by_integration_key_id]);
        $this->assertActorIsTheKey($grant->public_id, $made);
        KeyColumnChecks::assertHeld($this, $this->app, 'certification_grants', $grant->id, 'granted', $person->id);
    }

    public function test_a_mark_a_key_that_manages_events_sets_after_submission_grants_in_its_name_and_a_key_clears_one(): void
    {
        $this->freezeTime();
        [$session, $certification, $registration, $person, $as, , $later] = $this->checkedInClass(withSecond: true);
        $this->submit($session, $as)->assertStatus(200);
        $made = KeysAlone::make($this->app, $this->people, [...self::TAKING, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit]);

        $this->mark($registration, KeysAlone::headers($made))->assertStatus(200);
        $this->callOperationFromRead('DELETE', '/api/v1/registrations/'.($later ?? throw new \LogicException('A second one is registered.'))->public_id.'/completion', headers: KeysAlone::headers($made))->assertStatus(200);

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
        $managing = KeysAlone::make($this->app, $this->people, [...self::TAKING, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit]);

        $this->mark($registration, KeysAlone::headers($made))->assertJsonPath('error.code', 'ownRegistration');
        $this->callOperationFromRead('DELETE', '/api/v1/registrations/'.$registration->public_id.'/completion', headers: KeysAlone::headers($made))->assertJsonPath('error.code', 'ownRegistration');
        $this->assertNull($this->stored(Registration::class)->whereKey($registration->id)->sole()->completed_at, 'Nothing is marked.');
        $this->mark($registration, KeysAlone::headers($managing))->assertStatus(200);
    }

    /**
     * A class whose program grants a certification, at its start, with a person
     * registered and checked in by an admin who takes attendance.
     *
     * @param  ?Person  $person  Who is registered; a new member when null.
     * @param  bool  $withSecond  Whether a second member is registered and checked in too.
     * @return array{0: Session, 1: Certification, 2: Registration, 3: Person, 4: array<string, string>, 5: Person, 6: ?Registration} The class, the certification, the registration, its person, the admin's headers, the admin, and the second registration where one was asked for.
     */
    private function checkedInClass(?Person $person = null, bool $withSecond = false): array
    {
        $session = $this->aClass();
        $certification = $this->certificationOf($this->programOf($session));
        $person ??= $this->member(null);
        $registration = $this->registered($session, $person);
        $second = $withSecond ? $this->registered($session) : null;
        $this->travelTo($session->starts_at);
        [$admin, $as] = $this->signedIn(self::TAKING);
        foreach (array_filter([$registration, $second]) as $each) {
            $this->checkIn($session, $each, $as)->assertStatus(201);
        }

        return [$session, $certification, $registration, $person, $as, $admin, $second];
    }

    /**
     * Mark a registration completed, with every certification its program grants.
     *
     * @param  Registration  $registration  The registration.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function mark(Registration $registration, array $as): TestResponse
    {
        return $this->callOperationFromRead('PUT', '/api/v1/registrations/'.$registration->public_id.'/completion', ['status' => 'completed'], $as);
    }

    /**
     * Submit a session's attendance.
     *
     * @param  Session  $session  The class.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function submit(Session $session, array $as): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/sessions/'.$session->public_id.'/submitAttendance', headers: $as);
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

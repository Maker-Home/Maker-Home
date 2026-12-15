<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Certifications\CertificationHoldings;
use App\Support\ActedBy;
use App\Support\Permissions\GrantLimit;
use App\Support\Refusal;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Certifications\CarriedPermissions;

/**
 * A completion that takes effect grants a certification that carries permissions only where the one who
 * submits the attendance, or marks the completion after, holds them by a role (docs/design.md PRM-7,
 * CERT-3, EVT-10): one who holds them through the certification itself, or by a role within an area, makes
 * no grant, and their call is not refused, so a person who holds them by a role grants it by hand
 * afterwards, or marks it again. One who holds them by a role grants it at submission or at a later mark.
 */
final class CarriedPermissionCompletionTest extends AttendanceTestCase
{
    use CarriedPermissions;

    /** What taking a session's attendance asks. */
    private const array TAKING = [Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::EventsSessionPurchaseView, Permission::EventsRegistrationView, Permission::EventsSessionWaitlistEntryView, Permission::EventsRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate];

    public function test_a_submission_or_a_later_mark_grants_it_only_for_one_who_holds_its_permissions_by_a_role(): void
    {
        $this->freezeTime();
        [$session, $certification, $registration, $person] = $this->checkedInClass();
        [$holder, $asHolder] = $this->signedIn(self::TAKING);
        $this->assertInstanceOf(CertificationHolding::class, DB::transaction(fn (): CertificationHolding|Refusal => $this->app->make(CertificationHoldings::class)->grant($holder, $this->locked($certification), GrantMethod::Hand, ActedBy::system(), null)));
        [$limited, $asLimited] = $this->signedIn([...self::TAKING, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit]);
        $this->grantWithin($limited, [Permission::AccessAreaView], new GrantLimit(HoldingLimitType::Area, $this->app->make(AreaFixture::class)->area()->id));
        [$byRole, $asByRole] = $this->signedIn([...self::TAKING, Permission::EventsSessionCancel, Permission::EventsSessionCreate, Permission::EventsSessionEdit, Permission::EventsSessionPublish, Permission::EventsSessionRepeat, Permission::EventsSessionAreaView, Permission::EventsSessionChangeRequestListView, Permission::EventsSessionPublisherEdit, Permission::AccessAreaView]);

        $this->mark($registration, $asHolder)->assertStatus(200);
        $this->submit($session, $asHolder)->assertStatus(200);
        $this->assertSame(0, $this->holdingsOf($certification, $person), 'A holder through the certification grants nothing by submitting.');
        $this->mark($registration, $asLimited)->assertStatus(200);
        $this->assertSame(0, $this->holdingsOf($certification, $person), 'A role within an area grants nothing by a later mark.');

        $this->mark($registration, $asByRole)->assertStatus(200);
        $this->assertSame($byRole->id, $this->grantOf($certification, $person)->granted_by_person_id, 'A role held everywhere grants it at a later mark.');
    }

    public function test_a_submission_by_one_who_holds_its_permissions_by_a_role_grants_it(): void
    {
        $this->freezeTime();
        [$session, $certification, $registration, $person] = $this->checkedInClass();
        [$byRole, $as] = $this->signedIn([...self::TAKING, Permission::AccessAreaView]);

        $this->mark($registration, $as)->assertStatus(200);
        $this->submit($session, $as)->assertStatus(200);

        $this->assertSame($byRole->id, $this->grantOf($certification, $person)->granted_by_person_id);
    }

    /**
     * A class whose program grants a certification that carries a permission everywhere, at the start of its
     * a member registered and checked in by an admin who takes attendance.
     *
     * @return array{0: Session, 1: Certification, 2: Registration, 3: Person}
     */
    private function checkedInClass(): array
    {
        $session = $this->aClass();
        $certification = $this->carry($this->certificationOf($this->programOf($session)), [Permission::AccessAreaView]);
        $person = $this->member(null);
        $registration = $this->registered($session, $person);
        $this->travelTo($session->starts_at);
        [, $as] = $this->signedIn(self::TAKING);
        $this->checkIn($session, $registration, $as)->assertStatus(201);

        return [$session, $certification, $registration, $person];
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
     * How many holdings a person has of a certification.
     *
     * @param  Certification  $certification  The certification.
     * @param  Person  $person  The person.
     */
    private function holdingsOf(Certification $certification, Person $person): int
    {
        return $this->stored(CertificationHolding::class)->where('certification_id', $certification->id)->where('person_id', $person->id)->count();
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

    /**
     * A certification, taken for update in the transaction around the call.
     *
     * @param  Certification  $certification  The certification.
     */
    private function locked(Certification $certification): Certification
    {
        return (new Certification)->newQuery()->whereKey($certification->id)->lockForUpdate()->firstOrFail();
    }
}

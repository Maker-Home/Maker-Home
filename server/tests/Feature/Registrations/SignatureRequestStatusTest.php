<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Models\Permissions\RoleGrant;
use App\Models\Registrations\Registration;
use App\Models\Registrations\SignatureRequest;
use App\Services\Events\EventBook;
use App\Services\Events\EventDays;
use App\Services\Events\EventInstructors;
use App\Services\Permissions\RoleGrantService;
use App\Services\Registrations\Registrations;
use App\Support\ActedBy;
use App\Support\Registrations\RegistrationCanceled;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;

/**
 * Where a signature request stands (docs/design.md AGR-6), worked out each time and never stored: each
 * cause of `ended` ends it, so nobody signs through it. Its maker taken off the class or suspended, or an
 * admin's role ended; a signature given another way; the class's attendance submitted, or the class
 * canceled; the registration canceled; the end of the meeting's day; and the clock. A registration not
 * confirmed, or a meeting on another day, gets no request, and a canceled registration is checked in by
 * no signature.
 */
final class SignatureRequestStatusTest extends SignatureRequestsTestCase
{
    public function test_its_maker_taken_off_the_class_or_suspended_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->assertTrue($this->app->make(EventInstructors::class)->set($at['event'], [$this->people->withSignIn()]));
        $this->assertSame('ended', $this->statusOf($made), 'Taken off the class.');

        $suspended = $this->arrivedWaiting();
        $code = $this->press($suspended['checkInId'], $suspended['as'])->assertStatus(201);
        $this->app->make(Suspensions::class)->suspend($suspended['teacher'], 'For the test.', ActedBy::person($this->people->withSignIn()));
        $this->assertSame('ended', $this->statusOf($code), 'Suspended.');
        $this->assertSame('signatureRequestRefused', $this->sign($code)->json('error.code'));
    }

    public function test_an_admins_role_ended_ends_theirs(): void
    {
        $at = $this->arrivedWaiting();
        [$admin, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $made = $this->press($at['checkInId'], $as)->assertStatus(201);
        $this->assertSame('open', $this->statusOf($made));

        foreach ($this->stored(RoleGrant::class)->where('person_id', $admin->id)->get() as $grant) {
            $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->changeEnd($grant, CarbonImmutable::now()->subSecond(), ActedBy::system()));
        }
        $this->assertSame('ended', $this->statusOf($made));
    }

    public function test_a_signature_given_another_way_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);

        $this->signAgreement($at['person']);

        $this->assertSame('ended', $this->statusOf($made), 'Current in the agreement, before the check-in follows.');
        $this->deliverSignatureHooks($at['person']);
        $this->assertSame('ended', $this->statusOf($made), 'Checked in.');
    }

    public function test_attendance_submitted_or_the_class_canceled_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$at['event']->public_id.'/submitAttendance', headers: $at['as'])->assertStatus(200);
        $this->assertSame('ended', $this->statusOf($made), 'Submitted.');

        $canceled = $this->arrivedWaiting();
        [, $admin] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventRosterView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $code = $this->press($canceled['checkInId'], $admin)->assertStatus(201);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($this->stored(Event::class)->whereKey($canceled['event']->id)->sole(), 'The room flooded.'));
        $this->assertSame('ended', $this->statusOf($code), 'Canceled.');
    }

    public function test_the_clock_ends_it(): void
    {
        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->travelTo(CarbonImmutable::now()->addSeconds(599));
        $this->assertSame('open', $this->statusOf($made));
        $this->travelTo(CarbonImmutable::now()->addSeconds(2));
        $this->assertSame('ended', $this->statusOf($made));
        $this->assertSame('This no longer works. Ask your instructor for a new code.', $this->sign($made)->assertStatus(422)->assertJsonPath('error.code', 'signatureRequestRefused')->json('error.message'));
    }

    public function test_a_canceled_registration_gets_no_request_its_open_one_ends_and_no_signature_checks_it_in(): void
    {
        $waiting = $this->arrivedWaiting();
        $this->cancel($waiting['registration']);
        $before = $this->stored(SignatureRequest::class)->count();
        $this->answered($this->press($waiting['checkInId'], $waiting['as']), 422, 'a code for a canceled registration')->assertJsonPath('error.code', 'registrationNotValid');
        $this->answered($this->email($waiting['checkInId'], $waiting['as']), 422, 'a link for a canceled registration')->assertJsonPath('error.code', 'registrationNotValid');
        $this->assertSame($before, $this->stored(SignatureRequest::class)->count());

        $at = $this->arrivedWaiting();
        $made = $this->press($at['checkInId'], $at['as'])->assertStatus(201);
        $this->assertSame('open', $this->statusOf($made));
        $this->cancel($at['registration']);
        $this->assertSame('ended', $this->statusOf($made));
        $this->assertSame('signatureRequestRefused', $this->sign($made)->json('error.code'));

        $this->signAgreement($at['person']);
        $this->deliverSignatureHooks($at['person']);
        $this->assertNull($this->checkInNow($at['checkInId'])->checked_in_at, 'A signature given another way checks in no canceled registration.');
    }

    public function test_a_request_is_made_only_on_its_meetings_day_and_ends_with_it(): void
    {
        $event = $this->events->withoutInstructors($this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $this->at(3), ['courseId' => $this->ground->membersCourse($this->money(0), 10)->id, 'audience' => EventAudience::Members, 'agreementsAsked' => true], meetings: 2));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $person = $this->member(null);
        $registration = $this->registered($event, $person);
        $this->newAgreement();
        [$first, $second] = $this->meetings($event);
        $this->travelTo($first->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $leftWaiting = (string) $this->checkIn($event, $registration, $first, $as)->assertStatus(201)->assertJsonPath('checkedInAt', null)->json('id');
        $this->travelTo($second->starts_at);
        [, $as] = $this->signedIn(person: $teacher);
        $this->answered($this->press($leftWaiting, $as), 409, 'a code on a later meeting\'s day')->assertJsonPath('error.code', 'notWaiting');
        $this->answered($this->email($leftWaiting, $as), 409, 'a link on a later meeting\'s day')->assertJsonPath('error.code', 'notWaiting');

        $at = $this->arrivedWaiting();
        $days = $this->app->make(EventDays::class);
        $this->travelTo($days->local($at['meeting']->starts_at)->setTime(23, 57));
        [, $evening] = $this->signedIn(person: $at['teacher']);
        $code = $this->press($at['checkInId'], $evening)->assertStatus(201);
        $link = $this->email($at['checkInId'], $evening)->assertStatus(201);
        $this->assertSame('open', $this->statusOf($code));
        $this->travelTo(CarbonImmutable::now()->addMinutes(4));
        $this->assertNotSame($days->dayOf($at['meeting']->starts_at), $days->dayOf(CarbonImmutable::now()), 'Past midnight where the organization is.');
        $this->assertSame('ended', $this->statusOf($code), 'The code had minutes left.');
        $this->assertSame('ended', $this->read((string) $link->json('id'), null, $evening)->assertStatus(200)->json('status'), 'The link had most of a day left.');
        $this->assertSame('signatureRequestRefused', $this->sign($code)->json('error.code'));
    }

    /**
     * Cancel a registration as an admin does.
     *
     * @param  Registration  $registration  The registration.
     */
    private function cancel(Registration $registration): void
    {
        $canceled = $this->app->make(Registrations::class)->cancel($this->stored(Registration::class)->whereKey($registration->id)->sole(), ActedBy::person($this->people->person()), true, 'For the test.');
        $this->assertInstanceOf(RegistrationCanceled::class, $canceled);
    }
}

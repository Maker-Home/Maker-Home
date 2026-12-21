<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Registrations\CheckIn;
use App\Services\Sessions\SessionDays;
use App\Support\Sessions\SessionSettings;

/**
 * How early a person is checked in at a class (docs/design.md EVT-9): without a word from the
 * organization's minutes before it starts, an hour to begin with; earlier, refused `tooEarly` with the
 * class's start and `opensAt`, the moment from which it is taken, and taken once sent with `allowEarly`;
 * and, where the organization refuses an early one outright, refused whatever the call carries, with the moment from which it is taken. The minutes are the
 * setting's. A no-show mark keeps its own rule: from the start of the session's day.
 */
final class CheckInEarlyTest extends AttendanceTestCase
{
    public function test_a_check_in_is_taken_without_a_word_within_the_minutes_and_warned_of_before_them_until_confirmed(): void
    {
        $session = $this->aClass();
        $within = $this->registered($session);
        $early = $this->registered($session);
        $from = $session->starts_at->subMinutes(SessionSettings::DEFAULT_EARLY_CHECK_IN_MINUTES);
        $starts = $this->app->make(SessionDays::class)->local($session->starts_at);

        $this->travelTo($from->subSecond());
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($session, $early, $as)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly')
            ->assertJsonPath('error.message', 'This class starts '.$starts->format('l, F j').' at '.$starts->format('g:i a').'. Check in anyway?')
            ->assertJsonPath('error.opensAt', $from->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->checkIn($session, $early, $as, ['allowEarly' => false])->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->assertSame(0, $this->stored(CheckIn::class)->where('registration_id', $early->id)->count(), 'Nothing is written until it is confirmed.');
        $this->checkIn($session, $early, $as, ['allowEarly' => true])->assertStatus(201)->assertJsonPath('registrationId', $early->public_id);
        $this->checkIn($session, $early, $as, ['allowEarly' => 'yes'])->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');

        $this->travelTo($from);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($session, $within, $as)->assertStatus(201);
    }

    public function test_where_an_early_one_is_refused_outright_allow_early_takes_nothing_and_the_minutes_are_the_settings(): void
    {
        $this->settings->set(SessionSettings::EARLY_CHECK_IN_REFUSED, true);
        $this->settings->set(SessionSettings::EARLY_CHECK_IN_MINUTES, 20);
        $session = $this->aClass();
        $registration = $this->registered($session);
        $from = $session->starts_at->subMinutes(20);
        $shown = $this->app->make(SessionDays::class)->local($from);

        $this->travelTo($from->subSecond());
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($session, $registration, $as, ['allowEarly' => true])->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'You can\'t check people in until '.$shown->format('g:i a').' on '.$shown->format('l, F j').'.');
        $this->checkIn($session, $registration, $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid');
        $this->assertSame(0, $this->stored(CheckIn::class)->where('registration_id', $registration->id)->count());

        $this->travelTo($from);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($session, $registration, $as)->assertStatus(201);
    }

    public function test_a_no_show_is_marked_from_the_start_of_the_classes_day(): void
    {
        $session = $this->aClass();
        $registration = $this->registered($session);
        $days = $this->app->make(SessionDays::class);
        $dayStarts = $days->startOf($days->dayOf($session->starts_at));
        $path = '/api/v1/registrations/'.$registration->public_id.'/noShow';

        $this->travelTo((new \DateTimeImmutable('@'.$dayStarts->getTimestamp()))->modify('-1 second'));
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->callOperation('PUT', $path, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'A no-show is recorded on the day of the class. This class is on '.$days->local($session->starts_at)->format('l, F j').'.');
        $this->travelTo($dayStarts);
        [, $as] = $this->signedIn([Permission::EventsSessionSubmitAttendance, Permission::EventsAttendanceEdit, Permission::EventsCheckInDelete, Permission::EventsCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView, Permission::EventsRosterView, Permission::EventsSessionView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->callOperation('PUT', $path, headers: $as)->assertStatus(200);
    }
}

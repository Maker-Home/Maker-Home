<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Registrations\EventCheckIn;
use App\Services\Events\EventDays;
use App\Support\Events\EventsSettings;

/**
 * How early a person is checked in at a meeting (docs/design.md EVT-9): without a word from the
 * organization's minutes before it starts, an hour to begin with; earlier, refused `tooEarly` with the
 * meeting's time and `opensAt`, the moment from which it is taken, and taken once sent with `allowEarly`;
 * and, where the organization refuses an early one outright, refused whatever the call carries, with the moment from which it is taken. The minutes are the
 * setting's. A no-show mark keeps its own rule: from the start of the meeting's day.
 */
final class CheckInEarlyTest extends AttendanceTestCase
{
    public function test_a_check_in_is_taken_without_a_word_within_the_minutes_and_warned_of_before_them_until_confirmed(): void
    {
        $event = $this->aClass();
        $within = $this->registered($event);
        $early = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $from = $meeting->starts_at->subMinutes(EventsSettings::DEFAULT_EARLY_CHECK_IN_MINUTES);
        $starts = $this->app->make(EventDays::class)->local($meeting->starts_at);

        $this->travelTo($from->subSecond());
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $early, $meeting, $as)->assertStatus(409)->assertJsonPath('error.code', 'tooEarly')
            ->assertJsonPath('error.message', 'This class starts '.$starts->format('l, F j').' at '.$starts->format('g:i a').'. Check in anyway?')
            ->assertJsonPath('error.opensAt', $from->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->checkIn($event, $early, $meeting, $as, ['allowEarly' => false])->assertStatus(409)->assertJsonPath('error.code', 'tooEarly');
        $this->assertSame(0, $this->stored(EventCheckIn::class)->where('event_registration_id', $early->id)->count(), 'Nothing is written until it is confirmed.');
        $this->checkIn($event, $early, $meeting, $as, ['allowEarly' => true])->assertStatus(201)->assertJsonPath('eventRegistrationId', $early->public_id);
        $this->checkIn($event, $early, $meeting, $as, ['allowEarly' => 'yes'])->assertStatus(400)->assertJsonPath('error.code', 'malformed');

        $this->travelTo($from);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $within, $meeting, $as)->assertStatus(201);
    }

    public function test_where_an_early_one_is_refused_outright_allow_early_takes_nothing_and_the_minutes_are_the_settings(): void
    {
        $this->settings->set(EventsSettings::EARLY_CHECK_IN_REFUSED, true);
        $this->settings->set(EventsSettings::EARLY_CHECK_IN_MINUTES, 20);
        $event = $this->aClass();
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $from = $meeting->starts_at->subMinutes(20);
        $shown = $this->app->make(EventDays::class)->local($from);

        $this->travelTo($from->subSecond());
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $registration, $meeting, $as, ['allowEarly' => true])->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid')
            ->assertJsonPath('error.message', 'You can\'t check people in until '.$shown->format('g:i a').' on '.$shown->format('l, F j').'.');
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid');
        $this->assertSame(0, $this->stored(EventCheckIn::class)->where('event_registration_id', $registration->id)->count());

        $this->travelTo($from);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201);
    }

    public function test_a_no_show_is_marked_from_the_start_of_the_meetings_day_as_before(): void
    {
        $event = $this->aClass();
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $days = $this->app->make(EventDays::class);
        $dayStarts = $days->startOf($days->dayOf($meeting->starts_at));
        $path = '/api/v1/eventRegistrations/'.$registration->public_id.'/noShows/'.$meeting->public_id;

        $this->travelTo((new \DateTimeImmutable('@'.$dayStarts->getTimestamp()))->modify('-1 second'));
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->callOperation('PUT', $path, headers: $as)->assertStatus(422)->assertJsonPath('error.code', 'registrationNotValid');
        $this->travelTo($dayStarts);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate]);
        $this->callOperation('PUT', $path, headers: $as)->assertStatus(200);
    }
}

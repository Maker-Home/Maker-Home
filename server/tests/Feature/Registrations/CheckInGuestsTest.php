<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Contracts\Events\RosterCounts;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Audit\MigrationWindow;
use App\Services\Courses\Courses;
use App\Services\Events\EventRepository;
use App\Services\Events\EventResources;
use App\Services\Registrations\CheckInGuestsPresentColumn;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\Registrations;
use App\Support\Courses\NewCourse;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelInput;
use App\Support\Registrations\RegistrationAsk;
use App\Support\Registrations\RegistrationsMade;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

/**
 * How many of a person's guests came (docs/design.md EVT-9, EVT-4, POR-12), one test for each behavior: a
 * check-in by a tap and one by a scan start with every guest; the one taking attendance lowers it to each
 * bound, past it, and raises it again, a value that is not a whole number is refused, and a field left out
 * leaves it; attendance submitted shuts it; a
 * registration's number lowered after the check-in is answered as the lower; and the event's counts say
 * the guests apart, for a class with guests, one without, and a meeting where some guests did not come.
 * While the column's migration is pending, a check-in is written and answered with every guest present
 * (docs/codingStandards.md, Database changes).
 */
final class CheckInGuestsTest extends AttendanceTestCase
{
    public function test_a_check_in_by_a_tap_and_one_by_a_scan_start_with_every_guest(): void
    {
        $event = $this->guestClass(3);
        $tapped = $this->withGuests($event, 2);
        $scanned = $this->withGuests($event, 3, $this->people->person(name: 'Sample Guest Bringer'));
        $pass = $this->app->make(ClassPasses::class)->issue($scanned)->text();
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->taker();

        $this->checkIn($event, $tapped, $meeting, $as)->assertStatus(201)->assertJsonPath('guestCount', 2)->assertJsonPath('guestsPresent', 2);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/checkIns', ['credential' => $pass, 'meetingId' => $meeting->public_id], [...$as, 'Idempotency-Key' => 'scan-'.$this->unknownId()->value])
            ->assertStatus(201)->assertJsonPath('credentialType', 'classPass')->assertJsonPath('guestCount', 3)->assertJsonPath('guestsPresent', 3);
    }

    public function test_guests_present_are_lowered_to_each_bound_and_raised_again_and_a_field_left_out_leaves_them(): void
    {
        $event = $this->guestClass(3);
        $registration = $this->withGuests($event, 3);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->taker();
        $path = '/api/v1/eventCheckIns/'.$this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->json('id');

        $this->callOperationFromRead('PATCH', $path, ['guestsPresent' => 0], $as)->assertStatus(200)->assertJsonPath('guestsPresent', 0);
        $this->callOperationFromRead('PATCH', $path, ['guestsPresent' => -1], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['guestsPresent']]]);
        $this->callOperationFromRead('PATCH', $path, ['guestsPresent' => 4], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['guestsPresent']]]);
        foreach (['true', '"2"', '1.0'] as $wrong) {
            $this->callOperationWithBody('PATCH', $path, '{"guestsPresent": '.$wrong.'}', 'application/json', $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['guestsPresent']]]);
        }
        $this->callOperationFromRead('PATCH', $path, ['guestsPresent' => 3], $as)->assertStatus(200)->assertJsonPath('guestsPresent', 3);
        $this->callOperationFromRead('PATCH', $path, ['guestsPresent' => 1], $as)->assertStatus(200)->assertJsonPath('guestsPresent', 1);
        $this->callOperationFromRead('PATCH', $path, ['late' => true], $as)->assertStatus(200)->assertJsonPath('guestsPresent', 1)->assertJsonPath('late', true);
    }

    public function test_after_attendance_is_submitted_the_guests_present_are_changed_no_more(): void
    {
        $event = $this->guestClass(2);
        $registration = $this->withGuests($event, 2);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->taker();
        $path = '/api/v1/eventCheckIns/'.$this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->json('id');
        $this->travelTo($meeting->ends_at->modify('+1 minute'));
        $as = $this->taker();
        $this->callOperationFromRead('POST', '/api/v1/events/'.$event->public_id.'/submitAttendance', headers: $as)->assertStatus(200);

        $this->callOperationFromRead('PATCH', $path, ['guestsPresent' => 1], $as)->assertStatus(409)->assertJsonPath('error.code', 'attendanceSubmitted');
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $as)->assertStatus(200)->assertJsonPath('items.0.guestsPresent', 2);
    }

    public function test_a_registration_whose_guests_are_lowered_after_its_check_in_answers_the_lower(): void
    {
        $event = $this->guestClass(3);
        $registration = $this->withGuests($event, 3);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->taker();
        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('guestsPresent', 3);

        DB::transaction(function () use ($registration): void {
            $stored = $this->stored(Registration::class)->whereKey($registration->id)->sole();
            $stored->guest_count = 1;
            $stored->save();
        });

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/checkIns', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.guestCount', 1)->assertJsonPath('items.0.guestsPresent', 1);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertJsonPath('meetings.0.guestsCheckedInCount', 1);
    }

    public function test_the_counts_say_the_guests_apart_at_a_meeting_where_some_did_not_come(): void
    {
        $event = $this->guestClass(3, meetings: 2);
        $first = $this->withGuests($event, 3);
        $second = $this->withGuests($event, 2);
        $this->withGuests($event, 1);
        [$one, $two] = $this->meetings($event);
        $this->travelTo($one->starts_at);
        $as = $this->taker();
        $this->checkIn($event, $first, $one, $as)->assertStatus(201);
        $this->callOperationFromRead('PATCH', '/api/v1/eventCheckIns/'.$this->checkIn($event, $second, $one, $as)->assertStatus(201)->json('id'), ['guestsPresent' => 1], $as)->assertStatus(200);
        $this->travelTo($two->starts_at);
        $as = $this->taker();
        $this->checkIn($event, $second, $two, $as)->assertStatus(201);

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('registeredCount', 3)->assertJsonPath('registeredGuestCount', 6)
            ->assertJsonPath('meetings.0.checkedInCount', 2)->assertJsonPath('meetings.0.guestsCheckedInCount', 4)
            ->assertJsonPath('meetings.1.checkedInCount', 1)->assertJsonPath('meetings.1.guestsCheckedInCount', 2);
    }

    public function test_a_class_that_takes_no_guests_answers_zero_everywhere(): void
    {
        $event = $this->aClass();
        $registration = $this->registered($event);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->taker();

        $this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('guestCount', 0)->assertJsonPath('guestsPresent', 0);
        $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('registeredCount', 1)->assertJsonPath('registeredGuestCount', 0)
            ->assertJsonPath('meetings.0.checkedInCount', 1)->assertJsonPath('meetings.0.guestsCheckedInCount', 0);
    }

    public function test_while_the_column_is_pending_a_check_in_is_written_and_answered_with_every_guest_present(): void
    {
        $event = $this->guestClass(2);
        $registration = $this->withGuests($event, 2);
        [$meeting] = $this->meetings($event);
        $this->travelTo($meeting->starts_at);
        $as = $this->taker();

        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE event_check_ins DROP COLUMN guests_present');
            });
            $this->swap(CheckInGuestsPresentColumn::class, new CheckInGuestsPresentColumn($this->app->make(ConnectionResolverInterface::class)));
            $this->app->forgetInstance(RosterCounts::class);
            $this->app->forgetInstance(EventResources::class);

            $path = '/api/v1/eventCheckIns/'.$this->checkIn($event, $registration, $meeting, $as)->assertStatus(201)->assertJsonPath('guestsPresent', 2)->json('id');
            $this->callOperationFromRead('PATCH', $path, ['guestsPresent' => 1, 'late' => true], $as)->assertStatus(200)->assertJsonPath('late', true)->assertJsonPath('guestsPresent', 2);
            $this->callOperation('GET', '/api/v1/events/'.$event->public_id, headers: $as)->assertStatus(200)
                ->assertJsonPath('registeredGuestCount', 2)->assertJsonPath('meetings.0.guestsCheckedInCount', 2);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * A free class for everyone that asks no agreement and takes guests, published, three days from now, its
     * meetings a week apart.
     *
     * @param  int  $guestLimit  How many guests one registration may bring.
     * @param  int  $meetings  How many meetings it has.
     */
    private function guestClass(int $guestLimit, int $meetings = 1): Event
    {
        $course = $this->app->make(Courses::class)->create(new NewCourse('Sample open course '.bin2hex(random_bytes(3)), 'Text.', [new PricingLevelInput(null, null, null, $this->money(0), $this->money(0), null, null)], 7200, 20, [], EventAudience::Everyone, false, [$this->category->id]));
        $this->assertInstanceOf(Course::class, $course);
        $start = CarbonImmutable::instance($this->at(3));
        $book = $this->app->make(EventRepository::class);
        $made = $book->create(
            new EventInput(['courseId', 'guestLimit'], courseId: $course->public_id, guestLimit: $guestLimit),
            null,
            EventFixture::inAreas(),
            EventFixture::area($this->ground->area())->meetings(array_map(static fn (int $week): MeetingInput => new MeetingInput(null, $start->modify('+'.$week.' weeks'), $start->modify('+'.$week.' weeks +2 hours')), range(0, $meetings - 1))),
        );
        $this->assertInstanceOf(Event::class, $made);
        $published = $this->app->make(EventFixture::class)->publish($made);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * Someone who takes attendance and reads the roster, signed in now.
     *
     * @return array<string, string> The caller's headers.
     */
    private function taker(): array
    {
        return $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null))[1];
    }

    /**
     * A person registered for a class with some guests, and confirmed.
     *
     * @param  Event  $event  The class.
     * @param  int  $guests  How many guests they bring.
     * @param  ?Person  $person  Who; a new member when null.
     */
    private function withGuests(Event $event, int $guests, ?Person $person = null): Registration
    {
        $person ??= $this->member(null);
        $made = $this->app->make(Registrations::class)->register(new RegistrationAsk($event, $person, [], $person, guestCount: $guests));
        $this->assertInstanceOf(RegistrationsMade::class, $made);
        $this->assertNotNull($made->registrations[0]->confirmed_at);

        return $made->registrations[0];
    }
}

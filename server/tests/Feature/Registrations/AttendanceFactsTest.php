<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Services\Certifications\Certifications;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Certifications\CertificationFacts;
use App\Support\IntegrationKeys\MadeKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The facts the attendance pages read from the events' answers and the roster (docs/design.md EVT-9,
 * EVT-10, CERT-3, POR-12): what completing a class grants, on the calendar and the admins' read; the
 * attendance facts on the admins' read of an event, a draft's as a published one's, and none of them to
 * a caller who may not read the roster; when each person on the roster was last checked in; and a page of
 * events that costs as many statements however many events it lists.
 */
final class AttendanceFactsTest extends AttendanceTestCase
{
    public function test_an_event_says_what_completing_it_grants_by_name_and_a_general_event_grants_nothing(): void
    {
        $class = $this->aClass();
        $course = $this->courseOf($class);
        $second = $this->granted($course, 'Welding');
        $first = $this->granted($course, 'Lathe');
        $general = $this->events->publicMeetups($this->ground->area(), $this->category, $this->at(4), 1)[0];
        [, $admin] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView], person: $this->member(null));
        $expected = [['id' => $first->public_id, 'name' => $first->name], ['id' => $second->public_id, 'name' => $second->name]];

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('grantedCertifications', $expected);
        $this->callOperation('GET', '/api/v1/events/'.$general->public_id, headers: $admin)->assertStatus(200)->assertJsonPath('grantedCertifications', []);
    }

    public function test_the_admins_read_answers_the_attendance_of_a_published_class_and_of_a_draft(): void
    {
        $class = $this->aClass();
        $came = $this->registered($class);
        $this->registered($class);
        [$meeting] = $this->meetings($class);
        $draft = $this->events->event('A draft', [$this->category], null, $this->at(5), publish: false);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($class, $came, $meeting, $as)->assertStatus(201);

        $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('registeredCount', 2)
            ->assertJsonPath('meetings.0.checkedInCount', 1)
            ->assertJsonPath('meetings.0.noShowCount', 0)
            ->assertJsonPath('mayTakeAttendance', true);
        $this->callOperation('GET', '/api/v1/events/'.$draft->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('registeredCount', 0)
            ->assertJsonPath('mayTakeAttendance', true);
        $this->callOperationFromRead('POST', '/api/v1/events/'.$class->public_id.'/submitAttendance', headers: $as)->assertStatus(200);
        $listed = $this->callOperation('GET', '/api/v1/events?state=draft,published,private,canceled&'.$this->span(), headers: $as)->assertStatus(200)->json('items');
        $row = array_values(array_filter((array) $listed, static fn (array $item): bool => $item['id'] === $class->public_id))[0];
        $this->assertIsString($row['attendanceSubmittedAt']);
    }

    public function test_a_key_that_reads_every_event_and_not_its_roster_is_not_given_the_rosters_counts(): void
    {
        $class = $this->aClass();
        $this->registered($class);
        $maker = $this->people->person();
        $this->give($maker, [Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView]);
        $made = DB::transaction(fn (): MadeKey => $this->app->make(IntegrationKeyService::class)->make('Events key '.$this->unknownId()->value, [Permission::EventsEventView, Permission::EventsEventPublisherView], null, null, $maker->publicId()));
        $as = ['MH-Integration-Key' => $made->text->text()];

        $calendar = (array) $this->callOperation('GET', '/api/v1/events/'.$class->public_id, headers: $as)->assertStatus(200)->json();

        $this->assertArrayNotHasKey('registeredCount', $calendar);
        $this->assertArrayNotHasKey('checkedInCount', (array) $calendar['meetings'][0]);
        $this->assertArrayHasKey('mayTakeAttendance', $calendar, 'A caller who reads every event is given the field.');
        $this->assertNull($calendar['mayTakeAttendance'], 'Nothing says it may take the attendance.');
    }

    public function test_a_roster_row_says_when_its_person_was_last_checked_in(): void
    {
        $class = $this->aClass();
        $person = $this->member(null);
        $came = $this->registered($class, $person);
        $this->registered($class);
        [$meeting] = $this->meetings($class);
        $this->travelTo($meeting->starts_at);
        [, $as] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsEventRosterView, Permission::EventsEventView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->checkIn($class, $came, $meeting, $as)->assertStatus(201);
        [, $own] = $this->signedIn(person: $person);
        $ownRead = $this->callOperation('GET', '/api/v1/eventRegistrations/'.$came->public_id, headers: $own)->assertStatus(200)->json('checkedInAt');

        $rows = (array) $this->callOperation('GET', '/api/v1/events/'.$class->public_id.'/registrations', headers: $as)->assertStatus(200)->json('items');

        $at = array_column($rows, 'checkedInAt', 'id');
        $this->assertIsString($ownRead);
        $this->assertSame($ownRead, $at[$came->public_id]);
        $this->assertCount(1, array_filter($at, static fn (mixed $moment): bool => $moment === null), 'One not checked in has none.');
    }

    public function test_a_page_of_events_costs_as_many_statements_however_many_events_it_lists(): void
    {
        [, $as] = $this->signedIn([Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsEventRosterView, Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit, Permission::EventsEventCheckInCreate, Permission::EventsEventRegistrationSearchView, Permission::EventsCheckInSignatureRequestCreate], person: $this->member(null));
        $this->dressed([2, 3]);
        $few = [$this->statementsOf('/api/v1/events?state=draft,published,private,canceled&'.$this->span(), $as, 2), $this->statementsOf('/api/v1/events?'.$this->span(), [], 2)];
        $this->dressed([4, 5, 6]);

        $many = [$this->statementsOf('/api/v1/events?state=draft,published,private,canceled&'.$this->span(), $as, 5), $this->statementsOf('/api/v1/events?'.$this->span(), [], 5)];

        $this->assertSame($few, $many);
    }

    /**
     * A certification a course grants, with a name that starts with a word.
     *
     * @param  Course  $course  The course.
     * @param  string  $word  The first word of its name.
     */
    private function granted(Course $course, string $word): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationFacts($word.' '.bin2hex(random_bytes(3)), '', null, null, 30, 30, [], $course, null, true));
    }

    /**
     * Free classes open to everyone, each of a course that grants a certification, with a person
     * registered: the calendar answers them whole to a caller nobody signed in.
     *
     * @param  list<int>  $days  How many days from now each starts.
     */
    private function dressed(array $days): void
    {
        foreach ($days as $day) {
            $class = $this->events->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0)), $this->at($day));
            $this->granted($this->courseOf($class), 'Safety');
            $this->registered($class);
        }
    }

    /**
     * The query of the days around now, in this test's category.
     */
    private function span(): string
    {
        $today = CarbonImmutable::now()->utc();

        return 'from='.$today->subDay()->format('Y-m-d').'&until='.$today->addDays(30)->format('Y-m-d').'&categoryId='.$this->category->id;
    }

    /**
     * How many statements one read of a list makes, after the same read once before.
     *
     * @param  string  $path  The list's path and query.
     * @param  array<string, string>  $headers  The header that names the caller.
     * @param  int  $items  How many it must list.
     */
    private function statementsOf(string $path, array $headers, int $items): int
    {
        $this->callOperation('GET', $path, headers: $headers)->assertStatus(200);
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->callOperation('GET', $path, headers: $headers)->assertStatus(200)->assertJsonCount($items, 'items');

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }
}

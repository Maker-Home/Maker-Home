<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\Memberships\MembershipRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventRegistration;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\AttendanceSubmissions;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\Completions;
use App\Services\Registrations\Registrations;
use App\Services\Reports\ReportDefinitions;
use App\Support\ActedBy;
use App\Support\Events\CourseDetails;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Refusal;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * The reports of events (docs/design.md REP-4, REP-1, REP-2, REP-10), each run through the engine as a
 * client runs it: what each event of a period did, with its income shown only to a reader who lists every
 * payment, narrowed to a course, a category or an instructor and grouped by course, in the same statements
 * for ten events as for one; the courses not taught for a while; and the nonmembers who joined after an
 * event, in the same statements for ten events as for one. Each run is narrowed to records of the test's own, since other tests of the run leave events and
 * courses of their own.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class EventReportsTest extends AttendanceTestCase
{
    #[Group('slow')]
    public function test_event_activity_counts_each_event_that_started_in_the_period(): void
    {
        [$course, , $teacher] = $this->paidClassWithAttendance();
        $canceled = $this->aClass(4, courseId: $course->id);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceled, 'The instructor is ill.'));
        $day = $this->days()->dayOf($this->at(3));
        $this->travelTo($this->at(6));

        $response = $this->runReport('eventActivity', ['parameters' => ['courseId' => $course->id]], $this->reader(true));
        $rows = $this->rows($response);

        $this->assertCount(2, $rows);
        $this->assertSame([
            'event' => $course->name,
            'day' => $day,
            'course' => $course->name,
            'instructors' => $teacher->display_name,
            'status' => 'published',
            'seats' => 3,
            'seatsTaken' => 2,
            'registrations' => 2,
            'checkedIn' => 1,
            'completed' => 1,
            'noShows' => 1,
            'income' => 5000,
            'notMeetingDemand' => false,
        ], array_diff_key($rows[0], ['categories' => true]));
        $this->assertStringContainsString($this->category->name, (string) $rows[0]['categories']);
        $this->assertSame(['canceled', 0, 0, 0], [$rows[1]['status'], $rows[1]['seatsTaken'], $rows[1]['noShows'], $rows[1]['income']]);
        $totals = array_column((array) $response->json('result.totals'), 'value', 'column');
        $this->assertSame([2, 5000], [$totals['seatsTaken'], $totals['income']]);
    }

    #[Group('slow')]
    public function test_event_activity_gives_no_income_to_a_reader_who_does_not_list_payments(): void
    {
        [$course] = $this->paidClassWithAttendance();
        $this->travelTo($this->at(6));

        $response = $this->runReport('eventActivity', ['parameters' => ['courseId' => $course->id]], $this->reader(false));

        $rows = $this->rows($response);
        $this->assertSame([2, null], [$rows[0]['seatsTaken'], $rows[0]['income']]);
        $this->assertNotContains('income', array_column((array) $response->json('result.totals'), 'column'));
    }

    #[Group('slow')]
    public function test_event_activity_is_narrowed_to_a_category_and_to_an_instructor_and_leaves_out_a_private_use(): void
    {
        [, $paid, $teacher] = $this->paidClassWithAttendance();
        $category = $this->ground->category('Category '.$this->ids->next()->value);
        $title = 'Open night '.$this->ids->next()->value;
        $this->events->event($title, [$category], EventFixture::area($this->ground->area()), $this->at(4), ['registration' => EventRegistration::None, 'description' => 'Come and see the space.']);
        $this->events->privateBooking($this->ground->area(), $category, $this->at(5));
        $this->travelTo($this->at(6));
        $reader = $this->reader(true);

        $this->assertSame([$title], array_column($this->rows($this->runReport('eventActivity', ['parameters' => ['categoryId' => $category->id]], $reader)), 'event'));
        $taught = $this->rows($this->runReport('eventActivity', ['parameters' => ['instructorPersonId' => $teacher->public_id]], $reader));
        $this->assertSame([$this->courseNameOf($paid)], array_column($taught, 'event'));
    }

    #[Group('slow')]
    public function test_event_activity_is_grouped_by_course(): void
    {
        [$course] = $this->paidClassWithAttendance();
        $this->aClass(4, courseId: $course->id);
        $this->travelTo($this->at(6));

        $response = $this->runReport('eventActivity', ['parameters' => ['courseId' => $course->id], 'groupBy' => 'course'], $this->reader(true));

        $this->assertSame(2, $response->json('result.rows.0.groupCount'));
        $group = $this->rows($response);
        $this->assertCount(1, $group);
        $this->assertSame([$course->name, 2, 1], [$group[0]['course'], $group[0]['seatsTaken'], $group[0]['checkedIn']]);
    }

    #[Group('slow')]
    public function test_event_activity_costs_the_same_statements_for_ten_events_as_for_one(): void
    {
        $course = $this->ground->membersCourse($this->money(0), 10);
        $first = $this->aClass(3, courseId: $course->id);
        $this->submitted($first, [$this->registered($first)]);
        $this->travelTo($this->at(20));
        $one = $this->statementsOfActivity($course);
        $this->travelBack();
        for ($day = 4; $day <= 12; $day++) {
            $event = $this->aClass($day, courseId: $course->id);
            $this->submitted($event, [$this->registered($event)]);
        }
        $this->travelTo($this->at(20));

        $this->assertCount(10, $this->rowsOfActivity($course));
        $this->assertSame($one, $this->statementsOfActivity($course));
    }

    #[Group('slow')]
    public function test_a_registration_canceled_after_the_class_started_is_still_counted_with_its_check_in(): void
    {
        $course = $this->ground->membersCourse($this->money(0), 4);
        $event = $this->aClass(3, courseId: $course->id);
        $came = $this->registered($event);
        $left = $this->registered($event);
        $meeting = $this->meetings($event)[0];
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->subHour());
        $this->registrations->canceled($left, $this->stored(Person::class)->whereKey($left->person_id)->sole());
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addMinutes(5));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($event, $came, $meeting, false, true, ActedBy::system()));
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addHour());
        $canceled = $this->app->make(Registrations::class)->cancel($came, ActedBy::person($this->people->withSignIn()), true, 'Left during the break.');
        $this->assertNotInstanceOf(Refusal::class, $canceled);
        $this->travelTo($this->at(6));

        $row = $this->rows($this->runReport('eventActivity', ['parameters' => ['courseId' => $course->id]], $this->reader(false)))[0];

        $this->assertSame([1, 1, 1], [$row['registrations'], $row['seatsTaken'], $row['checkedIn']], 'The one canceled after the start is counted; the one canceled before is not.');
    }

    #[Group('slow')]
    public function test_the_period_before_ends_the_day_before_the_first_day(): void
    {
        $course = $this->ground->membersCourse($this->money(0), 4);
        $before = $this->aClass(2, courseId: $course->id);
        $first = $this->aClass(3, courseId: $course->id);
        $after = $this->aClass(5, courseId: $course->id);
        $this->registered($before);
        $this->registered($first);
        $this->registered($first);
        $this->registered($after);
        $from = $this->days()->dayOf($this->at(3));
        $to = $this->days()->dayOf($this->at(4));
        $this->travelTo($this->at(8));

        $response = $this->runReport('eventActivity', ['from' => $from, 'to' => $to, 'comparePrevious' => true, 'parameters' => ['courseId' => $course->id]], $this->reader(false));

        $this->assertCount(1, $this->rows($response));
        $this->assertSame(2, array_column((array) $response->json('result.totals'), 'value', 'column')['registrations']);
        $this->assertSame(1, array_column((array) $response->json('result.previousTotals'), 'value', 'column')['registrations'], 'The class on the day before the first is in the period before, and the one after the last in neither.');
    }

    #[Group('slow')]
    public function test_income_takes_off_a_partial_refund(): void
    {
        $course = $this->ground->membersCourse($this->money(2500), 3);
        $event = $this->events->membersClass($this->ground->area(), $this->category, $course, $this->at(3));
        $this->paidSeat($event, $this->member());
        $refunded = $this->paidSeat($event, $this->member());
        $payment = $this->stored(Payment::class)->where('payer_person_id', $refunded->person_id)->orderByDesc('id')->firstOrFail();
        $refund = DB::transaction(fn (): object => $this->app->make(Ledger::class)->recordExternalRefund($payment, new Money(1000, $payment->currency), now()->format('Y-m-d'), 'Left early.', null, ActedBy::system()));
        $this->assertNotInstanceOf(Refusal::class, $refund);
        $this->travelTo($this->at(6));

        $row = $this->rows($this->runReport('eventActivity', ['parameters' => ['courseId' => $course->id]], $this->reader(true)))[0];

        $this->assertSame(4000, $row['income']);
    }

    #[Group('slow')]
    public function test_a_person_who_joined_an_hour_after_the_class_started_is_counted_and_one_who_joined_an_hour_before_is_not(): void
    {
        $event = $this->twoPriceClass();
        $after = $this->stored(Person::class)->whereKey($this->paidSeat($event, $this->visitor())->person_id)->sole();
        $before = $this->stored(Person::class)->whereKey($this->paidSeat($event, $this->visitor())->person_id)->sole();
        $start = CarbonImmutable::instance($this->meetings($event)[0]->starts_at);
        $this->travelTo($start->subHour());
        $this->joinedToday($before);
        $this->travelTo($start->addHour());
        $this->joinedToday($after);
        $this->travelTo($start->addHours(2));
        [, $reader] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView]);

        $rows = array_column((array) $this->runReport('nonmembersWhoJoined', [], $reader)->json('result.rows'), 'cells', 'personId');

        $this->assertArrayNotHasKey($before->public_id, $rows, 'A member when the class started.');
        $this->assertArrayHasKey($after->public_id, $rows);
        $cells = array_column((array) $rows[$after->public_id], 'value', 'column');
        $this->assertSame([$this->days()->today(), $this->days()->today()], [$cells['eventDay'], $cells['memberSince']]);
    }

    public function test_courses_not_taught_gives_a_course_never_taught_and_not_one_taught_recently(): void
    {
        $never = $this->ground->membersCourse($this->money(0), 4);
        $recent = $this->ground->membersCourse($this->money(0), 4);
        $this->aClass(2, courseId: $recent->id);
        $taughtOn = $this->days()->dayOf($this->at(2));
        $this->travelTo($this->at(40));
        $reader = $this->reader(false);

        $names = array_column($this->rows($this->runReport('coursesNotTaught', ['parameters' => ['days' => '30']], $reader)), null, 'course');
        $this->assertSame([null, 0], [$names[$never->name]['lastClass'], $names[$never->name]['classes']]);
        $this->assertArrayHasKey($recent->name, $names, 'Its class started more than thirty days ago.');
        $this->assertSame([$taughtOn, 1], [$names[$recent->name]['lastClass'], $names[$recent->name]['classes']]);

        $later = array_column($this->rows($this->runReport('coursesNotTaught', [], $reader)), 'course');
        $this->assertContains($never->name, $later);
        $this->assertNotContains($recent->name, $later, 'Its class started less than the 180 days asked where none are given.');
    }

    #[Group('slow')]
    public function test_nonmembers_who_joined_counts_a_person_who_joined_after_a_class_and_not_one_already_a_member(): void
    {
        $event = $this->twoPriceClass();
        $member = $this->paidSeat($event, $this->member());
        $visitor = $this->paidSeat($event, $this->visitor());
        $eventDay = $this->days()->dayOf($this->at(10));
        $this->travelTo($this->at(25));
        $this->fixture->inGoodStanding(holder: $this->stored(Person::class)->whereKey($visitor->person_id)->sole());
        $joinedOn = $this->fixture->day(-10);
        [, $reader] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, Permission::MembersMembershipView]);

        $response = $this->runReport('nonmembersWhoJoined', ['from' => $this->firstDay(), 'to' => $this->days()->today()], $reader);

        $people = array_column((array) $response->json('result.rows'), 'personId');
        $this->assertNotContains($this->publicIdOf($member), $people);
        $rows = array_values(array_filter($this->rows($response), fn (array $row): bool => $row['displayName'] === $this->stored(Person::class)->whereKey($visitor->person_id)->value('display_name')));
        $this->assertCount(1, $rows);
        $this->assertSame([$this->courseNameOf($event), $eventDay, $joinedOn], [$rows[0]['event'], $rows[0]['eventDay'], $rows[0]['memberSince']]);
        $this->assertNotNull($rows[0]['plan']);
    }

    #[Group('slow')]
    public function test_nonmembers_who_joined_costs_the_same_statements_for_ten_events_as_for_one(): void
    {
        $joined = function (int $from, int $to): void {
            $visitors = [];
            for ($day = $from; $day <= $to; $day++) {
                $event = $this->events->twoPriceClass($this->ground->area(), $this->category, $this->ground->twoPriceCourse($this->money(3000), $this->money(4500), $this->money(800)), $this->at($day));
                $visitors[] = $this->stored(Person::class)->whereKey($this->paidSeat($event, $this->visitor())->person_id)->sole();
            }
            $this->travelTo($this->at(25));
            foreach ($visitors as $visitor) {
                $this->fixture->inGoodStanding(holder: $visitor);
            }
        };
        $joined(3, 3);
        $one = $this->statementsOfJoined();
        $this->travelBack();
        $joined(4, 12);

        $this->assertSame($one, $this->statementsOfJoined());
    }

    /**
     * A course with a class of it three days from now, of three seats at 2500, taught by a person: two
     * members paid their seats, one checked in and marked completed, and attendance submitted.
     *
     * @return array{0: CourseDetails, 1: Event, 2: Person} The course, the class and its instructor.
     */
    private function paidClassWithAttendance(): array
    {
        $course = $this->ground->membersCourse($this->money(2500), 3);
        $event = $this->events->membersClass($this->ground->area(), $this->category, $course, $this->at(3));
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $came = $this->paidSeat($event, $this->member());
        $this->paidSeat($event, $this->member());
        $this->submitted($event, [$came]);

        return [$course, $event, $teacher];
    }

    /**
     * A person registered for a class with a price, their seat paid with their saved method.
     *
     * @param  Event  $event  The class.
     * @param  Person  $person  Who.
     */
    private function paidSeat(Event $event, Person $person): Registration
    {
        $registration = $this->registrations->registered($event, $person)->registrations[0];
        $this->work();
        $paid = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertNotNull($paid->confirmed_at, 'The seat is paid.');

        return $paid;
    }

    /**
     * A membership a person opens now, paid from today for a month.
     *
     * @param  Person  $person  Who joins.
     */
    private function joinedToday(Person $person): void
    {
        $memberships = $this->app->make(MembershipRepository::class);
        $opened = $memberships->create(new NewMembership($person, $this->fixture->plan()));
        $this->assertInstanceOf(Membership::class, $opened);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($opened, $this->days()->today(), $this->fixture->day(30), MembershipWriter::Payment));
    }

    /**
     * A nonmember with a sign-in and a saved method whose charges succeed, who has signed the agreement.
     */
    private function visitor(): Person
    {
        $person = $this->people->withSignIn();
        $this->savedFake($person, $this->plugin, 'succeeded');
        $this->signAgreement($person);

        return $person;
    }

    /**
     * Take a class's attendance half an hour into its one meeting, as an admin who manages events: some
     * of its registrations checked in and marked completed, then submitted. The clock is put back.
     *
     * @param  Event  $event  The class.
     * @param  list<Registration>  $completed  Who came and completed it.
     */
    private function submitted(Event $event, array $completed = []): void
    {
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $this->travelTo(CarbonImmutable::instance($meeting->starts_at)->addMinutes(30));
        $admin = $this->people->withSignIn();
        foreach ($completed as $registration) {
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(CheckIns::class)->checkIn($event, $registration, $meeting, false, true, ActedBy::system()));
            $this->assertNotInstanceOf(Refusal::class, $this->app->make(Completions::class)->set($registration, null, ActedBy::person($admin), true));
        }
        $this->assertInstanceOf(Event::class, $this->app->make(AttendanceSubmissions::class)->submit($event, ActedBy::person($admin)));
        $this->travelBack();
    }

    /**
     * A caller who runs reports and reads every event and its demand, and lists every payment or not.
     *
     * @param  bool  $payments  Whether they list every payment.
     * @return array<string, string> The header that names them.
     */
    private function reader(bool $payments): array
    {
        return $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsEventView, Permission::EventsEventPublisherView, Permission::EventsDemandView, ...($payments ? [Permission::MoneyChargeView, Permission::MoneyPaymentView, Permission::MoneyRefundOrderView] : [])])[1];
    }

    /**
     * Run a report, over the days from the test's first to today where the body gives no days, answered
     * as declared and done.
     *
     * @param  string  $key  The report's key.
     * @param  array<string, mixed>  $body  The run's fields.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $key, array $body, array $headers): TestResponse
    {
        $definition = $this->app->make(ReportDefinitions::class)->find($key);
        $this->assertNotNull($definition);
        $days = $definition->period()->value === 'day' ? ['on' => $this->days()->today()] : ['from' => $this->firstDay(), 'to' => $this->days()->today()];
        $response = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', [...$days, ...$body], $headers);
        $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
        $this->assertRespondsAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows, each its cells by column.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return list<array<string, mixed>>
     */
    private function rows(TestResponse $response): array
    {
        return array_map(static fn (array $row): array => array_column((array) $row['cells'], 'value', 'column'), array_values((array) $response->json('result.rows')));
    }

    /**
     * The activity of a course's classes from the test's first day to today, as the definition gives it.
     *
     * @param  CourseDetails  $course  The course.
     * @return list<array<string, mixed>>
     */
    private function rowsOfActivity(CourseDetails $course): array
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('eventActivity');
        $this->assertNotNull($definition);

        return array_map(static fn (object $row): array => $row->cells, $definition->rows($this->activityQuery($course), 1000));
    }

    /**
     * How many statements a run of a course's activity sends, its rows and its total.
     *
     * @param  CourseDetails  $course  The course.
     */
    private function statementsOfActivity(CourseDetails $course): int
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('eventActivity');
        $this->assertNotNull($definition);
        $query = $this->activityQuery($course);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $definition->rows($query, 1000);
        $definition->moneyTotals($query);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /**
     * How many statements the rows of the nonmembers who joined send, from the test's first day to today,
     * with at least one row among them, read the second time, so what a process reads once is not counted.
     */
    private function statementsOfJoined(): int
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('nonmembersWhoJoined');
        $this->assertNotNull($definition);
        $query = new ReportQuery($this->firstDay(), $this->days()->today(), $this->days()->now());
        $definition->rows($query, 1000);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = $definition->rows($query, 1000);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertNotSame([], $rows);

        return $count;
    }

    /**
     * The query of a course's activity from the test's first day to today.
     *
     * @param  CourseDetails  $course  The course.
     */
    private function activityQuery(CourseDetails $course): ReportQuery
    {
        return new ReportQuery($this->firstDay(), $this->days()->today(), $this->days()->now(), ['courseId' => $course->id]);
    }

    /**
     * The name of a class's course, which is its title.
     *
     * @param  Event  $event  The class.
     */
    private function courseNameOf(Event $event): string
    {
        return $this->courseOf($event)->name;
    }

    /**
     * The public id of a registration's person.
     *
     * @param  Registration  $registration  The registration.
     */
    private function publicIdOf(Registration $registration): string
    {
        return (string) $this->stored(Person::class)->whereKey($registration->person_id)->value('public_id');
    }

    /**
     * The day the test started on, as the organization counts it.
     */
    private function firstDay(): string
    {
        return $this->days()->dayOf($this->today->setTime(12, 0));
    }

    /**
     * The days as the organization counts them.
     */
    private function days(): MembershipDays
    {
        return $this->app->make(MembershipDays::class);
    }
}

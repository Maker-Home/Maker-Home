<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Events\EventBook;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Events\EventInput;
use App\Support\Events\MeetingInput;
use App\Support\Registrations\RegistrationSettings;
use App\Support\Reports\ReportQuery;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;

/**
 * Who is registered for a coming event and has not signed the waiver (docs/design.md AGR-9, AGR-4, AGR-5,
 * REP-7): an unsigned registrant of an event that asks the waiver within the days chosen is listed, and a
 * signed one, a canceled registration, a canceled event's registrant, a registration not confirmed, an
 * event that asks no waiver and a meeting past the window are not;
 * where no waiver is set up every part is still to sign. A row is about a registration, so the report is
 * refused to an instructor who reads the roster of their own event alone and to a guardian; and a run costs
 * the same statements for three registrations as for thirty.
 *
 * Other tests of the run leave registrations of their own, so a test looks for the rows of the people it
 * registered, by their ids.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class WaiverUnsignedForEventsReportTest extends AttendanceTestCase
{
    /** How many registrations the test of a run's cost adds to the three it starts with. */
    private const int MORE_REGISTRATIONS = 27;

    public function test_an_unsigned_registrant_of_an_event_that_asks_the_waiver_within_the_window_is_listed_and_no_one_else(): void
    {
        $asking = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        $unsigned = $this->unsignedPerson('Unsigned Example');
        $signed = $this->member(null);
        $canceled = $this->unsignedPerson('Canceled Example');
        $notAsked = $this->unsignedPerson('Not Asked Example');
        $later = $this->unsignedPerson('Later Example');
        $this->registered($asking, $unsigned);
        $this->registered($asking, $signed);
        $this->registrations->canceled($this->registered($asking, $canceled), $canceled);
        $this->registered($this->eventWithAgeLines([], $this->at(4)), $notAsked);
        $this->registered($this->eventWithAgeLines([], $this->at(20), waiverAsked: true), $later);
        $viewer = $this->viewer();
        $people = [$unsigned, $signed, $canceled, $notAsked, $later];

        $rows = $this->rowsOf($this->runReport([], $viewer), $people);
        $this->assertSame([[$unsigned->public_id, 'Sample class for ages', 'person']], array_map(static fn (array $row): array => [$row['personId'], $row['event'], $row['stillToSign']], $rows));
        $this->assertSame($this->at(3)->format('Y-m-d\TH:i:s.u\Z'), $rows[0]['startsAt']);
        $this->assertSame([$unsigned->public_id, $later->public_id], array_column($this->rowsOf($this->runReport(['parameters' => ['withinDays' => '30']], $viewer), $people), 'personId'), 'By the meeting\'s start.');

        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, '');
        $this->assertSame(self::sortedRows([[$unsigned->public_id, 'person'], [$signed->public_id, 'person']]), self::sortedRows(array_map(static fn (array $row): array => [$row['personId'], $row['stillToSign']], $this->rowsOf($this->runReport([], $viewer), [$unsigned, $signed]))), 'With no waiver set up, every part is still to sign.');
    }

    public function test_the_registrants_of_a_canceled_event_and_a_registration_not_confirmed_are_not_listed(): void
    {
        $canceledEvent = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        $ofCanceled = $this->unsignedPerson('Canceled Event Example');
        $this->registered($canceledEvent, $ofCanceled);
        $this->assertInstanceOf(Event::class, $this->app->make(EventBook::class)->cancel($canceledEvent, 'The room is closed.'));
        [$admin] = $this->signedIn([Permission::EventsRegistrationManage, Permission::MembersPersonView]);
        $unpaid = $this->unsignedPerson('Unpaid Example');
        $this->assertNull($this->registrations->byAdmin($this->roomyEvent(2500), $unpaid, $admin, false)->confirmed_at);

        $this->assertSame([], $this->rowsOf($this->runReport([], $this->viewer()), [$ofCanceled, $unpaid]));
    }

    public function test_an_instructor_who_reads_their_own_events_roster_and_a_guardian_are_refused(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), waiverAsked: true);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->registered($event, $minor);
        $instructor = $this->people->withSignIn();
        $this->teach($event, [$instructor]);
        [, $asInstructor] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonView], person: $instructor);
        [, $asGuardian] = $this->signedIn([Permission::ReportsReportRun], person: $guardian);

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $asInstructor)->assertStatus(200);
        foreach (['instructor' => $asInstructor, 'guardian' => $asGuardian] as $who => $caller) {
            $refused = $this->callOperation('POST', '/api/v1/reports/waiverUnsignedForEvents/runs', [], $caller)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'events.registration.viewAll');
            $this->assertStringNotContainsString($minor->public_id, (string) $refused->getContent(), "The {$who} is told nothing of the registrants.");
        }
        $this->assertSame([$minor->public_id], array_column($this->rowsOf($this->runReport([], $this->viewer()), [$minor]), 'personId'));
    }

    #[Group('slow')]
    public function test_a_run_costs_the_same_statements_for_three_registrations_as_for_thirty(): void
    {
        $event = $this->roomyEvent();
        foreach (range(1, 3) as $ignored) {
            $this->registered($event, $this->unsignedPerson());
        }
        $definition = $this->app->make(ReportDefinitions::class)->find('waiverUnsignedForEvents');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now());
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        foreach (range(1, self::MORE_REGISTRATIONS) as $index) {
            $person = $this->unsignedPerson();
            $this->registered($event, $person);
            if ($index % 3 === 0) {
                $this->signWaiver($person);
            }
        }
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query(), 10_000);
        });

        $this->assertGreaterThanOrEqual(3 + self::MORE_REGISTRATIONS - 9, count($rows));
        $this->assertSame($before, $after, 'Twenty-seven more registrations take no read of their own.');
    }

    /**
     * An event for everyone that asks the waiver, published, starting in three days, with a seat for
     * each registration the test of a run's cost makes.
     *
     * @param  int  $price  Its price for members and nonmembers alike, in minor units; free with 0.
     */
    private function roomyEvent(int $price = 0): Event
    {
        $book = $this->app->make(EventBook::class);
        $input = new EventInput(
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'prices.member', 'prices.nonmember', 'waiverAsked'],
            title: 'Sample open night',
            categoryIds: [$this->category->id],
            audience: EventAudience::Everyone,
            seats: 3 + self::MORE_REGISTRATIONS,
            memberPrice: $this->money($price),
            nonmemberPrice: $this->money($price),
            waiverAsked: true,
        );
        $start = $this->at(3);
        $event = $book->create($input, null, EventFixture::area($this->ground->area()), [new MeetingInput(null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * A person with a sign-in who has signed nothing.
     *
     * @param  ?string  $name  Their display name; a made-up one when null.
     */
    private function unsignedPerson(?string $name = null): Person
    {
        return $name === null ? $this->people->withSignIn() : $this->people->person(name: $name);
    }

    /**
     * A person signed in who runs reports, lists every event's registrations and sees everyone's names.
     *
     * @return array<string, string>
     */
    private function viewer(): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportRun, Permission::EventsRegistrationViewAll, Permission::MembersPersonView]);

        return $headers;
    }

    /**
     * Run the report for today, answered as declared and done at once.
     *
     * @param  array<string, mixed>  $body  The run's body.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $body, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/waiverUnsignedForEvents/runs', $body, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $this->assertSame('done', $response->json('state'));

        return $response;
    }

    /**
     * A run's rows of some people, each its cells by column, in the run's order.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @param  list<Person>  $people  The people looked for.
     * @return list<array<string, mixed>>
     */
    private function rowsOf(TestResponse $response, array $people): array
    {
        $ids = array_map(static fn (Person $person): string => $person->public_id, $people);
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            if (in_array($row['personId'], $ids, true)) {
                $rows[] = ['personId' => $row['personId'], ...array_column((array) $row['cells'], 'value', 'column')];
            }
        }

        return $rows;
    }

    /**
     * Some rows, sorted.
     *
     * @param  list<list<mixed>>  $rows  The rows.
     * @return list<list<mixed>>
     */
    private static function sortedRows(array $rows): array
    {
        usort($rows, static fn (array $one, array $other): int => $one <=> $other);

        return $rows;
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function queriesOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\People\Person;
use App\Services\Documents\DocumentRepository;
use App\Services\Events\EventRepository;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Documents\DocumentChange;
use App\Support\Events\EventInput;
use App\Support\Events\PricingLevelInput;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Reports\ReportQuery;
use Database\Fixtures\EventFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Registrations\AttendanceTestCase;
use Tests\Support\Agreements\TestAgreements;
use Tests\Support\Registrations\CourseAgreementsAsked;

/**
 * Who is registered for a coming event and has not signed what it asks (docs/design.md AGR-9, AGR-4, AGR-5,
 * AGR-8, REP-7): an unsigned registrant of an event that asks its area's agreement within the days chosen
 * is listed, and a signed one, a canceled registration, a canceled event's registrant, a registration not
 * confirmed, an event that asks nothing and a meeting past the window are not; a class that asks its area's
 * agreement and its course's document gives a row for each still to sign, in that order; a person under 18
 * with the guardian's part left is listed; an online class whose course asks nothing gives none. A row is
 * about a registration, so the report is refused to an instructor who reads the roster of their own event
 * alone and to a guardian; and a run costs the same statements for three registrations as for thirty.
 *
 * Other tests of the run leave registrations of their own, so a test looks for the rows of the people it
 * registered, by their ids.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class AgreementsUnsignedForEventsReportTest extends AttendanceTestCase
{
    use CourseAgreementsAsked;

    /** How many registrations the test of a run's cost adds to the three it starts with. */
    private const int MORE_REGISTRATIONS = 27;

    public function test_an_unsigned_registrant_of_an_event_that_asks_its_area_s_agreement_within_the_window_is_listed_and_no_one_else(): void
    {
        $asking = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $unsigned = $this->unsignedPerson('Unsigned Example');
        $signed = $this->member(null);
        $canceled = $this->unsignedPerson('Canceled Example');
        $notAsked = $this->unsignedPerson('Not Asked Example');
        $later = $this->unsignedPerson('Later Example');
        $this->registered($asking, $unsigned);
        $this->registered($asking, $signed);
        $this->registrations->canceled($this->registered($asking, $canceled), $canceled);
        $this->registered($this->eventWithAgeLines([], $this->at(4)), $notAsked);
        $this->registered($this->eventWithAgeLines([], $this->at(20), agreementsAsked: true), $later);
        $viewer = $this->viewer();
        $people = [$unsigned, $signed, $canceled, $notAsked, $later];

        $rows = $this->rowsOf($this->runReport([], $viewer), $people);
        $this->assertSame([[$unsigned->public_id, 'Sample class for ages', $this->titleOf($this->placeAgreement), 'person']], array_map(static fn (array $row): array => [$row['personId'], $row['event'], $row['agreement'], $row['stillToSign']], $rows));
        $this->assertSame($this->at(3)->format('Y-m-d\TH:i:s.u\Z'), $rows[0]['startsAt']);
        $this->assertSame([$unsigned->public_id, $later->public_id], array_column($this->rowsOf($this->runReport(['parameters' => ['withinDays' => '30']], $viewer), $people), 'personId'), 'By the meeting\'s start.');
    }

    public function test_a_registrant_the_agreement_is_not_asked_of_gives_no_row(): void
    {
        $asking = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $member = $this->unsignedPerson('Member Example');
        $this->fixture->inGoodStanding(holder: $member);
        $nonmember = $this->unsignedPerson('Nonmember Example');
        $this->registered($asking, $member);
        $this->registered($asking, $nonmember);
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($this->placeAgreement, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));

        $this->assertSame([$member->public_id], array_column($this->rowsOf($this->runReport([], $this->viewer()), [$member, $nonmember]), 'personId'), 'An agreement for members gives a row for a member alone.');
        // Made for everyone again, so no later test at these areas meets an agreement for a set.
        $this->app->make(DocumentRepository::class)->change($this->placeAgreement, new DocumentChange(true, null), null);
    }

    public function test_a_class_asking_its_area_s_agreement_and_its_course_s_document_gives_a_row_for_each_still_to_sign(): void
    {
        $class = $this->classForEveryone();
        $rules = $this->askCourseAgreement($class, $this->courseOf($class));
        $unsigned = $this->unsignedPerson('Unsigned Example');
        $signedOne = $this->unsignedPerson('Signed One Example');
        $this->registered($class, $unsigned);
        $this->registered($class, $signedOne);
        $this->signAgreement($signedOne);

        $rows = $this->rowsOf($this->runReport([], $this->viewer()), [$unsigned, $signedOne]);
        $this->assertSame([
            [$signedOne->public_id, $this->titleOf($rules)],
            [$unsigned->public_id, $this->titleOf($this->placeAgreement)],
            [$unsigned->public_id, $this->titleOf($rules)],
        ], array_map(static fn (array $row): array => [$row['personId'], $row['agreement']], $rows), 'By name, then the area\'s agreement before the course\'s document.');
    }

    public function test_a_person_under_18_with_the_guardian_s_part_left_is_listed(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        ['minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->registered($event, $minor);
        $this->signAgreement($minor);

        $this->assertSame([[$minor->public_id, $this->titleOf($this->placeAgreement), 'guardian']], array_map(static fn (array $row): array => [$row['personId'], $row['agreement'], $row['stillToSign']], $this->rowsOf($this->runReport([], $this->viewer()), [$minor])));
    }

    public function test_an_online_class_whose_course_asks_nothing_gives_no_row(): void
    {
        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));
        $online = $this->events->onlineClass($this->category, $course, $this->at(3));
        $person = $this->unsignedPerson('Online Example');
        $this->registered($online, $person);

        $this->assertSame([], $this->rowsOf($this->runReport([], $this->viewer()), [$person]));
    }

    public function test_the_registrants_of_a_canceled_event_and_a_registration_not_confirmed_are_not_listed(): void
    {
        $canceledEvent = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        $ofCanceled = $this->unsignedPerson('Canceled Event Example');
        $this->registered($canceledEvent, $ofCanceled);
        $this->assertInstanceOf(Event::class, $this->app->make(EventRepository::class)->cancel($canceledEvent, 'The room is closed.'));
        [$admin] = $this->signedIn([Permission::EventsEventPurchaseDelete, Permission::EventsEventRegistrationCreate, Permission::MembersPersonView]);
        $unpaid = $this->unsignedPerson('Unpaid Example');
        $this->assertNull($this->registrations->byAdmin($this->roomyEvent(2500), $unpaid, $admin, false)->confirmed_at);

        $this->assertSame([], $this->rowsOf($this->runReport([], $this->viewer()), [$ofCanceled, $unpaid]));
    }

    public function test_an_instructor_who_reads_their_own_events_roster_and_a_guardian_are_refused(): void
    {
        $event = $this->eventWithAgeLines([], $this->at(3), agreementsAsked: true);
        ['guardian' => $guardian, 'minor' => $minor] = $this->people->guardianAndMinor(15);
        $this->registered($event, $minor);
        $instructor = $this->people->withSignIn();
        $this->teach($event, [$instructor]);
        [, $asInstructor] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonView], person: $instructor);
        [, $asGuardian] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView], person: $guardian);

        $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $asInstructor)->assertStatus(200);
        foreach (['instructor' => $asInstructor, 'guardian' => $asGuardian] as $who => $caller) {
            $refused = $this->callOperation('POST', '/api/v1/reports/agreementsUnsignedForEvents/runs', [], $caller)
                ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'events.eventRegistration.view');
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
        $definition = $this->app->make(ReportDefinitions::class)->find('agreementsUnsignedForEvents');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $query = static fn (): ReportQuery => new ReportQuery($days->today(), $days->today(), $days->now());
        // One run first, uncounted: whatever the process looks up once is looked up before the count.
        $definition->rows($query(), 10_000);
        $before = $this->queriesOf(static fn (): array => $definition->rows($query(), 10_000));
        foreach (range(1, self::MORE_REGISTRATIONS) as $index) {
            $person = $this->unsignedPerson();
            $this->registered($event, $person);
            if ($index % 3 === 0) {
                $this->signAgreement($person);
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
     * An event for everyone that asks its area's agreement, published, starting in three days, with a seat for
     * each registration the test of a run's cost makes.
     *
     * @param  int  $price  Its price for members and nonmembers alike, in minor units; free with 0.
     */
    private function roomyEvent(int $price = 0): Event
    {
        $book = $this->app->make(EventRepository::class);
        $input = new EventInput(
            pricingLevels: [new PricingLevelInput(null, null, null, $this->money($price), $this->money($price), null, null)],
            sent: ['title', 'categoryIds', 'whoCanCome', 'seats', 'pricingLevels', 'agreementsAsked'],
            title: 'Sample open night',
            categoryIds: [$this->category->id],
            audience: EventAudience::Everyone,
            seats: 3 + self::MORE_REGISTRATIONS,
            agreementsAsked: true,
        );
        $start = $this->at(3);
        $event = $book->create($input, null, EventFixture::inAreas(), [EventFixture::meetingIn($this->ground->area(), null, $start, $start->modify('+2 hours'))]);
        $this->assertInstanceOf(Event::class, $event);
        $published = $book->publish($event);
        $this->assertInstanceOf(Event::class, $published);

        return $published;
    }

    /**
     * A free class for everyone, of a new course, held in an area of the test's own and starting in three
     * days.
     */
    private function classForEveryone(): Event
    {
        $course = $this->ground->twoPriceCourse($this->money(0), $this->money(0), $this->money(0));

        return $this->events->event('Safety class one', [$this->category], EventFixture::area($this->ground->area()), $this->at(3), ['courseId' => $course->id]);
    }

    /**
     * A document's title at its current version, as a row names it.
     *
     * @param  Document  $document  The document.
     */
    private function titleOf(Document $document): string
    {
        return $this->app->make(TestAgreements::class)->currentVersions([$document])[$document->id]->title;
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
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::EventsEventPurchaseView, Permission::EventsEventRegistrationView, Permission::EventsEventWaitlistEntryView, Permission::MembersPersonView]);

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
        $response = $this->callOperation('POST', '/api/v1/reports/agreementsUnsignedForEvents/runs', $body, $headers)->assertStatus(202);
        $this->assertRespondsAsDeclared($response);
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

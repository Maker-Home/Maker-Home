<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Jobs\Reports\RunHeavyReport;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Queues\Facts\GuardianMissing;
use App\Services\Reports\ReportDefinitions;
use App\Support\Queues\QueueFact;
use App\Support\Reports\ReportQuery;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;

/**
 * The reports of age (docs/design.md AGE-9, AGE-1, AGE-2, AGE-7, AGE-8, QUE-3), run through the engine as
 * a client runs them: the members in each age band, as the bands are set, every band given and the members
 * with no date of birth on record apart; the young members with no guardian on record, row for row the
 * items of the guardian missing queue; and the members whose birthday within the days starts another band.
 * Each reads the same statements for more people as for fewer. Other tests leave people of their own, so
 * counts are read before and after a test's own people are made, and a row is looked for by its id.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class AgeReportsTest extends ReportsTestCase
{
    /** How many people the memberships' reports read together. */
    private const int BATCH = 500;

    #[Group('slow')]
    public function test_members_by_age_band_counts_each_band_and_those_with_no_date_of_birth(): void
    {
        $reader = $this->reader();
        $was = $this->bandsOf($this->runHeavy('membersByAgeBand', ['on' => $this->today()], $reader));
        $this->member(12);
        $this->member(40);
        $unknown = $this->member(30);
        $this->dateOfBirth($unknown, null);
        $this->people->person(16);

        $now = $this->bandsOf($this->runHeavy('membersByAgeBand', ['on' => $this->today()], $reader));

        $this->assertSame(['Under 16', '16 to 17', '18 and over', 'No date of birth on record'], array_keys($now), 'Every band, named by its ages as they are set.');
        $this->assertSame([1, 0, 1, 1], array_map(static fn (int $members, int $before): int => $members - $before, $now, $was), 'A band with no new member is still a row; a person who is no member is not counted.');
    }

    public function test_young_members_with_no_guardian_are_the_items_of_the_queue(): void
    {
        $alone = $this->member(12);
        $guarded = $this->people->guardianAndMinor(13)['minor'];
        $this->fixture->inGoodStanding(holder: $guarded);

        $response = $this->runReport('youngMembersWithoutGuardian', [], $this->reader());

        $rows = $this->rowsOf($response);
        $this->assertSame(array_map(static fn (QueueFact $item): string => $item->recordId->value, $this->app->make(GuardianMissing::class)->items()), array_keys($rows), 'The report and the queue never differ.');
        $this->assertSame(['displayName' => $alone->display_name, 'ageKnownBy' => 'Date of birth'], array_intersect_key($rows[$alone->public_id] ?? [], ['displayName' => true, 'ageKnownBy' => true]));
        $this->assertArrayNotHasKey($guarded->public_id, $rows);
    }

    #[Group('slow')]
    public function test_members_about_to_change_band_are_those_whose_birthday_within_the_days_starts_one(): void
    {
        $soon = $this->member(15);
        $this->dateOfBirth($soon, $this->bornDaysBefore(16, 10));
        $later = $this->member(17);
        $this->dateOfBirth($later, $this->bornDaysBefore(18, 40));
        $nonmember = $this->people->person(15);
        $this->dateOfBirth($nonmember, $this->bornDaysBefore(16, 5));
        $reader = $this->reader();
        $ours = [$soon->public_id, $later->public_id, $nonmember->public_id];

        $within = array_intersect_key($this->rowsOf($this->runHeavy('ageBandChanges', ['on' => $this->today()], $reader)), array_flip($ours));
        $wider = array_intersect_key($this->rowsOf($this->runHeavy('ageBandChanges', ['on' => $this->today(), 'parameters' => ['days' => '60']], $reader)), array_flip($ours));

        $this->assertSame([$soon->public_id => ['displayName' => $soon->display_name, 'birthday' => $this->daysOn(10), 'turns' => 16, 'band' => '16 to 17']], $within, 'Within the setting\'s 30 days; a person who is no member is not listed.');
        $this->assertSame([$soon->public_id, $later->public_id], array_keys($wider), 'By the birthday.');
        $this->assertSame(['displayName' => $later->display_name, 'birthday' => $this->daysOn(40), 'turns' => 18, 'band' => '18 and over'], $wider[$later->public_id]);
    }

    #[Group('slow')]
    public function test_members_by_age_band_gives_no_band_to_a_reader_who_does_not_see_ages(): void
    {
        $this->member(12);
        [, $person] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView]);
        $key = $this->key([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView]);

        foreach (['a person' => $person, 'a key' => $key] as $who => $headers) {
            $read = $this->runHeavy('membersByAgeBand', ['on' => $this->today()], $headers);
            $this->assertSame([], (array) $read->json('result.rows'), "No band's count is given to {$who} who lists memberships and does not see ages, not even a zero.");
            $this->assertSame(0, $read->json('result.rowCount'));
        }
    }

    #[Group('slow')]
    public function test_a_row_of_a_young_person_or_a_birthday_is_withheld_from_a_reader_who_does_not_see_dates_of_birth(): void
    {
        $this->member(12);
        $this->dateOfBirth($this->member(15), $this->bornDaysBefore(16, 10));
        [, $reader] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView]);

        $young = $this->runReport('youngMembersWithoutGuardian', [], $reader);
        $changes = $this->runHeavy('ageBandChanges', ['on' => $this->today()], $reader);

        foreach ([$young, $changes] as $read) {
            $this->assertSame([], (array) $read->json('result.rows'), 'Every row tells an age, so none is given.');
            $this->assertSame(0, $read->json('result.rowCount'), 'A row withheld is in no count.');
        }
    }

    #[Group('slow')]
    public function test_each_report_of_age_reads_the_same_statements_for_more_people(): void
    {
        $this->keepInOneBatch(9);
        $this->someYoungMembers();
        $definitions = $this->app->make(ReportDefinitions::class);
        $days = $this->app->make(MembershipDays::class);
        $query = new ReportQuery($days->today(), $days->today(), $days->now(), ['days' => '60']);
        $counts = [];
        foreach (['membersByAgeBand', 'youngMembersWithoutGuardian', 'ageBandChanges'] as $key) {
            $definition = $definitions->find($key);
            $this->assertNotNull($definition);
            $definition->rows($query, 10_000);
            $counts[$key] = $this->statementsOf(static fn (): array => $definition->rows($query, 10_000));
        }
        foreach (range(1, 2) as $more) {
            $this->someYoungMembers();
        }

        foreach ($counts as $key => $count) {
            $definition = $definitions->find($key);
            $this->assertNotNull($definition);
            $this->assertSame($count, $this->statementsOf(static fn (): array => $definition->rows($query, 10_000)), $key.': more people take no read of their own.');
        }
    }

    /**
     * Three young members: one with no guardian, one about to turn 16, one about to turn 18.
     */
    private function someYoungMembers(): void
    {
        $this->member(11);
        $this->dateOfBirth($this->member(15), $this->bornDaysBefore(16, 20));
        $this->dateOfBirth($this->member(17), $this->bornDaysBefore(18, 50));
    }

    /**
     * A person of an age in good standing on a plan of their own.
     *
     * @param  int  $age  Their age today.
     */
    private function member(int $age): Person
    {
        $person = $this->people->person($age);
        $this->fixture->inGoodStanding(holder: $person);

        return $person;
    }

    /**
     * Set or take off a person's date of birth.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $born  The day, `Y-m-d`; null for none.
     */
    private function dateOfBirth(Person $person, ?string $born): void
    {
        DB::transaction(function () use ($person, $born): void {
            $stored = $this->stored(Person::class)->whereKey($person->id)->sole();
            $stored->fill(['date_of_birth' => $born]);
            $stored->save();
        });
        $person->date_of_birth = $born;
    }

    /**
     * The day a person who turns an age some days from today was born on.
     *
     * @param  int  $age  The age they turn.
     * @param  int  $days  How many days from today.
     */
    private function bornDaysBefore(int $age, int $days): string
    {
        return CarbonImmutable::instance($this->people->bornYearsAgo($age))->addDays($days)->format('Y-m-d');
    }

    /**
     * Today some days on, `Y-m-d`.
     *
     * @param  int  $days  How many days on.
     */
    private function daysOn(int $days): string
    {
        return CarbonImmutable::parse($this->today())->addDays($days)->format('Y-m-d');
    }

    /**
     * Today as the organization counts it, `Y-m-d`.
     */
    private function today(): string
    {
        return $this->app->make(MembershipDays::class)->today();
    }

    /**
     * A person signed in who runs reports, lists every membership and sees dates of birth.
     *
     * @return array<string, string>
     */
    private function reader(): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView, Permission::MembersDateOfBirthView]);

        return $headers;
    }

    /**
     * Run a light report through the operation, answered as declared and done at once.
     *
     * @param  string  $key  The report.
     * @param  array<string, mixed>  $body  The day and the parameters.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(string $key, array $body, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $body, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $this->assertSame('done', $response->json('state'), 'It is light.');

        return $response;
    }

    /**
     * Run a heavy report, worked by its job as a worker would, and read it once it is done.
     *
     * @param  string  $key  The report.
     * @param  array<string, mixed>  $body  The day and the parameters.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runHeavy(string $key, array $body, array $headers): TestResponse
    {
        $started = $this->callOperation('POST', '/api/v1/reports/'.$key.'/runs', $body, $headers)->assertStatus(202);
        $this->assertAnswersAsDeclared($started);
        $this->assertSame('waiting', $started->json('state'), 'It is heavy.');
        $runId = (string) $started->json('id');
        $this->app->call([new RunHeavyReport($runId, 100), 'handle']);
        $read = $this->callOperation('GET', '/api/v1/reportRuns/'.$runId, null, $headers)->assertStatus(200);
        $this->assertAnswersAsDeclared($read);
        $this->assertSame('done', $read->json('state'));

        return $read;
    }

    /**
     * A run's members by band, by the band's words.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return array<string, int>
     */
    private function bandsOf(TestResponse $response): array
    {
        $bands = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $this->assertNull($row['personId'], 'A row names nobody.');
            $cells = array_column((array) $row['cells'], 'value', 'column');
            $bands[(string) $cells['ageBand']] = (int) $cells['members'];
        }

        return $bands;
    }

    /**
     * A run's rows, each its cells by column, by the row's person, in the run's order.
     *
     * @param  TestResponse<Response>  $response  The run.
     * @return array<string, array<string, mixed>>
     */
    private function rowsOf(TestResponse $response): array
    {
        $rows = [];
        foreach ((array) $response->json('result.rows') as $row) {
            $rows[(string) $row['personId']] = array_column((array) $row['cells'], 'value', 'column');
        }

        return $rows;
    }

    /**
     * Make people until some more can be made without the people on file filling another batch, so a
     * count of statements before and after them reads the same batches.
     *
     * @param  int  $more  How many people the test will make.
     */
    private function keepInOneBatch(int $more): void
    {
        while (($this->stored(Person::class)->whereNull('merged_into_person_id')->count() % self::BATCH) + $more >= self::BATCH) {
            $this->people->person();
        }
    }

    /**
     * How many statements a piece of work sends to the database.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}

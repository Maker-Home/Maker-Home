<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Enums\Catalogue\Permission;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Support\Reports\ReportQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Households (docs/design.md MEM-2, AGE-9, PRM-15), run through the engine as a client runs it: each person
 * of a household on the day, the payer first, with the household named by its payer, its plan and whether
 * a date of birth is on record; kept to the people with none on record; the date of birth's cells empty for
 * a reader who does not see ages, and the run kept to them refused to that reader; and the same statements
 * for more households as for fewer. Other tests leave households of their own, so a row is looked for by
 * its person's id.
 */
final class HouseholdsReportTest extends ReportsTestCase
{
    public function test_each_person_of_a_household_is_a_row_the_payer_first(): void
    {
        $family = $this->fixture->family();
        $this->withoutDateOfBirth($family['minor']);
        $plan = (string) DB::table('plans')->where('id', $family['membership']->plan_id)->value('name');
        $ages = $this->reader(true);
        $names = $this->reader(false);
        $people = [$family['payer'], $family['adult'], $family['minor']];
        $others = [$family['adult'], $family['minor']];
        usort($others, static fn (Person $one, Person $other): int => [$one->display_name, $one->id] <=> [$other->display_name, $other->id]);
        $row = static fn (Person $person, bool $payer, ?bool $born): array => ['personId' => $person->public_id, 'household' => $family['payer']->display_name, 'displayName' => $person->display_name, 'payer' => $payer, 'plan' => $plan, 'dateOfBirthOnRecord' => $born];

        $whole = $this->rowsOf($this->runReport(['on' => $this->day()], $ages), $people);
        $kept = $this->rowsOf($this->runReport(['on' => $this->day(), 'parameters' => ['withoutDateOfBirth' => 'true']], $ages), $people);
        $unseen = $this->rowsOf($this->runReport(['on' => $this->day()], $names), $people);

        $this->assertSame([$row($family['payer'], true, true), ...array_map(static fn (Person $person): array => $row($person, false, $person->is($family['minor']) ? false : true), $others)], $whole);
        $this->assertSame([$row($family['minor'], false, false)], $kept, 'Kept to the people on the account with no date of birth on record.');
        $this->assertSame([null, null, null], array_column($unseen, 'dateOfBirthOnRecord'), 'Empty for a reader who does not see ages.');
        $this->callOperation('POST', '/api/v1/reports/households/runs', ['on' => $this->day(), 'parameters' => ['withoutDateOfBirth' => 'true']], $names)
            ->assertStatus(403)->assertJsonPath('error.permission', Permission::MembersDateOfBirthView->value);
    }

    public function test_it_reads_the_same_statements_for_more_households(): void
    {
        $this->fixture->family();
        $definition = $this->app->make(ReportDefinitions::class)->find('households');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $query = new ReportQuery($days->today(), $days->today(), $days->now());
        $definition->rows($query, 10_000);
        $few = $this->statementsOf(static fn (): array => $definition->rows($query, 10_000));
        foreach (range(1, 2) as $more) {
            $this->fixture->family();
        }

        $this->assertSame($few, $this->statementsOf(static fn (): array => $definition->rows($query, 10_000)), 'More households take no read of their own.');
    }

    /**
     * A person signed in who runs reports and lists every membership, seeing dates of birth or not.
     *
     * @param  bool  $seesAges  Whether they see dates of birth.
     * @return array<string, string>
     */
    private function reader(bool $seesAges): array
    {
        [, $headers] = $this->signedIn([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonView, ...($seesAges ? [Permission::MembersDateOfBirthView] : [])]);

        return $headers;
    }

    /**
     * Take a person's date of birth off their record.
     *
     * @param  Person  $person  The person.
     */
    private function withoutDateOfBirth(Person $person): void
    {
        DB::transaction(function () use ($person): void {
            $stored = $this->stored(Person::class)->whereKey($person->id)->sole();
            $stored->fill(['date_of_birth' => null]);
            $stored->save();
        });
    }

    /**
     * Run the report through the operation, answered as declared and done at once.
     *
     * @param  array<string, mixed>  $body  The day and the parameters.
     * @param  array<string, string>  $headers  Who runs it.
     * @return TestResponse<Response>
     */
    private function runReport(array $body, array $headers): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/reports/households/runs', $body, $headers)->assertStatus(202);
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
     * Today as the organization counts it, `Y-m-d`.
     */
    private function day(): string
    {
        return $this->app->make(MembershipDays::class)->today();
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

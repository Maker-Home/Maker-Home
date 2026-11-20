<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ReportRunState;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Services\Reports\ReportDefinitions;
use App\Services\Reports\ReportEngine;
use App\Services\Reports\ReportRuns;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use App\Support\Reports\ReportsSettings;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;

/**
 * What a run gives (docs/design.md REP-1, REP-3, REP-7, REP-8): its rows held to the row limit and
 * marked cut, a cut run never exported, each group with how many rows it holds, money with its currency
 * and its totals the report's own, a report that says it holds no personal data held to naming nobody,
 * and the people list's standings derived a batch at a time.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class ReportResultsTest extends ReportsTestCase
{
    /** How many people in good standing and in grace the people list's test adds, half of each. */
    private const int MORE_PEOPLE = 40;

    /**
     * The most statements the people list may grow by as those people and one suspended are added: under
     * what two batches cost, and far under one read for each of the forty-one.
     */
    private const int MOST_GROWTH = 25;

    public function test_a_run_over_the_limit_keeps_the_limit_says_it_was_cut_and_is_not_exported(): void
    {
        $this->storage();
        $this->settings->set(ReportsSettings::ROW_LIMIT, 3);
        [, $caller] = $this->signedIn([Permission::ReportsReportRun]);
        $sample = $this->sample(static fn (ReportQuery $query): array => array_map(
            static fn (int $count): ReportRowValues => new ReportRowValues(null, ['group' => 'g'.$count, 'count' => $count]),
            range(1, 5),
        ), Permission::MoneyAccountView, personal: false);

        $cut = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $caller)->assertStatus(202);
        $this->assertAnswersAsDeclared($cut);
        $this->assertSame([true, 3], [$cut->json('result.truncated'), $cut->json('result.rowCount')]);
        $this->assertSame(6, $cut->json('result.totals.0.value'));
        $this->callOperation('POST', '/api/v1/reportRuns/'.(string) $cut->json('id').'/exports', null, $caller)
            ->assertStatus(422)->assertJsonPath('error.code', 'runTruncated');

        $this->settings->set(ReportsSettings::ROW_LIMIT, 5);
        $whole = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $caller)->assertStatus(202);
        $this->assertSame([false, 5], [$whole->json('result.truncated'), $whole->json('result.rowCount')]);
        $this->callOperation('POST', '/api/v1/reportRuns/'.(string) $whole->json('id').'/exports', null, $caller)->assertStatus(200);
    }

    public function test_a_cut_run_of_personal_data_is_not_exported_either(): void
    {
        $this->storage();
        $this->people->person();
        $this->people->person();
        $this->settings->set(ReportsSettings::ROW_LIMIT, 1);
        [, $exporter] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList, Permission::ReportsPersonalDataExport]);
        $run = $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $exporter)->assertStatus(202);
        $this->assertTrue($run->json('result.truncated'));

        $this->callOperation('POST', '/api/v1/reportRuns/'.(string) $run->json('id').'/personalExports', null, $exporter)
            ->assertStatus(422)->assertJsonPath('error.code', 'runTruncated');
    }

    #[Group('slow')]
    public function test_the_people_list_grouped_by_standing_gives_how_many_rows_each_group_holds(): void
    {
        // The two runs read every person the run's database holds, and one an earlier test left with a
        // suspension or a hold that ends in a moment would stand otherwise at the second run than at the
        // first: the test's own clock stands still, so both runs are of one moment.
        $this->freezeTime();
        $this->fixture->inGoodStanding();
        $this->fixture->inGoodStanding();
        $this->fixture->lapsed();
        $this->people->person();
        [, $admin] = $this->signedIn([Permission::ReportsReportRun, Permission::MembersPersonList]);

        $rows = (array) $this->callOperation('POST', '/api/v1/reports/peopleList/runs', [], $admin)->assertStatus(202)->json('result.rows');
        $expected = [];
        foreach ($rows as $row) {
            $standing = (string) array_column($row['cells'], 'value', 'column')['standing'];
            $expected[$standing] = ($expected[$standing] ?? 0) + 1;
        }
        $grouped = $this->callOperation('POST', '/api/v1/reports/peopleList/runs', ['groupBy' => 'standing'], $admin)->assertStatus(202);
        $this->assertAnswersAsDeclared($grouped);

        $counts = [];
        foreach ((array) $grouped->json('result.rows') as $row) {
            $this->assertNull($row['personId']);
            $counts[(string) array_column($row['cells'], 'value', 'column')['standing']] = $row['groupCount'];
        }
        ksort($expected);
        ksort($counts);
        $this->assertSame($expected, $counts);
        $this->assertGreaterThanOrEqual(2, $counts['good']);
        $this->assertNull($rows[0]['groupCount'], 'A row that is not a group carries no count.');
        $this->travelBack();
    }

    public function test_money_carries_its_currency_and_its_totals_are_the_reports_own_each_currency_apart(): void
    {
        [$member, $caller] = $this->signedIn([Permission::ReportsReportRun]);
        $stranger = $this->people->person();
        $rows = [
            new ReportRowValues($member->publicId(), ['name' => $member->display_name, 'group' => 'a', 'count' => 1, 'amount' => new Money(200, 'USD')]),
            new ReportRowValues(null, ['group' => 'b', 'count' => 2, 'amount' => new Money(300, 'EUR')]),
        ];
        // The ledger's reader's own totals, which the engine does not add up again.
        $totals = static fn (ReportQuery $query): array => ['amount' => [new Money(900, 'USD'), new Money(300, 'EUR')]];
        $sample = $this->sample(static fn (ReportQuery $query): array => $rows, Permission::MoneyAccountView, moneyTotals: $totals);
        $withStranger = $this->sample(static fn (ReportQuery $query): array => [
            ...$rows,
            new ReportRowValues($stranger->publicId(), ['name' => $stranger->display_name, 'group' => 'a', 'count' => 4, 'amount' => new Money(700, 'USD')]),
        ], Permission::MoneyAccountView, moneyTotals: $totals);

        $response = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $caller)->assertStatus(202);
        $this->assertAnswersAsDeclared($response);
        $this->assertSame(['column' => 'amount', 'value' => 200, 'currency' => 'USD'], ApiTestCase::withoutTags($response->json('result.rows.0.cells.4')));
        $this->assertSame([
            ['column' => 'count', 'value' => 3, 'currency' => null],
            ['column' => 'amount', 'value' => 900, 'currency' => 'USD'],
            ['column' => 'amount', 'value' => 300, 'currency' => 'EUR'],
        ], ApiTestCase::withoutTags($response->json('result.totals')));

        $hidden = $this->callOperation('POST', '/api/v1/reports/'.$withStranger->key().'/runs', [], $caller)->assertStatus(202);
        $this->assertSame([['column' => 'count', 'value' => 3, 'currency' => null]], ApiTestCase::withoutTags($hidden->json('result.totals')), 'A total over a row the caller is not given is left out.');
        $this->assertStringNotContainsString($stranger->display_name, (string) $hidden->getContent());
    }

    public function test_a_cut_run_gives_no_money_total_to_a_reader_without_a_permission_its_rows_may_ask(): void
    {
        $this->settings->set(ReportsSettings::ROW_LIMIT, 2);
        // The row that asks the permission falls past the cut, so no row the run kept asks it, while the
        // totals are over the whole period, that row too.
        $rows = [
            new ReportRowValues(null, ['group' => 'a', 'count' => 1, 'amount' => new Money(100, 'USD')]),
            new ReportRowValues(null, ['group' => 'b', 'count' => 1, 'amount' => new Money(200, 'USD')]),
            new ReportRowValues(null, ['group' => 'c', 'count' => 1, 'amount' => new Money(400, 'USD')], shownWith: Permission::MoneyOutsideSaleView),
        ];
        $sample = $this->sample(static fn (ReportQuery $query): array => $rows, Permission::MoneyAccountView, personal: false,
            moneyTotals: static fn (ReportQuery $query): array => ['amount' => [new Money(700, 'USD')]], rowPermissions: [Permission::MoneyOutsideSaleView]);
        $held = [Permission::ReportsReportRun, Permission::MoneyAccountView, Permission::MembersPersonView];

        $without = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $this->key($held))->assertStatus(202);
        $this->assertAnswersAsDeclared($without);
        $this->assertTrue($without->json('result.truncated'));
        $this->assertSame([], array_values(array_filter((array) $without->json('result.totals'), static fn (array $total): bool => $total['column'] === 'amount')), 'No money total is given of a cut run past which a row may ask what the reader lacks.');

        $with = $this->callOperation('POST', '/api/v1/reports/'.$sample->key().'/runs', [], $this->key([...$held, Permission::MoneyOutsideSaleView]))->assertStatus(202);
        $this->assertSame([['column' => 'amount', 'value' => 700, 'currency' => 'USD']], array_values(array_filter(ApiTestCase::withoutTags((array) $with->json('result.totals')), static fn (array $total): bool => $total['column'] === 'amount')));
    }

    public function test_a_report_that_says_it_holds_no_personal_data_and_names_a_person_fails_and_keeps_nothing(): void
    {
        $person = $this->people->person();
        $sample = $this->sample(static fn (ReportQuery $query): array => [
            new ReportRowValues($person->publicId(), ['group' => 'a', 'count' => 1]),
        ], Permission::MoneyAccountView, personal: false);
        $days = $this->app->make(MembershipDays::class);
        $runs = $this->app->make(ReportRuns::class);
        $run = $runs->begin($sample->key(), $person->id, null, new ReportQuery($days->today(), $days->today(), $days->now()), false, null);
        $this->assertNotNull($run);

        try {
            $this->app->make(ReportEngine::class)->work($sample, $run);
            $this->fail('A report that says it holds no personal data and names a person is not kept.');
        } catch (\LogicException $thrown) {
            $this->assertStringContainsString('names a person', $thrown->getMessage());
        }
        $kept = $runs->find($run->publicId->value);
        $this->assertSame([ReportRunState::Waiting, null], [$kept?->state, $kept?->result]);
    }

    #[Group('slow')]
    public function test_the_people_list_derives_standings_a_batch_at_a_time_as_each_person_stands(): void
    {
        $definition = $this->app->make(ReportDefinitions::class)->find('peopleList');
        $this->assertNotNull($definition);
        $days = $this->app->make(MembershipDays::class);
        $this->fixture->inGoodStanding();
        $this->fixture->lapsed();
        $before = $this->queriesOf(static fn (): array => $definition->rows(new ReportQuery($days->today(), $days->today(), $days->now()), 10_000));
        foreach (range(1, self::MORE_PEOPLE / 2) as $ignored) {
            $this->fixture->inGoodStanding();
            $this->fixture->inGrace();
        }
        $this->people->suspended();
        $query = new ReportQuery($days->today(), $days->today(), $days->now());
        $roll = $this->stored(Person::class)->whereNull('merged_into_person_id')->where('created_at', '<=', $query->atText())->count();
        $rows = [];
        $after = $this->queriesOf(static function () use ($definition, $query, &$rows): array {
            return $rows = $definition->rows($query, 10_000);
        });

        $this->assertSame($roll, count($rows));
        // Forty-one more people may begin at most one more batch of the roll's, wherever the run's roll
        // stands against a batch's size; a read for each of them would cost more than forty.
        $this->assertLessThan(self::MOST_GROWTH, $after - $before, 'Forty-one more people on the roll take no read of their own.');
        $standings = $this->app->make(MembershipStandings::class);
        foreach ($rows as $row) {
            $person = $this->stored(Person::class)->where('public_id', $row->personId?->value)->firstOrFail();
            $this->assertSame($standings->personAt($person, $query->at)->standing->value ?? 'none', $row->cells['standing'], 'A batch gives each person the standing one asked alone gives.');
        }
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
